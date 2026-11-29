<?php

return [
    'enabled' => env('PUSH_NOTIFICATIONS_ENABLED', true),

    /*
    | Expo Push API (used by Expo mobile apps with expo-notifications).
    */
    'expo' => [
        'access_token' => env('EXPO_ACCESS_TOKEN'),
        'api_url' => env('EXPO_PUSH_API_URL', 'https://exp.host/--/api/v2/push/send'),
    ],

    /*
    | Optional Firebase Cloud Messaging (native FCM tokens).
    | Set FIREBASE_CREDENTIALS to the path of your service account JSON file.
    */
    'firebase' => [
        'credentials' => env('FIREBASE_CREDENTIALS'),
        'project_id' => env('FIREBASE_PROJECT_ID'),
    ],
];
