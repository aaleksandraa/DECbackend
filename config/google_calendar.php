<?php

return [
    'client_id' => env('GOOGLE_CALENDAR_CLIENT_ID'),
    'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET'),
    'redirect_uri' => env(
        'GOOGLE_CALENDAR_REDIRECT_URI',
        rtrim((string) env('APP_URL', 'http://localhost'), '/') . '/api/v1/public/calendar/google/callback'
    ),
    'scopes' => [
        'https://www.googleapis.com/auth/calendar.events',
        'openid',
        'email',
        'profile',
    ],
    'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
    'token_url' => 'https://oauth2.googleapis.com/token',
    'revoke_url' => 'https://oauth2.googleapis.com/revoke',
    'userinfo_url' => 'https://openidconnect.googleapis.com/v1/userinfo',
    'api_base' => 'https://www.googleapis.com/calendar/v3',
    'timezone' => 'Europe/Sarajevo',
    'oauth_state_ttl_seconds' => 600,
    'frontend_redirect' => '/dashboard?section=settings',
];
