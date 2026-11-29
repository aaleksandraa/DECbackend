<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceTokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string|max:4096',
            'platform' => 'required|in:ios,android',
            'device_id' => 'nullable|string|max:255',
            'app_version' => 'nullable|string|max:32',
        ]);

        $user = $request->user();

        $deviceToken = DeviceToken::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'token' => $validated['token'],
            ],
            [
                'platform' => $validated['platform'],
                'device_id' => $validated['device_id'] ?? null,
                'app_version' => $validated['app_version'] ?? null,
                'last_used_at' => now(),
                'is_active' => true,
            ]
        );

        return response()->json([
            'message' => 'Device token registered',
            'device_token' => [
                'id' => $deviceToken->id,
                'platform' => $deviceToken->platform,
                'is_active' => $deviceToken->is_active,
            ],
        ], 201);
    }

    public function destroy(Request $request, string $token): JsonResponse
    {
        DeviceToken::query()
            ->where('user_id', $request->user()->id)
            ->where('token', urldecode($token))
            ->update(['is_active' => false]);

        return response()->json(['message' => 'Device token deactivated']);
    }
}
