<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserNotificationPreferenceController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'preferences' => $request->user()->notificationPreferenceSettings(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'push_reminders' => 'sometimes|boolean',
            'email_reminders' => 'sometimes|boolean',
            'appointment_updates' => 'sometimes|boolean',
        ]);

        $user = $request->user();
        $preferences = array_merge($user->notificationPreferenceSettings(), $validated);
        $user->update(['notification_preferences' => $preferences]);

        return response()->json([
            'message' => 'Notification preferences updated',
            'preferences' => $user->fresh()->notificationPreferenceSettings(),
        ]);
    }
}
