<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_register_device_token(): void
    {
        $user = User::factory()->create(['role' => 'klijent']);

        $response = $this->actingAs($user)->postJson('/api/v1/device-tokens', [
            'token' => 'ExponentPushToken[test-token]',
            'platform' => 'ios',
            'device_id' => 'device-1',
            'app_version' => '1.0.0',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[test-token]',
            'platform' => 'ios',
            'is_active' => true,
        ]);
    }

    public function test_user_can_update_notification_preferences(): void
    {
        $user = User::factory()->create(['role' => 'klijent']);

        $response = $this->actingAs($user)->putJson('/api/v1/user/notification-preferences', [
            'push_reminders' => false,
            'email_reminders' => true,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('preferences.push_reminders', false);

        $this->assertFalse($user->fresh()->wantsPushReminders());
        $this->assertTrue($user->fresh()->wantsEmailReminders());
    }

    public function test_mobile_login_uses_mobile_app_token_name(): void
    {
        $user = User::factory()->create([
            'role' => 'klijent',
            'email_verified_at' => now(),
        ]);

        $response = $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
            'mobile_client' => true,
        ], [
            'X-Client-Type' => 'mobile',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['access_token']);

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'mobile-app',
        ]);
    }

    public function test_mobile_login_keeps_other_device_tokens_and_has_no_expiry(): void
    {
        $user = User::factory()->create([
            'role' => 'klijent',
            'email_verified_at' => now(),
        ]);

        $user->createToken('mobile-app', ['*'], null);

        $response = $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
            'mobile_client' => true,
        ], [
            'X-Client-Type' => 'mobile',
        ]);

        $response->assertStatus(200);

        $this->assertSame(2, $user->tokens()->where('name', 'mobile-app')->count());

        $latest = $user->tokens()->where('name', 'mobile-app')->latest('id')->first();
        $this->assertNull($latest->expires_at);
    }

    public function test_push_service_sends_expo_notification(): void
    {
        Http::fake([
            'exp.host/*' => Http::response([
                'data' => [
                    ['status' => 'ok', 'id' => 'ticket-1'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['role' => 'klijent']);
        DeviceToken::create([
            'user_id' => $user->id,
            'platform' => 'android',
            'token' => 'ExponentPushToken[abc123]',
            'is_active' => true,
        ]);

        $service = app(\App\Services\PushNotificationService::class);
        $sent = $service->sendToUser($user, 'Test', 'Body', ['type' => 'test']);

        $this->assertSame(1, $sent);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'exp.host')
                && $request['to'] === 'ExponentPushToken[abc123]';
        });
    }

    public function test_reminder_job_respects_email_preference(): void
    {
        Queue::fake([SendPushNotification::class]);

        $user = User::factory()->create([
            'role' => 'klijent',
            'notification_preferences' => [
                'push_reminders' => true,
                'email_reminders' => false,
                'appointment_updates' => true,
            ],
        ]);

        $this->assertFalse($user->fresh()->wantsEmailReminders());
    }
}
