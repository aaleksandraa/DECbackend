<?php

namespace Tests\Feature;

use App\Jobs\BackfillStaffGoogleCalendar;
use App\Jobs\SyncAppointmentToGoogleCalendar;
use App\Models\Appointment;
use App\Models\AppointmentCalendarEvent;
use App\Models\Salon;
use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffCalendarConnection;
use App\Models\User;
use App\Services\CalendarFeedService;
use App\Services\GoogleCalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GoogleCalendarSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $staffUser;
    private Staff $staff;
    private Salon $salon;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'google_calendar.client_id' => 'test-client-id',
            'google_calendar.client_secret' => 'test-client-secret',
            'google_calendar.redirect_uri' => 'http://localhost/api/v1/public/calendar/google/callback',
            'app.frontend_url' => 'http://localhost:5173',
        ]);

        $this->salon = Salon::factory()->create(['status' => 'approved']);
        $this->staffUser = User::factory()->create(['role' => 'frizer']);
        $this->staff = Staff::factory()->create([
            'salon_id' => $this->salon->id,
            'user_id' => $this->staffUser->id,
            'is_active' => true,
        ]);
        $this->service = Service::factory()->create([
            'salon_id' => $this->salon->id,
            'duration' => 45,
            'price' => 30,
        ]);
        $this->staff->services()->attach($this->service->id);
    }

    public function test_staff_can_get_google_calendar_status_disconnected(): void
    {
        $response = $this->actingAs($this->staffUser)
            ->getJson('/api/v1/staff/me/calendar/google/status');

        $response->assertOk()
            ->assertJson([
                'configured' => true,
                'connected' => false,
                'connection' => null,
            ]);
    }

    public function test_connect_returns_auth_url_for_json_clients(): void
    {
        $response = $this->actingAs($this->staffUser)
            ->getJson('/api/v1/staff/me/calendar/google/connect?response=json');

        $response->assertOk()
            ->assertJsonStructure(['auth_url', 'configured']);

        $this->assertStringContainsString('accounts.google.com', $response->json('auth_url'));
        $this->assertStringContainsString('client_id=test-client-id', $response->json('auth_url'));
    }

    public function test_oauth_callback_stores_connection_and_dispatches_backfill(): void
    {
        Queue::fake();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'access-123',
                'refresh_token' => 'refresh-123',
                'expires_in' => 3600,
                'scope' => 'https://www.googleapis.com/auth/calendar.events',
            ], 200),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'email' => 'frizer@gmail.com',
            ], 200),
        ]);

        $service = app(GoogleCalendarSyncService::class);
        $authUrl = $service->buildAuthorizationUrl($this->staff->id, $this->staffUser->id);
        parse_str(parse_url($authUrl, PHP_URL_QUERY), $query);
        $state = $query['state'] ?? null;
        $this->assertNotEmpty($state);

        $response = $this->get('/api/v1/public/calendar/google/callback?code=auth-code&state=' . $state);

        $response->assertRedirect();
        $this->assertStringContainsString('calendar_status=connected', $response->headers->get('Location'));

        $this->assertDatabaseHas('staff_calendar_connections', [
            'staff_id' => $this->staff->id,
            'provider' => 'google',
            'google_account_email' => 'frizer@gmail.com',
            'status' => 'active',
        ]);

        Queue::assertPushed(BackfillStaffGoogleCalendar::class, function (BackfillStaffGoogleCalendar $job) {
            return $job->staffId === $this->staff->id;
        });
    }

    public function test_appointment_save_dispatches_google_sync_job_when_connected(): void
    {
        Queue::fake();

        StaffCalendarConnection::create([
            'staff_id' => $this->staff->id,
            'provider' => StaffCalendarConnection::PROVIDER_GOOGLE,
            'google_account_email' => 'frizer@gmail.com',
            'access_token' => 'access',
            'refresh_token' => 'refresh',
            'token_expires_at' => now()->addHour(),
            'status' => StaffCalendarConnection::STATUS_ACTIVE,
            'calendar_id' => 'primary',
            'connected_at' => now(),
        ]);

        $appointment = Appointment::factory()->create([
            'salon_id' => $this->salon->id,
            'staff_id' => $this->staff->id,
            'service_id' => $this->service->id,
            'client_id' => User::factory()->create(['role' => 'klijent'])->id,
            'status' => 'confirmed',
            'date' => now()->addDay()->toDateString(),
            'time' => '10:00:00',
            'end_time' => '10:45:00',
        ]);

        Queue::assertPushed(SyncAppointmentToGoogleCalendar::class, function (SyncAppointmentToGoogleCalendar $job) use ($appointment) {
            return $job->appointmentId === $appointment->id && $job->action === 'upsert';
        });
    }

    public function test_sync_service_creates_google_event_and_mapping(): void
    {
        Queue::fake();
        Http::fake([
            'https://www.googleapis.com/calendar/v3/*' => Http::response([
                'id' => 'google-event-1',
            ], 200),
        ]);

        $connection = StaffCalendarConnection::create([
            'staff_id' => $this->staff->id,
            'provider' => StaffCalendarConnection::PROVIDER_GOOGLE,
            'google_account_email' => 'frizer@gmail.com',
            'access_token' => 'access',
            'refresh_token' => 'refresh',
            'token_expires_at' => now()->addHour(),
            'status' => StaffCalendarConnection::STATUS_ACTIVE,
            'calendar_id' => 'primary',
            'connected_at' => now(),
        ]);

        $appointment = Appointment::factory()->create([
            'salon_id' => $this->salon->id,
            'staff_id' => $this->staff->id,
            'service_id' => $this->service->id,
            'client_id' => User::factory()->create(['role' => 'klijent'])->id,
            'client_name' => 'Ana Anic',
            'status' => 'confirmed',
            'date' => now()->addDays(2)->toDateString(),
            'time' => '11:00:00',
            'end_time' => '11:45:00',
            'total_price' => 30,
        ]);

        app(GoogleCalendarSyncService::class)->syncAppointment($appointment->fresh(['salon', 'service', 'staff.salon']));

        $this->assertDatabaseHas('appointment_calendar_events', [
            'appointment_id' => $appointment->id,
            'staff_id' => $this->staff->id,
            'provider' => 'google',
            'external_event_id' => 'google-event-1',
            'sync_status' => 'synced',
        ]);

        $connection->refresh();
        $this->assertNotNull($connection->last_synced_at);
    }

    public function test_disconnect_removes_connection_and_mappings(): void
    {
        Queue::fake();
        Http::fake([
            'https://www.googleapis.com/calendar/v3/*' => Http::response(null, 204),
            'https://oauth2.googleapis.com/revoke' => Http::response([], 200),
        ]);

        $connection = StaffCalendarConnection::create([
            'staff_id' => $this->staff->id,
            'provider' => StaffCalendarConnection::PROVIDER_GOOGLE,
            'google_account_email' => 'frizer@gmail.com',
            'access_token' => 'access',
            'refresh_token' => 'refresh',
            'token_expires_at' => now()->addHour(),
            'status' => StaffCalendarConnection::STATUS_ACTIVE,
            'calendar_id' => 'primary',
            'connected_at' => now(),
        ]);

        $appointment = Appointment::factory()->create([
            'salon_id' => $this->salon->id,
            'staff_id' => $this->staff->id,
            'service_id' => $this->service->id,
            'status' => 'confirmed',
            'date' => now()->addDay()->toDateString(),
            'time' => '12:00:00',
            'end_time' => '12:45:00',
        ]);

        AppointmentCalendarEvent::create([
            'appointment_id' => $appointment->id,
            'staff_id' => $this->staff->id,
            'provider' => 'google',
            'external_event_id' => 'evt-1',
            'external_calendar_id' => 'primary',
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);

        $response = $this->actingAs($this->staffUser)
            ->postJson('/api/v1/staff/me/calendar/google/disconnect', [
                'delete_remote_events' => true,
            ]);

        $response->assertOk()->assertJson(['connected' => false]);
        $this->assertDatabaseMissing('staff_calendar_connections', ['id' => $connection->id]);
        $this->assertDatabaseMissing('appointment_calendar_events', [
            'appointment_id' => $appointment->id,
            'provider' => 'google',
        ]);
    }

    public function test_salon_owner_can_list_staff_calendar_sync(): void
    {
        $owner = User::factory()->create(['role' => 'salon']);
        $this->salon->update(['owner_id' => $owner->id]);

        $response = $this->actingAs($owner)->getJson('/api/v1/salon/calendar-sync');

        $response->assertOk()
            ->assertJsonPath('salon_id', $this->salon->id)
            ->assertJsonStructure([
                'google_configured',
                'staff' => [
                    ['staff_id', 'staff_name', 'calendar' => ['feed_url', 'webcal_url'], 'google'],
                ],
            ]);
    }

    public function test_ics_feed_keeps_cancelled_events_with_stable_uid(): void
    {
        $token = app(CalendarFeedService::class)->ensureFeedToken($this->staff);

        $appointment = Appointment::factory()->create([
            'salon_id' => $this->salon->id,
            'staff_id' => $this->staff->id,
            'service_id' => $this->service->id,
            'status' => 'cancelled',
            'date' => now()->addDay()->toDateString(),
            'time' => '13:00:00',
            'end_time' => '13:45:00',
        ]);

        $response = $this->get('/api/v1/public/calendar/staff/' . $token . '.ics');
        $response->assertOk();
        $body = $response->getContent();

        $this->assertStringContainsString('STATUS:CANCELLED', $body);
        $this->assertStringContainsString(
            'UID:frizerino-staff-' . $this->staff->id . '-appointment-' . $appointment->id . '@frizerino.com',
            $body
        );
        $this->assertStringContainsString('SEQUENCE:', $body);
        $this->assertTrue($response->headers->has('ETag'));
    }
}
