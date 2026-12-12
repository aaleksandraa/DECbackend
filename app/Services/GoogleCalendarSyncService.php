<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\AppointmentCalendarEvent;
use App\Models\Staff;
use App\Models\StaffCalendarConnection;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GoogleCalendarSyncService
{
    public function __construct(
        private readonly CalendarFeedService $calendarFeedService
    ) {}

    public function isConfigured(): bool
    {
        return filled(config('google_calendar.client_id'))
            && filled(config('google_calendar.client_secret'))
            && filled(config('google_calendar.redirect_uri'));
    }

    public function buildAuthorizationUrl(int $staffId, int $userId): string
    {
        $state = Str::random(40);
        cache()->put($this->oauthStateCacheKey($state), [
            'staff_id' => $staffId,
            'user_id' => $userId,
        ], now()->addSeconds((int) config('google_calendar.oauth_state_ttl_seconds', 600)));

        $query = http_build_query([
            'client_id' => config('google_calendar.client_id'),
            'redirect_uri' => config('google_calendar.redirect_uri'),
            'response_type' => 'code',
            'scope' => implode(' ', config('google_calendar.scopes', [])),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);

        return rtrim((string) config('google_calendar.auth_url'), '?') . '?' . $query;
    }

    public function consumeOAuthState(string $state): ?array
    {
        $key = $this->oauthStateCacheKey($state);
        $payload = cache()->pull($key);

        return is_array($payload) ? $payload : null;
    }

    public function exchangeAuthorizationCode(string $code): array
    {
        $response = Http::asForm()->post((string) config('google_calendar.token_url'), [
            'code' => $code,
            'client_id' => config('google_calendar.client_id'),
            'client_secret' => config('google_calendar.client_secret'),
            'redirect_uri' => config('google_calendar.redirect_uri'),
            'grant_type' => 'authorization_code',
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException('Google token exchange failed: ' . $response->body());
        }

        return $response->json();
    }

    public function fetchGoogleAccountEmail(string $accessToken): ?string
    {
        $response = Http::withToken($accessToken)
            ->get((string) config('google_calendar.userinfo_url'));

        if (!$response->successful()) {
            return null;
        }

        return $response->json('email');
    }

    public function storeConnection(Staff $staff, array $tokenPayload, ?string $email = null): StaffCalendarConnection
    {
        $scopes = isset($tokenPayload['scope'])
            ? preg_split('/\s+/', (string) $tokenPayload['scope'])
            : config('google_calendar.scopes');

        $connection = StaffCalendarConnection::firstOrNew([
            'staff_id' => $staff->id,
            'provider' => StaffCalendarConnection::PROVIDER_GOOGLE,
        ]);

        $connection->fill([
            'google_account_email' => $email,
            'access_token' => $tokenPayload['access_token'] ?? null,
            'token_expires_at' => isset($tokenPayload['expires_in'])
                ? now()->addSeconds((int) $tokenPayload['expires_in'] - 60)
                : null,
            'scopes' => array_values(array_filter((array) $scopes)),
            'status' => StaffCalendarConnection::STATUS_ACTIVE,
            'calendar_id' => $connection->calendar_id ?: 'primary',
            'connected_at' => now(),
            'last_error' => null,
        ]);

        if (!empty($tokenPayload['refresh_token'])) {
            $connection->refresh_token = $tokenPayload['refresh_token'];
        } elseif (!$connection->exists) {
            $connection->refresh_token = null;
        }

        $connection->save();

        return $connection->fresh();
    }

    public function getActiveConnectionForStaff(int $staffId): ?StaffCalendarConnection
    {
        return StaffCalendarConnection::query()
            ->where('staff_id', $staffId)
            ->where('provider', StaffCalendarConnection::PROVIDER_GOOGLE)
            ->where('status', StaffCalendarConnection::STATUS_ACTIVE)
            ->first();
    }

    public function syncAppointment(Appointment $appointment, string $action = 'upsert'): void
    {
        if (!$appointment->staff_id) {
            return;
        }

        $connection = $this->getActiveConnectionForStaff((int) $appointment->staff_id);
        if (!$connection) {
            return;
        }

        $appointment->loadMissing(['salon', 'service', 'staff.salon']);

        try {
            $accessToken = $this->ensureValidAccessToken($connection);
            if (!$accessToken) {
                return;
            }

            if ($action === 'delete' || $appointment->trashed()) {
                $this->deleteExternalEvent($connection, $appointment, $accessToken);
                return;
            }

            if ($appointment->status === 'cancelled') {
                $this->upsertExternalEvent($connection, $appointment, $accessToken, cancelled: true);
                return;
            }

            $this->upsertExternalEvent($connection, $appointment, $accessToken, cancelled: false);
            $connection->forceFill([
                'last_synced_at' => now(),
                'last_error' => null,
                'status' => StaffCalendarConnection::STATUS_ACTIVE,
            ])->save();
        } catch (\Throwable $e) {
            Log::warning('Google Calendar sync failed', [
                'appointment_id' => $appointment->id,
                'staff_id' => $appointment->staff_id,
                'error' => $e->getMessage(),
            ]);

            $connection->forceFill([
                'status' => StaffCalendarConnection::STATUS_ERROR,
                'last_error' => Str::limit($e->getMessage(), 1000),
            ])->save();

            throw $e;
        }
    }

    public function backfillStaff(Staff $staff): int
    {
        $connection = $this->getActiveConnectionForStaff($staff->id);
        if (!$connection) {
            return 0;
        }

        $from = Carbon::now(config('google_calendar.timezone', 'Europe/Sarajevo'))->subMonth()->startOfDay();
        $to = Carbon::now(config('google_calendar.timezone', 'Europe/Sarajevo'))->addMonths(12)->endOfDay();

        $appointments = Appointment::with(['salon', 'service', 'staff.salon'])
            ->where('staff_id', $staff->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('status', ['pending', 'confirmed', 'in_progress', 'completed', 'cancelled'])
            ->orderBy('date')
            ->orderBy('time')
            ->get();

        $synced = 0;
        foreach ($appointments as $appointment) {
            $this->syncAppointment($appointment, 'upsert');
            $synced++;
        }

        $connection->forceFill([
            'last_synced_at' => now(),
            'last_error' => null,
            'status' => StaffCalendarConnection::STATUS_ACTIVE,
        ])->save();

        return $synced;
    }

    public function disconnect(StaffCalendarConnection $connection, bool $deleteRemoteEvents = true): void
    {
        if ($deleteRemoteEvents) {
            $events = AppointmentCalendarEvent::query()
                ->where('staff_id', $connection->staff_id)
                ->where('provider', AppointmentCalendarEvent::PROVIDER_GOOGLE)
                ->whereNotNull('external_event_id')
                ->get();

            try {
                $accessToken = $this->ensureValidAccessToken($connection);
                if ($accessToken) {
                    foreach ($events as $event) {
                        $this->requestDeleteEvent($connection, $event->external_event_id, $accessToken);
                    }
                }
            } catch (\Throwable $e) {
                Log::info('Google Calendar disconnect cleanup skipped', [
                    'staff_id' => $connection->staff_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        AppointmentCalendarEvent::query()
            ->where('staff_id', $connection->staff_id)
            ->where('provider', AppointmentCalendarEvent::PROVIDER_GOOGLE)
            ->delete();

        if ($connection->access_token || $connection->refresh_token) {
            $token = $connection->refresh_token ?: $connection->access_token;
            try {
                Http::asForm()->post((string) config('google_calendar.revoke_url'), [
                    'token' => $token,
                ]);
            } catch (\Throwable) {
                // ignore revoke failures
            }
        }

        $connection->forceFill([
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'status' => StaffCalendarConnection::STATUS_REVOKED,
            'last_error' => null,
        ])->save();

        $connection->delete();
    }

    private function ensureValidAccessToken(StaffCalendarConnection $connection): ?string
    {
        if ($connection->access_token && $connection->token_expires_at && $connection->token_expires_at->isFuture()) {
            return $connection->access_token;
        }

        if (!$connection->refresh_token) {
            $connection->forceFill([
                'status' => StaffCalendarConnection::STATUS_ERROR,
                'last_error' => 'Missing Google refresh token. Reconnect Google Calendar.',
            ])->save();

            return null;
        }

        $response = Http::asForm()->post((string) config('google_calendar.token_url'), [
            'client_id' => config('google_calendar.client_id'),
            'client_secret' => config('google_calendar.client_secret'),
            'refresh_token' => $connection->refresh_token,
            'grant_type' => 'refresh_token',
        ]);

        if (!$response->successful()) {
            $connection->forceFill([
                'status' => StaffCalendarConnection::STATUS_ERROR,
                'last_error' => 'Google token refresh failed.',
            ])->save();

            return null;
        }

        $payload = $response->json();
        $connection->forceFill([
            'access_token' => $payload['access_token'] ?? $connection->access_token,
            'token_expires_at' => isset($payload['expires_in'])
                ? now()->addSeconds((int) $payload['expires_in'] - 60)
                : $connection->token_expires_at,
            'status' => StaffCalendarConnection::STATUS_ACTIVE,
            'last_error' => null,
        ])->save();

        return $connection->fresh()->access_token;
    }

    private function upsertExternalEvent(
        StaffCalendarConnection $connection,
        Appointment $appointment,
        string $accessToken,
        bool $cancelled
    ): void {
        $staff = $appointment->staff ?? Staff::find($appointment->staff_id);
        if (!$staff) {
            return;
        }

        $payload = $this->calendarFeedService->buildEventPayload($staff, $appointment);
        if ($payload === null) {
            return;
        }

        $timezone = (string) config('google_calendar.timezone', 'Europe/Sarajevo');
        $body = [
            'summary' => $payload['summary'],
            'description' => $payload['description'],
            'location' => $payload['location'],
            'start' => [
                'dateTime' => $payload['start']->toAtomString(),
                'timeZone' => $timezone,
            ],
            'end' => [
                'dateTime' => $payload['end']->toAtomString(),
                'timeZone' => $timezone,
            ],
            'status' => $cancelled ? 'cancelled' : 'confirmed',
            'transparency' => $cancelled ? 'transparent' : 'opaque',
            'extendedProperties' => [
                'private' => [
                    'frizerino_uid' => $payload['uid'],
                    'frizerino_appointment_id' => (string) $appointment->id,
                    'frizerino_staff_id' => (string) $staff->id,
                ],
            ],
        ];

        $mapping = AppointmentCalendarEvent::query()
            ->where('appointment_id', $appointment->id)
            ->where('provider', AppointmentCalendarEvent::PROVIDER_GOOGLE)
            ->first();

        $calendarId = rawurlencode($connection->calendar_id ?: 'primary');

        if ($mapping?->external_event_id) {
            $response = Http::withToken($accessToken)
                ->put(
                    rtrim((string) config('google_calendar.api_base'), '/') . "/calendars/{$calendarId}/events/" . rawurlencode($mapping->external_event_id),
                    $body
                );

            if ($response->status() === 404) {
                $mapping = null;
            } elseif (!$response->successful()) {
                throw new \RuntimeException('Google event update failed: ' . $response->body());
            } else {
                $mapping->forceFill([
                    'external_calendar_id' => $connection->calendar_id ?: 'primary',
                    'sync_status' => AppointmentCalendarEvent::STATUS_SYNCED,
                    'last_synced_at' => now(),
                ])->save();

                return;
            }
        }

        $response = Http::withToken($accessToken)
            ->post(
                rtrim((string) config('google_calendar.api_base'), '/') . "/calendars/{$calendarId}/events",
                $body
            );

        if (!$response->successful()) {
            throw new \RuntimeException('Google event create failed: ' . $response->body());
        }

        $eventId = (string) $response->json('id');

        AppointmentCalendarEvent::updateOrCreate(
            [
                'appointment_id' => $appointment->id,
                'provider' => AppointmentCalendarEvent::PROVIDER_GOOGLE,
            ],
            [
                'staff_id' => $staff->id,
                'external_event_id' => $eventId,
                'external_calendar_id' => $connection->calendar_id ?: 'primary',
                'sync_status' => AppointmentCalendarEvent::STATUS_SYNCED,
                'last_synced_at' => now(),
            ]
        );
    }

    private function deleteExternalEvent(
        StaffCalendarConnection $connection,
        Appointment $appointment,
        string $accessToken
    ): void {
        $mapping = AppointmentCalendarEvent::query()
            ->where('appointment_id', $appointment->id)
            ->where('provider', AppointmentCalendarEvent::PROVIDER_GOOGLE)
            ->first();

        if (!$mapping?->external_event_id) {
            return;
        }

        $this->requestDeleteEvent($connection, $mapping->external_event_id, $accessToken);
        $mapping->delete();
    }

    private function requestDeleteEvent(
        StaffCalendarConnection $connection,
        string $eventId,
        string $accessToken
    ): void {
        $calendarId = rawurlencode($connection->calendar_id ?: 'primary');
        $response = Http::withToken($accessToken)->delete(
            rtrim((string) config('google_calendar.api_base'), '/') . "/calendars/{$calendarId}/events/" . rawurlencode($eventId)
        );

        if (!$response->successful() && !in_array($response->status(), [404, 410], true)) {
            throw new \RuntimeException('Google event delete failed: ' . $response->body());
        }
    }

    private function oauthStateCacheKey(string $state): string
    {
        return 'google_calendar_oauth_state:' . $state;
    }
}
