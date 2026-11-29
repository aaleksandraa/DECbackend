<?php

namespace App\Services\Chatbot;

use App\Models\ChatbotMessage;
use App\Models\SocialIntegration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class MetaInboundEventProcessor
{
    public function __construct(
        private ConversationService $conversationService,
        private MetaService $metaService
    ) {}

    /**
     * Process one normalized inbound event.
     *
     * @return string|array Returns:
     * - 'processed' | 'skipped' | 'failed' for webhook mode ($sendReply = true)
     * - result payload array for legacy /message mode ($sendReply = true, no token leak)
     */
    public function process(
        array $event,
        bool $markWebhookVerified,
        bool $sendReply
    ): string|array {
        $messageId = (string) data_get($event, 'meta_payload.message_id', '');
        if (
            $messageId !== ''
            && ChatbotMessage::query()
                ->where('direction', ChatbotMessage::DIRECTION_INBOUND)
                ->where('meta_message_id', $messageId)
                ->exists()
        ) {
            return 'skipped';
        }

        $integration = $this->resolveIntegration(
            (string) ($event['recipient_id'] ?? ''),
            (string) ($event['platform'] ?? 'facebook')
        );

        if (!$integration) {
            Log::warning('No integration found for inbound event', [
                'recipient_id' => $event['recipient_id'] ?? null,
                'platform' => $event['platform'] ?? null,
            ]);

            return 'skipped';
        }

        if ($markWebhookVerified && (!$integration->webhook_verified || !$integration->last_verified_at)) {
            $integration->update([
                'webhook_verified' => true,
                'last_verified_at' => now(),
            ]);
        }

        $salon = $integration->salon;
        if (!$salon || !$integration->canProcessInbound()) {
            return 'skipped';
        }

        $integration->markMessageReceived();

        if ($integration->isBlockedByBusinessHoursOnly()) {
            return $this->handleOutsideHoursReply($integration, $event, $sendReply);
        }

        if (!$integration->shouldAutoReply()) {
            return 'skipped';
        }

        $source = (string) ($event['source'] ?? ($sendReply ? 'meta_webhook' : 'n8n'));

        $result = $this->conversationService->processMessage(
            salon: $salon,
            threadId: (string) $event['thread_id'],
            senderPsid: (string) $event['sender_psid'],
            messageText: (string) $event['message_text'],
            metaPayload: array_merge(
                (array) ($event['meta_payload'] ?? []),
                [
                    'platform' => $event['platform'] ?? 'facebook',
                    'source' => $source,
                    'recipient_id' => $event['recipient_id'] ?? null,
                    'social_integration_id' => $integration->id,
                ]
            )
        );

        if (!$sendReply) {
            return $result;
        }

        return $this->deliverResponse($integration, $event, $salon->id, $result);
    }

    private function handleOutsideHoursReply(
        SocialIntegration $integration,
        array $event,
        bool $sendReply
    ): string|array {
        if (!$sendReply) {
            return [
                'salon_id' => $integration->salon_id,
                'action' => 'outside_hours',
                'delivery' => 'skipped',
            ];
        }

        $senderPsid = (string) ($event['sender_psid'] ?? '');
        $cacheKey = 'chatbot:outside_hours:' . $integration->salon_id . ':' . $senderPsid;

        if (Cache::has($cacheKey)) {
            return 'skipped';
        }

        $responseText = trim((string) config(
            'chatbot.templates.outside_hours',
            'Hvala na poruci! Trenutno smo van radnog vremena. Odgovoricemo vam cim prije.'
        ));

        $sendResult = $this->metaService->sendMessage(
            $senderPsid,
            $responseText,
            (string) $integration->access_token,
            (string) ($integration->connection_mode ?? SocialIntegration::CONNECTION_MODE_FACEBOOK_PAGE),
            $integration->ig_business_account_id
        );

        if ($sendResult['success'] ?? false) {
            Cache::put($cacheKey, true, now()->addHours(12));
        }

        return ($sendResult['success'] ?? false) ? 'processed' : 'failed';
    }

    private function deliverResponse(
        SocialIntegration $integration,
        array $event,
        int $salonId,
        array $result
    ): string|array {
        $responseText = trim((string) ($result['response_text'] ?? ''));
        if ($responseText === '') {
            return array_merge($result, [
                'salon_id' => $salonId,
                'delivery' => 'no_response',
            ]);
        }

        $sendResult = $this->metaService->sendMessage(
            (string) $event['sender_psid'],
            $responseText,
            (string) $integration->access_token,
            (string) ($integration->connection_mode ?? SocialIntegration::CONNECTION_MODE_FACEBOOK_PAGE),
            $integration->ig_business_account_id
        );

        $conversationId = isset($result['conversation_id']) ? (int) $result['conversation_id'] : null;
        if ($conversationId) {
            $this->trackOutboundDelivery(
                conversationId: $conversationId,
                responseText: $responseText,
                action: isset($result['action']) ? (string) $result['action'] : null,
                sendResult: $sendResult
            );
        }

        return array_merge($result, [
            'salon_id' => $salonId,
            'delivery' => ($sendResult['success'] ?? false) ? 'sent' : 'failed',
            'meta_message_id' => $sendResult['message_id'] ?? null,
        ]);
    }

    private function resolveIntegration(string $recipientId, string $platform): ?SocialIntegration
    {
        if ($recipientId === '') {
            return null;
        }

        return SocialIntegration::active()
            ->autoReplyEnabled()
            ->forPlatform($platform)
            ->where(function ($query) use ($recipientId) {
                $query->where('fb_page_id', $recipientId)
                    ->orWhere('ig_business_account_id', $recipientId);
            })
            ->with('salon')
            ->first();
    }

    private function trackOutboundDelivery(
        int $conversationId,
        string $responseText,
        ?string $action,
        array $sendResult
    ): void {
        $message = ChatbotMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('direction', ChatbotMessage::DIRECTION_OUTBOUND)
            ->orderByDesc('id')
            ->first();

        if (!$message || trim((string) $message->message_text) !== trim($responseText)) {
            $message = ChatbotMessage::createOutbound(
                $conversationId,
                $responseText,
                $action,
                true
            );
        }

        if ($sendResult['success'] ?? false) {
            $message->markAsSent((string) ($sendResult['message_id'] ?? null));

            return;
        }

        $message->markAsFailed((string) ($sendResult['error'] ?? 'Meta send failed'));
        Log::error('Meta API send message failed', [
            'conversation_id' => $conversationId,
            'error' => $sendResult['error'] ?? 'unknown',
        ]);
    }
}
