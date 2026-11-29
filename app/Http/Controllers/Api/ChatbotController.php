<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMetaWebhookEvent;
use App\Services\Chatbot\MetaInboundEventProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ChatbotController extends Controller
{
    public function __construct(
        private MetaInboundEventProcessor $eventProcessor
    ) {}

    /**
     * Meta webhook verification endpoint.
     * GET /api/v1/chatbot/webhook
     */
    public function verifyWebhook(Request $request)
    {
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode'));
        $verifyToken = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token'));
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge'));
        $expectedVerifyToken = (string) config('chatbot.meta.webhook_verify_token', '');

        if (
            $mode === 'subscribe'
            && $verifyToken !== ''
            && $expectedVerifyToken !== ''
            && hash_equals($expectedVerifyToken, $verifyToken)
        ) {
            return response($challenge, 200);
        }

        Log::warning('Meta webhook verification failed', [
            'mode' => $mode,
            'has_challenge' => $challenge !== '',
            'token_present' => $verifyToken !== '',
            'expected_token_configured' => $expectedVerifyToken !== '',
        ]);

        return response('Forbidden', 403);
    }

    /**
     * Direct Meta webhook handler (backend-first, no n8n required).
     * POST /api/v1/chatbot/webhook
     */
    public function handleWebhook(Request $request): JsonResponse
    {
        $verifyWebhookSignature = (bool) config('chatbot.meta.verify_webhook_signature', true);

        if ($verifyWebhookSignature) {
            $signature = (string) $request->header('X-Hub-Signature-256', '');
            if ($signature === '') {
                Log::warning('Missing webhook signature', [
                    'ip' => $request->ip(),
                ]);

                return response()->json(['error' => 'Missing signature'], 401);
            }

            $body = $request->getContent();
            if (!$this->verifyWebhookSignature($body, $signature)) {
                Log::warning('Invalid webhook signature', [
                    'ip' => $request->ip(),
                ]);

                return response()->json(['error' => 'Invalid signature'], 401);
            }
        }

        if (!config('chatbot.enabled')) {
            return response()->json([
                'success' => true,
                'queued' => 0,
                'skipped' => 0,
                'reason' => 'chatbot_disabled',
            ]);
        }

        $payload = $request->json()->all();
        if (!is_array($payload) || empty($payload)) {
            $payload = $request->all();
        }

        $events = $this->extractInboundEvents($payload);
        if (empty($events)) {
            return response()->json([
                'success' => true,
                'queued' => 0,
                'skipped' => 0,
            ]);
        }

        $queued = 0;

        foreach ($events as $event) {
            ProcessMetaWebhookEvent::dispatch($event, $verifyWebhookSignature);
            $queued++;
        }

        return response()->json([
            'success' => true,
            'queued' => $queued,
        ]);
    }

    /**
     * Legacy endpoint for n8n compatibility.
     * Backend sends Meta replies directly; access tokens are never returned.
     * POST /api/v1/chatbot/message
     */
    public function processMessage(Request $request): JsonResponse
    {
        $apiKey = $request->header('X-API-Key');
        if (!$apiKey || $apiKey !== config('services.n8n.api_key')) {
            Log::warning('Unauthorized chatbot API access', [
                'ip' => $request->ip(),
                'provided_key' => $apiKey ? 'present' : 'missing',
            ]);

            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'recipient_id' => 'required|string',
            'thread_id' => 'required|string',
            'sender_psid' => 'required|string',
            'message_text' => 'required|string|max:1000',
            'platform' => 'required|in:facebook,instagram',
            'meta_payload' => 'sometimes|array',
        ]);

        try {
            $result = $this->eventProcessor->process([
                'recipient_id' => $validated['recipient_id'],
                'thread_id' => $validated['thread_id'],
                'sender_psid' => $validated['sender_psid'],
                'message_text' => $validated['message_text'],
                'platform' => $validated['platform'],
                'source' => 'n8n',
                'meta_payload' => $validated['meta_payload'] ?? [],
            ], false, true);

            if (!is_array($result)) {
                return response()->json([
                    'success' => false,
                    'error' => 'Message skipped',
                ], 422);
            }

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            Log::error('Chatbot message processing failed', [
                'recipient_id' => $validated['recipient_id'] ?? null,
                'thread_id' => $validated['thread_id'] ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Failed to process message',
                'message' => config('app.debug') ? $e->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Parse Meta webhook payload into normalized events.
     *
     * @return array<int, array<string, mixed>>
     */
    private function extractInboundEvents(array $payload): array
    {
        $events = [];
        $object = (string) ($payload['object'] ?? '');
        $entries = $payload['entry'] ?? [];

        if (!is_array($entries)) {
            return $events;
        }

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $messaging = $entry['messaging'] ?? [];
            if (is_array($messaging)) {
                foreach ($messaging as $messageEvent) {
                    $normalized = $this->normalizeMessagingEvent($messageEvent, $object);
                    if ($normalized) {
                        $events[] = $normalized;
                    }
                }
            }

            $changes = $entry['changes'] ?? [];
            if (is_array($changes)) {
                foreach ($changes as $change) {
                    $normalized = $this->normalizeChangeEvent($change, $entry, $object);
                    if ($normalized) {
                        $events[] = $normalized;
                    }
                }
            }
        }

        return $events;
    }

    /**
     * Normalize entry.messaging events (Messenger/Instagram messaging).
     */
    private function normalizeMessagingEvent(mixed $event, string $object): ?array
    {
        if (!is_array($event)) {
            return null;
        }

        if (!isset($event['message']) || !is_array($event['message'])) {
            return null;
        }

        if ((bool) data_get($event, 'message.is_echo', false)) {
            return null;
        }

        $text = trim((string) data_get($event, 'message.text', ''));
        if ($text === '') {
            return null;
        }

        $senderId = (string) data_get($event, 'sender.id', '');
        $recipientId = (string) data_get($event, 'recipient.id', '');
        if ($senderId === '' || $recipientId === '') {
            return null;
        }

        $messageId = (string) data_get($event, 'message.mid', '');
        $threadId = (string) data_get($event, 'conversation.id', '');
        if ($threadId === '') {
            $threadId = $senderId;
        }

        $platform = $object === 'instagram' ? 'instagram' : 'facebook';

        return [
            'recipient_id' => $recipientId,
            'thread_id' => $threadId,
            'sender_psid' => $senderId,
            'message_text' => $text,
            'platform' => $platform,
            'meta_payload' => [
                'message_id' => $messageId !== '' ? $messageId : null,
            ],
        ];
    }

    /**
     * Normalize entry.changes events (Instagram fallback format).
     */
    private function normalizeChangeEvent(mixed $change, array $entry, string $object): ?array
    {
        if (!is_array($change)) {
            return null;
        }

        if ((string) ($change['field'] ?? '') !== 'messages') {
            return null;
        }

        $value = $change['value'] ?? null;
        if (!is_array($value)) {
            return null;
        }

        $text = trim((string) data_get($value, 'message.text', data_get($value, 'text', '')));
        if ($text === '') {
            return null;
        }

        $senderId = (string) data_get($value, 'from.id', data_get($value, 'sender.id', ''));
        $recipientId = (string) data_get($value, 'recipient.id', data_get($entry, 'id', ''));
        if ($senderId === '' || $recipientId === '') {
            return null;
        }

        $messageId = (string) data_get($value, 'message.mid', data_get($value, 'mid', ''));
        $threadId = (string) data_get($value, 'conversation.id', '');
        if ($threadId === '') {
            $threadId = $senderId;
        }

        $platform = $object === 'instagram' ? 'instagram' : 'facebook';

        return [
            'recipient_id' => $recipientId,
            'thread_id' => $threadId,
            'sender_psid' => $senderId,
            'message_text' => $text,
            'platform' => $platform,
            'meta_payload' => [
                'message_id' => $messageId !== '' ? $messageId : null,
            ],
        ];
    }

    /**
     * Verify Meta webhook signature.
     */
    private function verifyWebhookSignature(string $payload, string $signature): bool
    {
        $appSecret = config('chatbot.meta.app_secret');

        if (!$appSecret) {
            Log::warning('Meta app secret not configured');
            return false;
        }

        $expectedSignature = 'sha256=' . hash_hmac('sha256', $payload, $appSecret);

        return hash_equals($expectedSignature, $signature);
    }
}
