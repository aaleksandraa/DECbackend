<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatbotConversation;
use App\Models\ChatbotMessage;
use App\Models\SocialIntegration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MetaDataDeletionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $secret = (string) config('chatbot.meta.app_secret');
        if ($secret === '') {
            return response()->json(['error' => 'Meta app is not configured'], 503);
        }

        $signedRequest = (string) $request->input('signed_request', '');
        $data = $this->parseSignedRequest($signedRequest, $secret);
        if ($data === null) {
            return response()->json(['error' => 'Invalid signed request'], 400);
        }

        $userId = isset($data['user_id']) ? (string) $data['user_id'] : '';
        if ($userId === '') {
            return response()->json(['error' => 'Missing user id'], 400);
        }

        $deleted = $this->deleteMetaUserData($userId);
        $code = strtoupper(Str::random(10));
        Cache::put($this->cacheKey($code), [
            'status' => 'completed',
            'deleted_integrations' => $deleted['integrations'],
            'deleted_conversations' => $deleted['conversations'],
        ], now()->addDays(90));

        $statusUrl = rtrim((string) config('app.frontend_url'), '/') . '/brisanje-podataka?kod=' . $code;

        return response()->json([
            'url' => $statusUrl,
            'confirmation_code' => $code,
        ]);
    }

    public function show(string $code): JsonResponse
    {
        $record = Cache::get($this->cacheKey($code));
        if (!is_array($record)) {
            return response()->json([
                'status' => 'unknown',
            ], 404);
        }

        return response()->json([
            'status' => $record['status'] ?? 'completed',
            'deleted_integrations' => (int) ($record['deleted_integrations'] ?? 0),
            'deleted_conversations' => (int) ($record['deleted_conversations'] ?? 0),
        ]);
    }

    private function deleteMetaUserData(string $userId): array
    {
        $integrations = SocialIntegration::query()
            ->where('meta_user_id', $userId)
            ->get();

        $conversationIds = ChatbotConversation::query()
            ->where('sender_psid', $userId)
            ->pluck('id');

        if ($integrations->isNotEmpty()) {
            $ownedIds = ChatbotConversation::query()
                ->whereIn('social_integration_id', $integrations->pluck('id'))
                ->pluck('id');
            $conversationIds = $conversationIds->merge($ownedIds)->unique()->values();
        }

        if ($conversationIds->isNotEmpty()) {
            ChatbotMessage::query()->whereIn('conversation_id', $conversationIds)->delete();
            ChatbotConversation::query()->whereIn('id', $conversationIds)->delete();
        }

        foreach ($integrations as $integration) {
            $integration->access_token = 'revoked';
            $integration->refresh_token = null;
            $integration->fb_page_name = null;
            $integration->ig_username = null;
            $integration->status = 'revoked';
            $integration->save();
            $integration->forceDelete();
        }

        return [
            'integrations' => $integrations->count(),
            'conversations' => $conversationIds->count(),
        ];
    }

    private function parseSignedRequest(string $signedRequest, string $secret): ?array
    {
        $parts = explode('.', $signedRequest, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        $signature = $this->base64UrlDecode($parts[0]);
        $expected = hash_hmac('sha256', $parts[1], $secret, true);
        if ($signature === '' || strlen($signature) !== strlen($expected) || !hash_equals($expected, $signature)) {
            return null;
        }

        $payload = json_decode($this->base64UrlDecode($parts[1]), true);

        return is_array($payload) ? $payload : null;
    }

    private function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    private function cacheKey(string $code): string
    {
        return 'meta_data_deletion:' . $code;
    }
}
