<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ConsultationLead;
use App\Models\Setting;
use App\Models\User;
use App\Services\AiConsultantService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformWhatsAppResponderTest extends TestCase
{
    use RefreshDatabase;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->secret = (string) config('whatsapp.gateway_secret', 'tedallal_wa_dev_only_key');
        config(['whatsapp.gateway_secret' => $this->secret]);
        Cache::flush();
    }

    public function test_platform_whatsapp_inbound_triggers_ai_reply_and_records_diagnostics(): void
    {
        config(['services.gemini.api_key' => null]);
        Setting::set('platform_whatsapp_ai_enabled', '1');
        Setting::set('platform_whatsapp_phone', '963988776655');

        $res = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'platform_message.received',
                'session_id' => 'platform',
                'from' => '963944556677',
                'sender_name' => 'أبو طارق',
                'text' => 'مرحبا، كم تكلفة الاشتراك الشهري؟',
            ]);

        $res->assertOk()
            ->assertJson(['success' => true]);

        $reply = $res->json('auto_reply_text');
        $this->assertNotEmpty($reply);
        $this->assertStringContainsString('تَدلّل', $reply);

        $this->assertDatabaseHas('consultation_leads', [
            'phone' => '963944556677',
        ]);

        $diag = Cache::get('platform_wa_diagnostics');
        $this->assertIsArray($diag);
        $this->assertSame('replied', $diag['last_outcome'] ?? null);
        $this->assertSame('963944556677', $diag['last_inbound_from'] ?? null);
    }

    public function test_owner_fallback_phone_can_test_ai_and_self_loop_is_safely_guarded(): void
    {
        config(['services.gemini.api_key' => null]);
        Setting::set('platform_whatsapp_ai_enabled', '1');
        Setting::set('platform_whatsapp_phone', '963988776655');

        // Testing from default platform fallback phone against a separate paired bot must respond normally
        $ownerTestRes = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'platform_message.received',
                'session_id' => 'platform',
                'from' => '963947064593',
                'text' => 'مرحبا بدي أعرف عن المنصة',
            ]);

        $ownerTestRes->assertOk();
        $this->assertNotEmpty($ownerTestRes->json('auto_reply_text'));

        // Exact self-loop from the connected bot phone is ignored unless explicit test keyword is sent
        $selfLoopRes = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'platform_message.received',
                'session_id' => 'platform',
                'from' => '963988776655',
                'text' => 'رسالة صادرة مكررة',
            ]);

        $selfLoopRes->assertOk()->assertJson(['self_loop_ignored' => true]);
        $this->assertNull($selfLoopRes->json('auto_reply_text'));

        $explicitTestRes = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'platform_message.received',
                'session_id' => 'platform',
                'from' => '963988776655',
                'text' => '#تجربة',
            ]);

        $explicitTestRes->assertOk();
        $this->assertNotEmpty($explicitTestRes->json('auto_reply_text'));
    }

    public function test_human_takeover_and_resume_work_across_normalized_phone_formats(): void
    {
        config(['services.gemini.api_key' => null]);
        Setting::set('platform_whatsapp_ai_enabled', '1');
        Setting::set('platform_whatsapp_phone', '963988776655');

        // Owner replies using local format -> normalized key is paused
        $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'platform_message.sent_by_owner',
                'session_id' => 'platform',
                'to' => '0933123456',
                'text' => 'أهلاً بك، سأتابع معك بنفسي',
            ])->assertOk();

        // Customer messages using international digits -> still sees active pause
        $pausedRes = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'platform_message.received',
                'session_id' => 'platform',
                'from' => '963933123456',
                'text' => 'شكراً بانتظارك',
            ]);

        $pausedRes->assertOk()->assertJson(['human_takeover' => true]);
        $this->assertNull($pausedRes->json('auto_reply_text'));

        // Explicit wake command clears pause immediately
        $resumedRes = $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'platform_message.received',
                'session_id' => 'platform',
                'from' => '963933123456',
                'text' => '#تفعيل',
            ]);

        $resumedRes->assertOk();
        $this->assertNotEmpty($resumedRes->json('auto_reply_text'));
    }

    public function test_super_admin_status_and_resume_all_endpoints_expose_diagnostics_and_clear_pauses(): void
    {
        $superAdmin = User::factory()->create(['status' => UserStatus::Active]);
        $superAdmin->assignRole(UserRole::SuperAdmin->value);
        Sanctum::actingAs($superAdmin);

        // Pause a chat via webhook first
        $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'platform_message.sent_by_owner',
                'session_id' => 'platform',
                'to' => '963955112233',
                'text' => 'تواصل بشري',
            ])->assertOk();

        Http::fake([
            '*/api/session/platform/status' => Http::response([
                'success' => true,
                'status' => 'connected',
                'phone' => '963988776655',
                'connected_at' => now()->toIso8601String(),
                'telemetry' => [
                    'lastInboundAt' => now()->toIso8601String(),
                    'lastReplyAt' => now()->toIso8601String(),
                    'lastWebhookError' => null,
                    'lastWebhookStatus' => 200,
                ],
            ], 200),
        ]);

        $statusRes = $this->getJson('/api/super-admin/platform-whatsapp/status');
        $statusRes->assertOk()
            ->assertJsonPath('data.status', 'connected')
            ->assertJsonPath('data.gateway_reachable', true)
            ->assertJsonPath('data.diagnostics.paused_chats_count', 1);

        $resumeRes = $this->postJson('/api/super-admin/platform-whatsapp/resume-all');
        $resumeRes->assertOk()
            ->assertJsonPath('data.resumed_count', 1);

        $this->assertFalse(Cache::has('platform_wa_paused_963955112233'));
    }

    public function test_ai_consultant_retries_with_flash_lite_if_configured_model_returns_404(): void
    {
        config([
            'services.gemini.api_key' => 'test-api-key',
            'services.gemini.model' => 'gemini-1.5-flash',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-1.5-flash:generateContent*' => Http::response([
                'error' => ['code' => 404, 'message' => 'Model not found'],
            ], 404),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-flash-lite-latest:generateContent*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'أهلاً بك في منصة تدلّل السحابية! نساعدك على مضاعفة مبيعات مطعمك.'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = app(AiConsultantService::class);
        $result = $service->consult('مرحبا');

        $this->assertStringContainsString('منصة تدلّل السحابية', $result['reply']);
    }

    public function test_session_heartbeat_webhook_updates_sync_state_without_creating_lead(): void
    {
        $heartbeatAt = now()->toIso8601String();

        $this->withHeaders(['X-Gateway-Secret' => $this->secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'session.heartbeat',
                'session_id' => 'platform',
                'phone' => '963988776655',
                'heartbeat_at' => $heartbeatAt,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame($heartbeatAt, Setting::get('platform_whatsapp_last_sync_at'));
        $this->assertDatabaseCount('consultation_leads', 0);

        $diag = Cache::get('platform_wa_diagnostics');
        $this->assertSame($heartbeatAt, $diag['last_heartbeat_at'] ?? null);
    }

    public function test_super_admin_heartbeat_endpoint_and_artisan_command_dispatch_sync_heartbeat(): void
    {
        $superAdmin = User::factory()->create(['status' => UserStatus::Active]);
        $superAdmin->assignRole(UserRole::SuperAdmin->value);
        Sanctum::actingAs($superAdmin);

        Setting::set('platform_whatsapp_status', 'connected');
        Setting::set('platform_whatsapp_phone', '963988776655');

        $heartbeatAt = now()->toIso8601String();

        Http::fake([
            '*/api/session/platform/status' => Http::response([
                'success' => true,
                'status' => 'connected',
                'phone' => '963988776655',
                'connected_at' => $heartbeatAt,
            ], 200),
            '*/api/session/platform/heartbeat' => Http::response([
                'success' => true,
                'status' => 'connected',
                'phone' => '963988776655',
                'heartbeat_at' => $heartbeatAt,
                'sync_message_sent' => true,
            ], 200),
        ]);

        // Toggle auto heartbeat setting
        $this->postJson('/api/super-admin/platform-whatsapp/settings', [
            'heartbeat_enabled' => false,
        ])->assertOk()->assertJsonPath('data.heartbeat_enabled', false);

        $this->postJson('/api/super-admin/platform-whatsapp/settings', [
            'heartbeat_enabled' => true,
        ])->assertOk()->assertJsonPath('data.heartbeat_enabled', true);

        // Manual SuperAdmin heartbeat trigger
        $this->postJson('/api/super-admin/platform-whatsapp/heartbeat')
            ->assertOk()
            ->assertJsonPath('data.heartbeat_at', $heartbeatAt);

        // Scheduled Artisan command with --sync
        $this->artisan('tedallal:whatsapp-heartbeat', ['--sync' => true])
            ->assertExitCode(0);

        $this->assertSame($heartbeatAt, Setting::get('platform_whatsapp_last_sync_at'));
        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/session/platform/heartbeat'));
    }
}
