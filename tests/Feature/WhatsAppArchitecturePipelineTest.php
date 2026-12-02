<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\WhatsAppGatewayInterface;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\SendMarketingWhatsAppJob;
use App\Jobs\SendTransactionalWhatsAppJob;
use App\Mail\WhatsAppCircuitBreakerTripped;
use App\Models\Restaurant;
use App\Models\RestaurantCustomer;
use App\Models\User;
use App\Services\WhatsApp\Drivers\OfficialCloudApiDriver;
use App\Services\WhatsApp\Drivers\QrGatewayDriver;
use App\Services\WhatsApp\SpintaxParser;
use App\Services\WhatsApp\WhatsAppGovernanceService;
use App\Services\WhatsApp\WhatsAppManager;
use App\Services\WhatsAppGatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class WhatsAppArchitecturePipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_strategy_pattern_resolves_qr_and_per_tenant_cloud_api_drivers(): void
    {
        $this->assertInstanceOf(QrGatewayDriver::class, app(WhatsAppGatewayInterface::class));

        $qrTenant = Restaurant::factory()->create(['whatsapp_driver' => 'qr']);
        $cloudTenant = Restaurant::factory()->create([
            'whatsapp_driver' => 'cloud_api',
            'whatsapp_cloud_config' => [
                'phone_number_id' => '123456789012345',
                'access_token' => 'EAAG_SECRET_TOKEN',
            ],
        ]);

        $manager = app(WhatsAppManager::class);
        $this->assertInstanceOf(QrGatewayDriver::class, $manager->forRestaurant($qrTenant));
        $this->assertInstanceOf(OfficialCloudApiDriver::class, $manager->forRestaurant($cloudTenant));

        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.HBgLMDA=']],
            ], 200),
        ]);

        $cloudTenant->update(['whatsapp_status' => 'connected', 'whatsapp_connected_at' => now()]);
        $res = app(WhatsAppGatewayService::class)->sendMessage($cloudTenant, '0933112233', 'مرحباً من Cloud API');

        $this->assertTrue($res['success']);
        $this->assertSame('wamid.HBgLMDA=', $res['message_id']);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'graph.facebook.com/v21.0/123456789012345/messages'));
    }

    public function test_spintax_and_proportional_presence_simulation_work_accurately(): void
    {
        $outputs = [];
        for ($i = 0; $i < 15; $i++) {
            $outputs[] = SpintaxParser::parse('{مرحباً|أهلاً|حياكم الله} {{name}} في {تدلّل|مطعمنا}', ['name' => 'أحمد']);
        }

        foreach ($outputs as $text) {
            $this->assertStringContainsString('أحمد', $text);
            $this->assertStringNotContainsString('|', $text);
            $this->assertStringNotContainsString('{', $text);
        }
        $this->assertGreaterThan(1, count(array_unique($outputs)));

        $gateway = app(WhatsAppGatewayService::class);
        $this->assertSame(1200, $gateway->calculatePresenceDurationMs('مرحباً'));
        $this->assertSame(2250, $gateway->calculatePresenceDurationMs(str_repeat('أ', 50)));
        $this->assertSame(4000, $gateway->calculatePresenceDurationMs(str_repeat('أ', 200)));
    }

    public function test_jobs_isolate_tenants_split_queues_and_configure_rate_limiters(): void
    {
        Queue::fake();

        $restaurant = Restaurant::factory()->create([
            'whatsapp_status' => 'connected',
            'whatsapp_connected_at' => now()->subDays(3),
        ]);

        Http::fake([
            '*/api/session/*/check-number' => Http::response(['success' => true, 'exists' => true], 200),
        ]);

        $gateway = app(WhatsAppGatewayService::class);
        $gateway->dispatchTransactional($restaurant, '0933445566', 'تأكيد حجزك');
        $dispatched = $gateway->dispatchMarketing($restaurant, '0933445566', '{عرض خاص|هدية} لك');

        $this->assertTrue($dispatched);
        Queue::assertPushedOn('wa-transactional', SendTransactionalWhatsAppJob::class);
        Queue::assertPushedOn('wa-marketing', SendMarketingWhatsAppJob::class);

        $job = new SendTransactionalWhatsAppJob($restaurant->id, '963933445566', 'اختبار');
        $middleware = $job->middleware();
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertSame("wa_lock_{$restaurant->id}", $middleware[0]->key);
        $this->assertInstanceOf(RateLimited::class, $middleware[1]);

        $backoff = $job->backoff();
        $this->assertCount(3, $backoff);
        $this->assertGreaterThanOrEqual(15, $backoff[0]);
        $this->assertGreaterThanOrEqual(45, $backoff[1]);
        $this->assertGreaterThanOrEqual(120, $backoff[2]);

        $tenantLimiter = RateLimiter::limiter('whatsapp-tenant');
        $marketingLimiter = RateLimiter::limiter('whatsapp-marketing');
        $this->assertNotNull($tenantLimiter);
        $this->assertNotNull($marketingLimiter);
        $limit = $tenantLimiter($job);
        $this->assertSame(1, $limit->maxAttempts);
        $this->assertGreaterThanOrEqual(8, $limit->decaySeconds);
        $this->assertLessThanOrEqual(15, $limit->decaySeconds);
    }

    public function test_recipient_check_caches_invalid_numbers_before_queuing(): void
    {
        Queue::fake();

        $restaurant = Restaurant::factory()->create(['whatsapp_status' => 'connected']);
        $customer = RestaurantCustomer::create([
            'restaurant_id' => $restaurant->id,
            'name' => 'خالد العلي',
            'phone' => '0944556677',
            'visits_count' => 1,
        ]);

        Http::fake([
            '*/api/session/*/check-number' => Http::response(['success' => true, 'exists' => false], 200),
        ]);

        $queued = app(WhatsAppGatewayService::class)->dispatchMarketing($restaurant, '0944556677', 'عرض غير مسجل');
        $this->assertFalse($queued);
        Queue::assertNothingPushed();

        $customer->refresh();
        $this->assertFalse($customer->is_valid_whatsapp);
        $this->assertNotNull($customer->whatsapp_checked_at);

        // Subsequent checks must use DB/cache and never hit gateway check-number again
        $queuedAgain = app(WhatsAppGatewayService::class)->dispatchMarketing($restaurant, '0944556677', 'محاولة ثانية');
        $this->assertFalse($queuedAgain);
        Http::assertSentCount(1);
    }

    public function test_progressive_warmup_quotas_and_circuit_breaker_email_alert(): void
    {
        Mail::fake();

        $restaurant = Restaurant::factory()->create([
            'whatsapp_status' => 'connected',
            'whatsapp_connected_at' => now(),
        ]);

        $owner = User::factory()->create([
            'restaurant_id' => $restaurant->id,
            'email' => 'owner@tedallal-test.com',
            'status' => UserStatus::Active,
        ]);
        $owner->assignRole(UserRole::Admin->value);

        $governance = app(WhatsAppGovernanceService::class);
        $this->assertSame(1, $governance->getWarmupDay($restaurant));
        $this->assertSame(50, $governance->getDailyQuotaLimit($restaurant));

        $restaurant->update(['whatsapp_connected_at' => now()->subDays(2)]);
        $this->assertSame(3, $governance->getWarmupDay($restaurant));
        $this->assertSame(150, $governance->getDailyQuotaLimit($restaurant));

        Http::fake([
            '*/api/messages/send' => Http::response([
                'success' => false,
                'error_code' => 'send_failed',
                'message' => 'Socket timeout',
            ], 500),
        ]);

        $gateway = app(WhatsAppGatewayService::class);
        $gateway->sendMessage($restaurant, '0933112233', 'msg 1', false);
        $this->assertFalse($governance->isCircuitOpen($restaurant));

        $gateway->sendMessage($restaurant, '0933112233', 'msg 2', false);
        $this->assertFalse($governance->isCircuitOpen($restaurant));

        $gateway->sendMessage($restaurant, '0933112233', 'msg 3', false);
        $this->assertTrue($governance->isCircuitOpen($restaurant));

        Mail::assertSent(WhatsAppCircuitBreakerTripped::class, fn ($m) => $m->hasTo('owner@tedallal-test.com'));

        $blocked = $gateway->sendMessage($restaurant, '0933112233', 'msg 4', false);
        $this->assertFalse($blocked['success']);
        $this->assertSame('circuit_open', $blocked['error_code']);
    }

    public function test_webhook_synchronizes_qr_ready_session_state_for_platform_and_tenants(): void
    {
        $secret = (string) config('whatsapp.gateway_secret', 'tedallal_wa_dev_only_key');
        config(['whatsapp.gateway_secret' => $secret]);

        $restaurant = Restaurant::factory()->create(['whatsapp_status' => 'disconnected']);

        $this->withHeaders(['X-Gateway-Secret' => $secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'session.qr_ready',
                'session_id' => 'platform',
            ])->assertOk();

        $this->assertSame('scan_qr', \App\Models\Setting::get('platform_whatsapp_status'));

        $this->withHeaders(['X-Gateway-Secret' => $secret])
            ->postJson('/api/whatsapp/webhook', [
                'event' => 'session.qr_ready',
                'session_id' => (string) $restaurant->id,
                'restaurant_id' => $restaurant->id,
            ])->assertOk();

        $this->assertSame('scan_qr', $restaurant->fresh()->whatsapp_status);
    }
}
