<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful' => array_values(array_unique(array_filter(array_map('trim', explode(',', env(
        'SANCTUM_STATEFUL_DOMAINS',
        implode(',', array_filter([
            'localhost',
            'localhost:3000',
            '127.0.0.1',
            '127.0.0.1:8000',
            '::1',
            env('APP_URL') ? parse_url(env('APP_URL'), PHP_URL_HOST) : null,
            env('FRONTEND_URL') ? parse_url(env('FRONTEND_URL'), PHP_URL_HOST) : null,
            env('FRONTEND_URL') ? (function () {
                $host = parse_url((string) env('FRONTEND_URL'), PHP_URL_HOST);
                if (!$host) {
                    return null;
                }

                $baseHost = preg_replace('/^www\./i', '', (string) $host) ?: (string) $host;

                return 'www.'.$baseHost;
            })() : null,
        ]))
    )))))),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is trying to authenticate a request. If none of these guards
    | are able to authenticate the request, Sanctum will use the bearer
    | token that's present on an incoming request for authentication.
    |
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. This will override any values set in the token's
    | "expires_at" attribute, but first-party sessions are not affected.
    |
    */

    // When null, each token uses its own expires_at (mobile: none; web: web_token_expiration).
    'expiration' => env('SANCTUM_EXPIRATION') !== null
        ? (int) env('SANCTUM_EXPIRATION')
        : null,

    /*
    |--------------------------------------------------------------------------
    | Web SPA token lifetime (minutes)
    |--------------------------------------------------------------------------
    |
    | Used for spa-cookie / spa-token personal access tokens and the spa_auth
    | cookie max-age. Mobile tokens (mobile-app) are created without expiry.
    |
    */

    'web_token_expiration' => (int) env('SANCTUM_WEB_TOKEN_EXPIRATION_MINUTES', 60 * 24 * 7),

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Sanctum can prefix new tokens in order to take advantage of numerous
    | security scanning initiatives maintained by open source platforms
    | that notify developers if they commit tokens into repositories.
    |
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'authenticate_session' => Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
        'encrypt_cookies' => Illuminate\Cookie\Middleware\EncryptCookies::class,
        'validate_csrf_token' => App\Http\Middleware\VerifyCsrfToken::class,
    ],

];
