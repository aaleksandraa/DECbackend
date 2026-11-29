<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class MetaDataDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_callback_rejects_request_without_app_secret(): void
    {
        Config::set('chatbot.meta.app_secret', '');

        $this->post('/api/v1/meta/data-deletion', [
            'signed_request' => 'abc.def',
        ])->assertStatus(503);
    }

    public function test_callback_rejects_invalid_signature(): void
    {
        Config::set('chatbot.meta.app_secret', 'test-meta-secret');

        $this->post('/api/v1/meta/data-deletion', [
            'signed_request' => $this->sign('{"user_id":"99"}', 'wrong-secret'),
        ])->assertStatus(400);
    }

    public function test_callback_returns_confirmation_for_valid_signature(): void
    {
        Config::set('chatbot.meta.app_secret', 'test-meta-secret');
        Config::set('app.frontend_url', 'https://frizerino.com');

        $response = $this->post('/api/v1/meta/data-deletion', [
            'signed_request' => $this->sign('{"user_id":"42","algorithm":"HMAC-SHA256"}', 'test-meta-secret'),
        ]);

        $response->assertOk();
        $code = $response->json('confirmation_code');
        $this->assertIsString($code);
        $this->assertSame('https://frizerino.com/brisanje-podataka?kod=' . $code, $response->json('url'));

        $this->getJson('/api/v1/meta/data-deletion/' . $code)
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $this->assertTrue(Cache::has('meta_data_deletion:' . $code));
    }

    private function sign(string $json, string $secret): string
    {
        $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $secret, true)), '+/', '-_'), '=');

        return $signature . '.' . $payload;
    }
}
