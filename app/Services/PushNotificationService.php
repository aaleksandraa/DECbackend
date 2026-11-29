<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PushNotificationService
{
    public function sendToUser(User $user, string $title, string $body, array $data = []): int
    {
        if (!config('push.enabled', true)) {
            return 0;
        }

        $tokens = DeviceToken::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get();

        $sent = 0;

        foreach ($tokens as $deviceToken) {
            if ($this->sendToDeviceToken($deviceToken, $title, $body, $data)) {
                $sent++;
            }
        }

        return $sent;
    }

    public function sendToDeviceToken(DeviceToken $deviceToken, string $title, string $body, array $data = []): bool
    {
        if (!config('push.enabled', true)) {
            return false;
        }

        $token = trim((string) $deviceToken->token);
        if ($token === '') {
            $deviceToken->markInactive();

            return false;
        }

        $payload = [
            'title' => $title,
            'body' => $body,
            'data' => $this->normalizeDataPayload($data),
        ];

        $success = str_starts_with($token, 'ExponentPushToken[')
            ? $this->sendViaExpo($token, $payload)
            : $this->sendViaFirebase($token, $payload);

        if ($success) {
            $deviceToken->touchLastUsed();

            return true;
        }

        return false;
    }

    private function sendViaExpo(string $token, array $payload): bool
    {
        $request = Http::acceptJson()->asJson();

        $accessToken = config('push.expo.access_token');
        if (!empty($accessToken)) {
            $request = $request->withToken($accessToken);
        }

        try {
            $response = $request->post(config('push.expo.api_url'), [
                'to' => $token,
                'title' => $payload['title'],
                'body' => $payload['body'],
                'data' => $payload['data'],
                'sound' => 'default',
                'priority' => 'high',
            ]);

            if (!$response->successful()) {
                Log::warning('Expo push request failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return false;
            }

            $result = $response->json('data.0') ?? $response->json();
            $status = is_array($result) ? ($result['status'] ?? null) : null;

            if ($status === 'error') {
                $details = $result['details'] ?? [];
                if (($details['error'] ?? null) === 'DeviceNotRegistered') {
                    DeviceToken::where('token', $token)->update(['is_active' => false]);
                }

                Log::warning('Expo push ticket error', [
                    'message' => $result['message'] ?? 'unknown',
                    'details' => $details,
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::error('Expo push exception', ['error' => $e->getMessage()]);

            return false;
        }
    }

    private function sendViaFirebase(string $token, array $payload): bool
    {
        $credentialsPath = config('push.firebase.credentials');

        if (empty($credentialsPath) || !is_readable($credentialsPath)) {
            Log::warning('Firebase credentials missing for native FCM token', [
                'token_prefix' => substr($token, 0, 12),
            ]);

            return false;
        }

        try {
            $accessToken = $this->getFirebaseAccessToken($credentialsPath);
            $projectId = config('push.firebase.project_id') ?: json_decode(
                (string) file_get_contents($credentialsPath),
                true
            )['project_id'] ?? null;

            if (!$projectId || !$accessToken) {
                return false;
            }

            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->asJson()
                ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                    'message' => [
                        'token' => $token,
                        'notification' => [
                            'title' => $payload['title'],
                            'body' => $payload['body'],
                        ],
                        'data' => array_map('strval', $payload['data']),
                    ],
                ]);

            if (!$response->successful()) {
                $error = $response->json('error.message') ?? $response->body();

                if (is_string($error) && str_contains($error, 'not a valid FCM registration token')) {
                    DeviceToken::where('token', $token)->update(['is_active' => false]);
                }

                Log::warning('Firebase push failed', [
                    'status' => $response->status(),
                    'error' => $error,
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::error('Firebase push exception', ['error' => $e->getMessage()]);

            return false;
        }
    }

    private function getFirebaseAccessToken(string $credentialsPath): ?string
    {
        $credentials = json_decode((string) file_get_contents($credentialsPath), true);
        if (!is_array($credentials)) {
            return null;
        }

        $now = time();
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $claimSet = rtrim(strtr(base64_encode(json_encode([
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ])), '+/', '-_'), '=');

        $unsigned = $header.'.'.$claimSet;
        $privateKey = openssl_pkey_get_private($credentials['private_key']);
        if ($privateKey === false) {
            return null;
        }

        openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        $jwt = $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');

        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);

        return $response->json('access_token');
    }

    private function normalizeDataPayload(array $data): array
    {
        $normalized = [];

        foreach ($data as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $normalized[(string) $key] = (string) $value;
            } else {
                $normalized[(string) $key] = json_encode($value);
            }
        }

        return $normalized;
    }
}
