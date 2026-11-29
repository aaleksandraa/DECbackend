<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatbotConversation;
use App\Models\Salon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ChatbotConversationController extends Controller
{
    /**
     * GET /api/v1/admin/chatbot/conversations
     */
    public function index(Request $request): JsonResponse
    {
        $salon = $this->resolveSalonForUser(Auth::user());
        if (!$salon) {
            return response()->json(['error' => 'No salon found'], 404);
        }

        if (!$salon->social_integrations_enabled) {
            return response()->json([
                'success' => true,
                'data' => [],
                'reason' => 'premium_required',
            ]);
        }

        $query = ChatbotConversation::query()
            ->where('salon_id', $salon->id)
            ->with(['integration:id,platform,fb_page_name,ig_username'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if ($request->boolean('requires_human')) {
            $query->requiringAttention();
        }

        $conversations = $query
            ->limit(min((int) $request->query('limit', 50), 100))
            ->get()
            ->map(fn (ChatbotConversation $conversation) => $this->serializeConversation($conversation));

        return response()->json([
            'success' => true,
            'data' => $conversations,
        ]);
    }

    /**
     * GET /api/v1/admin/chatbot/conversations/{conversation}
     */
    public function show(ChatbotConversation $conversation): JsonResponse
    {
        $salon = $this->resolveSalonForUser(Auth::user());
        if (!$salon || (int) $conversation->salon_id !== (int) $salon->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $conversation->load([
            'integration:id,platform,fb_page_name,ig_username',
            'messages' => fn ($query) => $query->orderBy('created_at'),
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'conversation' => $this->serializeConversation($conversation, true),
                'messages' => $conversation->messages->map(fn ($message) => [
                    'id' => $message->id,
                    'direction' => $message->direction,
                    'message_text' => $message->message_text,
                    'message_type' => $message->message_type,
                    'created_at' => optional($message->created_at)?->toIso8601String(),
                    'sent_at' => optional($message->sent_at)?->toIso8601String(),
                    'failed_at' => optional($message->failed_at)?->toIso8601String(),
                ])->values(),
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/chatbot/conversations/{conversation}/takeover
     */
    public function takeover(ChatbotConversation $conversation): JsonResponse
    {
        $user = Auth::user();
        $salon = $this->resolveSalonForUser($user);
        if (!$salon || (int) $conversation->salon_id !== (int) $salon->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $conversation->assignToHuman($user);
        $conversation->update(['requires_human' => false]);

        return response()->json([
            'success' => true,
            'data' => $this->serializeConversation($conversation->fresh(), true),
        ]);
    }

    private function serializeConversation(ChatbotConversation $conversation, bool $detailed = false): array
    {
        $payload = [
            'id' => $conversation->id,
            'platform' => $conversation->platform,
            'thread_id' => $conversation->thread_id,
            'sender_psid' => $conversation->sender_psid,
            'sender_name' => $conversation->sender_name,
            'state' => $conversation->state,
            'intent' => $conversation->intent,
            'confidence' => $conversation->confidence,
            'message_count' => $conversation->message_count,
            'requires_human' => $conversation->requires_human,
            'human_takeover_at' => optional($conversation->human_takeover_at)?->toIso8601String(),
            'appointment_id' => $conversation->appointment_id,
            'last_message_at' => optional($conversation->last_message_at)?->toIso8601String(),
            'started_at' => optional($conversation->started_at)?->toIso8601String(),
            'integration' => $conversation->integration ? [
                'platform' => $conversation->integration->platform,
                'fb_page_name' => $conversation->integration->fb_page_name,
                'ig_username' => $conversation->integration->ig_username,
            ] : null,
        ];

        if ($detailed) {
            $payload['context'] = $conversation->context ?? [];
        }

        return $payload;
    }

    private function resolveSalonForUser($user): ?Salon
    {
        if (!$user) {
            return null;
        }

        if (method_exists($user, 'isSalonOwner') && $user->isSalonOwner()) {
            $user->loadMissing('ownedSalon');
            return $user->ownedSalon;
        }

        if (method_exists($user, 'isStaff') && $user->isStaff()) {
            $user->loadMissing('staffProfile.salon');
            return $user->staffProfile?->salon;
        }

        return null;
    }
}
