<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\BackfillStaffGoogleCalendar;
use App\Models\Staff;
use App\Models\StaffCalendarConnection;
use App\Services\GoogleCalendarSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class GoogleCalendarController extends Controller
{
    public function __construct(
        private readonly GoogleCalendarSyncService $googleCalendarSyncService
    ) {}

    /**
     * Start Google OAuth connect flow for authenticated staff.
     * Returns JSON auth_url for SPA/mobile, or redirects for plain browser GET.
     */
    public function connect(Request $request)
    {
        $staff = $this->resolveStaffOrFail($request);

        if (!$this->googleCalendarSyncService->isConfigured()) {
            if ($this->wantsJson($request)) {
                return response()->json([
                    'message' => 'Google Calendar nije konfigurisan na serveru.',
                ], 503);
            }

            return redirect($this->frontendRedirect('error_config'));
        }

        $rateKey = 'google-calendar-connect:' . $staff->id;
        if (RateLimiter::tooManyAttempts($rateKey, 10)) {
            return response()->json([
                'message' => 'Previše pokušaja. Pokušajte ponovo za par minuta.',
            ], 429);
        }
        RateLimiter::hit($rateKey, 60);

        $authUrl = $this->googleCalendarSyncService->buildAuthorizationUrl($staff->id, (int) $request->user()->id);

        if ($this->wantsJson($request)) {
            return response()->json([
                'auth_url' => $authUrl,
                'configured' => true,
            ]);
        }

        return redirect()->away($authUrl);
    }

    /**
     * OAuth callback from Google.
     */
    public function callback(Request $request)
    {
        if ($request->filled('error')) {
            return redirect($this->frontendRedirect('oauth_cancelled'));
        }

        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');

        if ($code === '' || $state === '') {
            return redirect($this->frontendRedirect('oauth_missing_code'));
        }

        $payload = $this->googleCalendarSyncService->consumeOAuthState($state);
        if (!$payload || empty($payload['staff_id'])) {
            return redirect($this->frontendRedirect('oauth_invalid_state'));
        }

        $staff = Staff::find($payload['staff_id']);
        if (!$staff) {
            return redirect($this->frontendRedirect('oauth_invalid_user'));
        }

        try {
            $tokenPayload = $this->googleCalendarSyncService->exchangeAuthorizationCode($code);
            $email = null;
            if (!empty($tokenPayload['access_token'])) {
                $email = $this->googleCalendarSyncService->fetchGoogleAccountEmail($tokenPayload['access_token']);
            }

            $this->googleCalendarSyncService->storeConnection($staff, $tokenPayload, $email);
            BackfillStaffGoogleCalendar::dispatch($staff->id);

            return redirect($this->frontendRedirect('connected'));
        } catch (\Throwable $e) {
            Log::error('Google Calendar OAuth callback failed', [
                'staff_id' => $staff->id,
                'error' => $e->getMessage(),
            ]);

            return redirect($this->frontendRedirect('error_callback'));
        }
    }

    public function status(Request $request): JsonResponse
    {
        $staff = $this->resolveStaffOrFail($request);

        $connection = StaffCalendarConnection::query()
            ->where('staff_id', $staff->id)
            ->where('provider', StaffCalendarConnection::PROVIDER_GOOGLE)
            ->first();

        return response()->json([
            'configured' => $this->googleCalendarSyncService->isConfigured(),
            'connected' => (bool) ($connection && $connection->status === StaffCalendarConnection::STATUS_ACTIVE),
            'connection' => $connection ? [
                'provider' => $connection->provider,
                'status' => $connection->status,
                'google_account_email' => $connection->google_account_email,
                'calendar_id' => $connection->calendar_id,
                'connected_at' => optional($connection->connected_at)?->toIso8601String(),
                'last_synced_at' => optional($connection->last_synced_at)?->toIso8601String(),
                'last_error' => $connection->last_error,
            ] : null,
        ]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $staff = $this->resolveStaffOrFail($request);

        $connection = StaffCalendarConnection::query()
            ->where('staff_id', $staff->id)
            ->where('provider', StaffCalendarConnection::PROVIDER_GOOGLE)
            ->first();

        if (!$connection) {
            return response()->json([
                'message' => 'Google Calendar nije povezan.',
                'connected' => false,
            ]);
        }

        $deleteRemote = $request->boolean('delete_remote_events', true);
        $this->googleCalendarSyncService->disconnect($connection, $deleteRemote);

        return response()->json([
            'message' => 'Google Calendar je odspojen.',
            'connected' => false,
        ]);
    }

    public function syncNow(Request $request): JsonResponse
    {
        $staff = $this->resolveStaffOrFail($request);

        $connection = $this->googleCalendarSyncService->getActiveConnectionForStaff($staff->id);
        if (!$connection) {
            return response()->json([
                'message' => 'Povežite Google Calendar prije sinkronizacije.',
            ], 422);
        }

        $rateKey = 'google-calendar-sync-now:' . $staff->id;
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return response()->json([
                'message' => 'Sinkronizacija je već pokrenuta. Pričekajte malo.',
            ], 429);
        }
        RateLimiter::hit($rateKey, 120);

        BackfillStaffGoogleCalendar::dispatch($staff->id);

        return response()->json([
            'message' => 'Sinkronizacija je pokrenuta.',
        ]);
    }

    private function resolveStaffOrFail(Request $request): Staff
    {
        $user = $request->user();

        if (!$user || !$user->isStaff()) {
            abort(response()->json([
                'message' => 'Calendar sync is available only for staff accounts.',
            ], 403));
        }

        $staff = Staff::where('user_id', $user->id)->first();
        if (!$staff) {
            abort(response()->json([
                'message' => 'Staff profile not found.',
            ], 404));
        }

        return $staff;
    }

    private function wantsJson(Request $request): bool
    {
        if ($request->query('response') === 'json') {
            return true;
        }

        return $request->expectsJson() || $request->wantsJson() || $request->ajax();
    }

    private function frontendRedirect(string $status): string
    {
        $base = (string) config('google_calendar.frontend_redirect', '/dashboard?section=settings');
        $separator = str_contains($base, '?') ? '&' : '?';

        $frontend = rtrim((string) config('app.frontend_url', ''), '/');
        $path = $base . $separator . 'calendar_status=' . urlencode($status);

        if ($frontend !== '') {
            return $frontend . $path;
        }

        return $path;
    }
}
