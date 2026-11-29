<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * @var array<int, string>
     */
    protected $except = [
        'api/v1/chatbot/webhook',
        'api/chatbot/webhook',
        'api/v1/meta/data-deletion',
        'api/v1/auth/token-login',
        // Javne auth rute (throttle + validacija) — Safari/iOS često ne proslijedi CSRF kolačiće cross-subdomain
        'api/v1/forgot-password',
        'api/v1/reset-password',
        'api/v1/email/resend',
        'api/v1/register',
    ];

    protected function inExceptArray($request): bool
    {
        // Sanctum Bearer: nema potrebe za CSRF sesijom (iOS, mobilni, SPA token fallback)
        if ($request->is('api/*') && filled($request->bearerToken())) {
            return true;
        }

        return parent::inExceptArray($request);
    }
}