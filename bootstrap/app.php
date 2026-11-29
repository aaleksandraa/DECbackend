<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Session\TokenMismatchException;

return Application::configure()
    ->withProviders()
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'throttle.custom' => \App\Http\Middleware\ThrottleRequests::class,
            'throttle.redis' => \App\Http\Middleware\ThrottleRequestsWithRedis::class,
            'widget.cors' => \App\Http\Middleware\WidgetCors::class,
            'bot.protection' => \App\Http\Middleware\BotProtection::class,
        ]);

        // Widget embeds call the API from salon websites. Global CORS would
        // answer their preflight before the widget middleware can allow it.
        $middleware->replace(
            \Illuminate\Http\Middleware\HandleCors::class,
            \App\Http\Middleware\HandleCors::class
        );

        // Dodaj Security Headers middleware za sve API rute
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // Dodaj Sentry context middleware
        $middleware->append(\App\Http\Middleware\SentryContext::class);

        // NOTE: BotProtection is available as 'bot.protection' middleware alias
        // Apply it selectively on specific routes if needed, not globally

        // Dodaj stateful middleware za Sanctum SPA autentifikaciju
        $middleware->statefulApi();

        $middleware->validateCsrfTokens(except: [
            'api/v1/chatbot/webhook',
            'api/chatbot/webhook',
            'api/v1/meta/data-deletion',
            'api/v1/auth/token-login',
            'api/v1/forgot-password',
            'api/v1/reset-password',
            'api/v1/email/resend',
            'api/v1/register',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Handle 404 errors
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Resurs nije pronađen.',
                    'error_code' => 'NOT_FOUND',
                ], 404);
            }
        });

        // Handle method not allowed errors
        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Metoda nije dozvoljena.',
                    'error_code' => 'METHOD_NOT_ALLOWED',
                ], 405);
            }
        });

        // Handle validation errors
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                $errors = $e->errors();
                $firstMessage = collect($errors)->flatten()->filter()->first();

                return response()->json([
                    'success' => false,
                    'message' => $firstMessage ?: 'Validacija nije uspjela.',
                    'error_code' => 'VALIDATION_ERROR',
                    'errors' => $errors,
                ], 422);
            }
        });

        // Handle authentication errors
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Niste autentificirani.',
                    'error_code' => 'UNAUTHENTICATED',
                ], 401);
            }
        });

        $exceptions->render(function (TokenMismatchException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Sigurnosna provjera nije uspjela. Osvježite stranicu i pokušajte ponovo.',
                    'error_code' => 'CSRF_TOKEN_MISMATCH',
                ], 419);
            }
        });

        // Rate limit (Laravel default throttle middleware)
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                $retryAfter = (int) ($e->getHeaders()['Retry-After'] ?? 60);
                $waitMessage = $retryAfter < 60
                    ? 'Previše zahtjeva. Pokušajte ponovo za ' . $retryAfter . ' sekundi.'
                    : 'Previše zahtjeva. Pokušajte ponovo za ' . (int) ceil($retryAfter / 60) . ' minuta.';

                return response()->json([
                    'success' => false,
                    'message' => $waitMessage,
                    'error_code' => 'TOO_MANY_REQUESTS',
                    'retry_after' => $retryAfter,
                ], 429, $e->getHeaders());
            }
        });
    })
    ->create();
