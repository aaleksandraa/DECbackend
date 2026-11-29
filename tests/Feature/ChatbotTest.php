<?php

namespace Tests\Feature;

use App\Jobs\ProcessMetaWebhookEvent;
use App\Models\ChatbotConversation;
use App\Models\Salon;
use App\Models\Service;
use App\Models\SocialIntegration;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chatbot\ConversationService;
use App\Services\Chatbot\MetaInboundEventProcessor;
use App\Support\PhoneValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class ChatbotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('chatbot.enabled', true);
        Config::set('chatbot.meta.app_secret', 'test-meta-secret');
        Config::set('chatbot.meta.verify_webhook_signature', true);
        Config::set('chatbot.meta.webhook_verify_token', 'verify-token');
        Config::set('services.n8n.api_key', 'test-n8n-key');
    }

    public function test_webhook_rejects_missing_signature(): void
    {
        $response = $this->postJson('/api/v1/chatbot/webhook', [
            'object' => 'page',
            'entry' => [],
        ]);

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Missing signature']);
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        $payload = json_encode([
            'object' => 'page',
            'entry' => [],
        ], JSON_THROW_ON_ERROR);

        $response = $this->call(
            'POST',
            '/api/v1/chatbot/webhook',
            [],
            [],
            [],
            [
                'HTTP_X-Hub-Signature-256' => 'sha256=invalid',
                'CONTENT_TYPE' => 'application/json',
            ],
            $payload
        );

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Invalid signature']);
    }

    public function test_webhook_accepts_valid_signature_and_queues_events(): void
    {
        Bus::fake();

        $payload = json_encode([
            'object' => 'page',
            'entry' => [
                [
                    'messaging' => [
                        [
                            'sender' => ['id' => 'user-1'],
                            'recipient' => ['id' => 'page-1'],
                            'message' => [
                                'mid' => 'mid-1',
                                'text' => 'Zdravo',
                            ],
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $signature = 'sha256=' . hash_hmac('sha256', $payload, 'test-meta-secret');

        $response = $this->call(
            'POST',
            '/api/v1/chatbot/webhook',
            [],
            [],
            [],
            [
                'HTTP_X-Hub-Signature-256' => $signature,
                'CONTENT_TYPE' => 'application/json',
            ],
            $payload
        );

        $response->assertOk();
        $response->assertJson(['success' => true, 'queued' => 1]);

        Bus::assertDispatched(ProcessMetaWebhookEvent::class);
    }

    public function test_legacy_message_endpoint_never_returns_access_token(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'message_id' => 'outbound-1',
                'recipient_id' => 'user-1',
            ], 200),
        ]);

        $owner = User::factory()->create(['role' => 'salon']);
        $salon = Salon::factory()->create([
            'owner_id' => $owner->id,
            'social_integrations_enabled' => true,
            'chatbot_enabled' => true,
        ]);

        SocialIntegration::create([
            'salon_id' => $salon->id,
            'provider' => 'meta',
            'platform' => 'both',
            'connection_mode' => SocialIntegration::CONNECTION_MODE_FACEBOOK_PAGE,
            'fb_page_id' => 'page-1',
            'fb_page_name' => 'Test Page',
            'access_token' => 'page-token-secret',
            'token_type' => 'page_access_token',
            'status' => 'active',
            'auto_reply_enabled' => true,
            'webhook_verified' => true,
        ]);

        $response = $this->postJson('/api/v1/chatbot/message', [
            'recipient_id' => 'page-1',
            'thread_id' => 'thread-1',
            'sender_psid' => 'user-1',
            'message_text' => 'Koliko kosta sisanje?',
            'platform' => 'facebook',
        ], [
            'X-API-Key' => 'test-n8n-key',
        ]);

        $response->assertOk();
        $response->assertJsonMissing(['access_token' => 'page-token-secret']);
        $this->assertArrayNotHasKey('access_token', $response->json('data') ?? []);
    }

    public function test_conversation_service_sticky_human_handoff(): void
    {
        $owner = User::factory()->create(['role' => 'salon']);
        $salon = Salon::factory()->create([
            'owner_id' => $owner->id,
            'social_integrations_enabled' => true,
            'chatbot_enabled' => true,
        ]);

        $integration = SocialIntegration::create([
            'salon_id' => $salon->id,
            'provider' => 'meta',
            'platform' => 'both',
            'connection_mode' => SocialIntegration::CONNECTION_MODE_FACEBOOK_PAGE,
            'fb_page_id' => 'page-2',
            'fb_page_name' => 'Test Page',
            'access_token' => 'page-token-secret',
            'token_type' => 'page_access_token',
            'status' => 'active',
            'auto_reply_enabled' => true,
            'webhook_verified' => true,
        ]);

        $conversation = ChatbotConversation::create([
            'salon_id' => $salon->id,
            'social_integration_id' => $integration->id,
            'platform' => 'facebook',
            'thread_id' => 'thread-2',
            'sender_psid' => 'user-2',
            'state' => ChatbotConversation::STATE_COLLECTING_SERVICE,
            'requires_human' => true,
            'context' => [],
            'started_at' => now(),
        ]);

        /** @var ConversationService $service */
        $service = app(ConversationService::class);

        $result = $service->processMessage(
            salon: $salon,
            threadId: 'thread-2',
            senderPsid: 'user-2',
            messageText: 'Jos jedna poruka',
            metaPayload: [
                'platform' => 'facebook',
                'social_integration_id' => $integration->id,
            ]
        );

        $this->assertSame('human_takeover', $result['action']);
        $this->assertTrue($result['requires_human']);
        $this->assertSame($conversation->id, $result['conversation_id']);
    }

    public function test_normalize_chatbot_time_formats(): void
    {
        /** @var ConversationService $service */
        $service = app(ConversationService::class);
        $method = new ReflectionMethod($service, 'normalizeChatbotTime');
        $method->setAccessible(true);

        $this->assertSame('14:00', $method->invoke($service, '14h'));
        $this->assertSame('09:00', $method->invoke($service, '9'));
        $this->assertSame('14:30', $method->invoke($service, '14:30'));
        $this->assertSame('14:00', $method->invoke($service, 'popodne'));
    }

    public function test_oauth_callback_rejects_invalid_state(): void
    {
        $owner = User::factory()->create(['role' => 'salon']);
        Salon::factory()->create([
            'owner_id' => $owner->id,
            'social_integrations_enabled' => true,
        ]);

        $response = $this->actingAs($owner)
            ->withSession(['oauth_state' => base64_encode(json_encode(['salon_id' => 1, 'user_id' => $owner->id, 'timestamp' => now()->timestamp]))])
            ->get('/api/v1/admin/social-integrations/callback?code=test-code&state=invalid-state');

        $response->assertRedirect();
        $this->assertStringContainsString('social_status=oauth_invalid_state', $response->headers->get('Location'));
    }

    public function test_confirmation_message_creates_chatbot_booking(): void
    {
        $owner = User::factory()->create(['role' => 'salon']);
        $salon = Salon::factory()->create([
            'owner_id' => $owner->id,
            'social_integrations_enabled' => true,
            'chatbot_enabled' => true,
        ]);

        $service = Service::factory()->create([
            'salon_id' => $salon->id,
            'name' => 'Sisanje',
            'duration' => 30,
            'is_active' => true,
        ]);

        $staff = Staff::factory()->create([
            'salon_id' => $salon->id,
            'is_active' => true,
        ]);
        $staff->services()->attach($service->id);

        $integration = SocialIntegration::create([
            'salon_id' => $salon->id,
            'provider' => 'meta',
            'platform' => 'both',
            'connection_mode' => SocialIntegration::CONNECTION_MODE_FACEBOOK_PAGE,
            'fb_page_id' => 'page-3',
            'fb_page_name' => 'Test Page',
            'access_token' => 'page-token-secret',
            'token_type' => 'page_access_token',
            'status' => 'active',
            'auto_reply_enabled' => true,
            'webhook_verified' => true,
        ]);

        $bookingDate = now()->addDays(2)->format('Y-m-d');

        $conversation = ChatbotConversation::create([
            'salon_id' => $salon->id,
            'social_integration_id' => $integration->id,
            'platform' => 'instagram',
            'thread_id' => 'thread-3',
            'sender_psid' => 'user-3',
            'state' => ChatbotConversation::STATE_CONFIRMING,
            'context' => [
                'service' => 'Sisanje',
                'date' => $bookingDate,
                'time' => '14h',
                'client_name' => 'Ana Anic',
                'client_phone' => '061123456',
            ],
            'started_at' => now(),
        ]);

        /** @var ConversationService $service */
        $conversationService = app(ConversationService::class);

        $result = $conversationService->processMessage(
            salon: $salon,
            threadId: 'thread-3',
            senderPsid: 'user-3',
            messageText: 'da',
            metaPayload: [
                'platform' => 'instagram',
                'social_integration_id' => $integration->id,
            ]
        );

        $this->assertSame('booking_success', $result['action']);
        $this->assertTrue($result['booking_created']);

        $conversation->refresh();
        $this->assertSame(ChatbotConversation::STATE_BOOKED, $conversation->state);
        $this->assertNotNull($conversation->appointment_id);

        $this->assertDatabaseHas('appointments', [
            'id' => $conversation->appointment_id,
            'salon_id' => $salon->id,
            'booking_source' => 'chatbot',
            'client_name' => 'Ana Anic',
            'client_phone' => '061123456',
        ]);
    }

    public function test_strict_confirmation_rejects_partial_match(): void
    {
        /** @var ConversationService $service */
        $service = app(ConversationService::class);
        $method = new ReflectionMethod($service, 'isConfirmationMessage');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke($service, 'nije ok'));
        $this->assertFalse($method->invoke($service, 'ne dam'));
        $this->assertTrue($method->invoke($service, 'da'));
        $this->assertTrue($method->invoke($service, 'Potvrdjujem'));
    }

    public function test_staff_cannot_disconnect_social_integration(): void
    {
        $owner = User::factory()->create(['role' => 'salon']);
        $salon = Salon::factory()->create([
            'owner_id' => $owner->id,
            'social_integrations_enabled' => true,
            'chatbot_enabled' => true,
        ]);

        $staffUser = User::factory()->create(['role' => 'frizer']);
        Staff::factory()->create([
            'salon_id' => $salon->id,
            'user_id' => $staffUser->id,
        ]);

        SocialIntegration::create([
            'salon_id' => $salon->id,
            'provider' => 'meta',
            'platform' => 'both',
            'connection_mode' => SocialIntegration::CONNECTION_MODE_FACEBOOK_PAGE,
            'fb_page_id' => 'page-staff',
            'fb_page_name' => 'Test Page',
            'access_token' => 'page-token-secret',
            'token_type' => 'page_access_token',
            'status' => 'active',
            'auto_reply_enabled' => true,
        ]);

        $response = $this->actingAs($staffUser)
            ->postJson('/api/v1/admin/social-integrations/disconnect');

        $response->assertStatus(403);
        $response->assertJson(['code' => 'salon_owner_required']);
    }

    public function test_phone_validator_normalizes_bosnian_numbers(): void
    {
        $this->assertTrue(PhoneValidator::isValid('061123456'));
        $this->assertSame('061123456', PhoneValidator::normalize('+38761123456'));
    }

    public function test_outside_hours_sends_template_once(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'message_id' => 'outside-hours-1',
                'recipient_id' => 'user-outside',
            ], 200),
        ]);

        $owner = User::factory()->create(['role' => 'salon']);
        $salon = Salon::factory()->create([
            'owner_id' => $owner->id,
            'social_integrations_enabled' => true,
            'chatbot_enabled' => true,
            'working_hours' => [
                'monday' => ['is_open' => false],
                'tuesday' => ['is_open' => false],
                'wednesday' => ['is_open' => false],
                'thursday' => ['is_open' => false],
                'friday' => ['is_open' => false],
                'saturday' => ['is_open' => false],
                'sunday' => ['is_open' => false],
            ],
        ]);

        $integration = SocialIntegration::create([
            'salon_id' => $salon->id,
            'provider' => 'meta',
            'platform' => 'both',
            'connection_mode' => SocialIntegration::CONNECTION_MODE_FACEBOOK_PAGE,
            'fb_page_id' => 'page-outside',
            'fb_page_name' => 'Test Page',
            'access_token' => 'page-token-secret',
            'token_type' => 'page_access_token',
            'status' => 'active',
            'auto_reply_enabled' => true,
            'business_hours_only' => true,
            'webhook_verified' => true,
        ]);

        /** @var MetaInboundEventProcessor $processor */
        $processor = app(MetaInboundEventProcessor::class);

        $event = [
            'recipient_id' => 'page-outside',
            'thread_id' => 'thread-outside',
            'sender_psid' => 'user-outside',
            'message_text' => 'Zdravo',
            'platform' => 'facebook',
            'meta_payload' => ['message_id' => 'mid-outside-1'],
        ];

        $first = $processor->process($event, false, true);
        $second = $processor->process([
            ...$event,
            'meta_payload' => ['message_id' => 'mid-outside-2'],
        ], false, true);

        $this->assertSame('processed', $first);
        $this->assertSame('skipped', $second);
        Http::assertSentCount(1);
    }
}
