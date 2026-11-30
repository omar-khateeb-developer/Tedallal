<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\RestaurantPlan;
use App\Enums\RestaurantStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\PlatformNotificationLog;
use App\Models\Restaurant;
use App\Models\RestaurantCustomer;
use App\Models\RestaurantTable;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\TableSessionService;
use App\Services\WhatsAppGatewayService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class SubscriptionManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_grace_period_keeps_service_running_for_72h_then_suspends_cleanly(): void
    {
        $graceRestaurant = Restaurant::factory()->create([
            'status' => RestaurantStatus::Active,
            'plan' => RestaurantPlan::Pro,
            'grace_hours' => 72,
            'subscription_expires_at' => now()->subHours(10),
        ]);

        $this->assertTrue($graceRestaurant->isExpired());
        $this->assertTrue($graceRestaurant->isInGracePeriod());
        $this->assertFalse($graceRestaurant->isHardExpired());
        $this->assertTrue($graceRestaurant->isActive());
        $this->assertSame('grace_period', $graceRestaurant->subscriptionStatus());
        $this->assertTrue($graceRestaurant->hasOffersFeature());

        $admin = User::factory()->create([
            'restaurant_id' => $graceRestaurant->id,
            'status' => UserStatus::Active,
        ]);
        $admin->assignRole(UserRole::Admin->value);

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/orders')->assertOk();

        // After 72 hours pass -> hard expired and blocked
        $graceRestaurant->update(['subscription_expires_at' => now()->subHours(75)]);
        $graceRestaurant->refresh();
        $admin->unsetRelation('restaurant');
        Sanctum::actingAs($admin->fresh());

        $this->assertTrue($graceRestaurant->isHardExpired());
        $this->assertFalse($graceRestaurant->isActive());
        $this->assertSame('suspended', $graceRestaurant->subscriptionStatus());
        $this->assertFalse($graceRestaurant->hasOffersFeature());

        $this->getJson('/api/admin/orders')
            ->assertStatus(403)
            ->assertJsonFragment(['message' => 'عذراً، انتهت صلاحية اشتراك هذا المطعم وفترة السماح (72 ساعة). يرجى التواصل مع إدارة تدلّل عبر واتساب للتجديد الفوري واستعادة التشغيل.']);
    }

    public function test_super_admin_can_renew_subscription_record_payment_and_send_whatsapp_receipt(): void
    {
        $superAdmin = User::factory()->create(['status' => UserStatus::Active]);
        $superAdmin->assignRole(UserRole::SuperAdmin->value);

        $restaurant = Restaurant::factory()->create([
            'name' => 'مطعم الشام الذهبي',
            'status' => RestaurantStatus::Active,
            'plan' => RestaurantPlan::Basic,
            'is_trial' => true,
            'phone' => '0944112233',
            'currency' => 'USD',
            'subscription_expires_at' => now()->subHours(5),
        ]);

        $gateway = Mockery::mock(WhatsAppGatewayService::class);
        $gateway->shouldReceive('sendPlatformMessage')
            ->once()
            ->withArgs(function (string $phone, string $message) {
                return $phone === '0944112233'
                    && str_contains($message, 'تم تجديد اشتراككم بنجاح')
                    && str_contains($message, 'مطعم الشام الذهبي')
                    && str_contains($message, '120 USD')
                    && str_contains($message, 'شام كاش');
            })
            ->andReturn(['success' => true, 'message_id' => 'wa-renew-1']);
        $this->app->instance(WhatsAppGatewayService::class, $gateway);

        Sanctum::actingAs($superAdmin);

        $res = $this->postJson("/api/super-admin/restaurants/{$restaurant->id}/subscription/renew", [
            'plan' => 'pro',
            'billing_cycle' => 'quarterly',
            'days_added' => 90,
            'amount' => 120,
            'currency' => 'USD',
            'payment_method' => 'sham_cash',
            'reference_note' => 'إيصال #908',
            'agreed_price' => 45,
            'billing_currency' => 'USD',
            'grace_hours' => 72,
            'send_whatsapp' => true,
        ]);

        $res->assertOk()
            ->assertJsonPath('data.restaurant.plan', 'pro')
            ->assertJsonPath('data.restaurant.is_trial', false)
            ->assertJsonPath('data.payment.billing_cycle', 'quarterly')
            ->assertJsonPath('data.payment.amount', '120.00');

        $restaurant->refresh();
        $this->assertFalse($restaurant->isExpired());
        $this->assertFalse($restaurant->is_trial);
        $this->assertSame('active', $restaurant->subscriptionStatus());
        $this->assertSame(1, SubscriptionPayment::where('restaurant_id', $restaurant->id)->count());
        $this->assertDatabaseHas('platform_notification_logs', [
            'restaurant_id' => $restaurant->id,
            'stage' => 'renewal_receipt',
            'status' => 'sent',
        ]);

        $this->getJson('/api/super-admin/subscriptions/overview')
            ->assertOk()
            ->assertJsonPath('data.total_payments_this_month', 1);
    }

    public function test_lifecycle_command_sends_value_driven_reminders_once_per_cycle(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(11));

        $restaurant = Restaurant::factory()->create([
            'name' => 'مطعم الياسمين',
            'status' => RestaurantStatus::Active,
            'plan' => RestaurantPlan::Pro,
            'phone' => '0955112233',
            'currency' => 'SYP',
            'subscription_expires_at' => now()->addDays(6)->startOfHour(),
        ]);

        $table = RestaurantTable::factory()->create(['restaurant_id' => $restaurant->id]);
        $session = app(TableSessionService::class)->resolveOrCreate($table);
        $cat = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        MenuItem::factory()->create(['restaurant_id' => $restaurant->id, 'category_id' => $cat->id]);

        Order::create([
            'restaurant_id' => $restaurant->id,
            'table_id' => $table->id,
            'table_session_id' => $session->id,
            'order_number' => 'SUB-1',
            'status' => OrderStatus::Served,
            'subtotal' => '500.00',
            'discount_amount' => '0.00',
            'total' => '500.00',
        ]);

        RestaurantCustomer::create([
            'restaurant_id' => $restaurant->id,
            'name' => 'عميل دائم',
            'phone' => '0933001122',
            'visits_count' => 3,
        ]);

        $gateway = Mockery::mock(WhatsAppGatewayService::class);
        $gateway->shouldReceive('sendPlatformMessage')
            ->once()
            ->withArgs(function (string $phone, string $message) {
                return $phone === '0955112233'
                    && str_contains($message, '1 طلباً')
                    && str_contains($message, '500 ل.س')
                    && str_contains($message, '1 عميل');
            })
            ->andReturn(['success' => true]);
        $this->app->instance(WhatsAppGatewayService::class, $gateway);

        $this->artisan('tedallal:process-subscriptions', ['--no-delay' => true])
            ->assertExitCode(0);

        $this->assertSame(1, PlatformNotificationLog::where('restaurant_id', $restaurant->id)->where('stage', 'expiry_7d')->count());

        // Second run on same cycle must NOT resend expiry_7d
        $this->artisan('tedallal:process-subscriptions', ['--no-delay' => true])
            ->assertExitCode(0);

        $this->assertSame(1, PlatformNotificationLog::where('restaurant_id', $restaurant->id)->where('stage', 'expiry_7d')->count());
    }

    public function test_non_super_admin_cannot_access_subscription_management_endpoints(): void
    {
        $restaurant = Restaurant::factory()->create(['status' => RestaurantStatus::Active]);
        $admin = User::factory()->create([
            'restaurant_id' => $restaurant->id,
            'status' => UserStatus::Active,
        ]);
        $admin->assignRole(UserRole::Admin->value);

        Sanctum::actingAs($admin);

        $this->getJson('/api/super-admin/subscriptions/overview')->assertStatus(403);
        $this->postJson("/api/super-admin/restaurants/{$restaurant->id}/subscription/renew", [])->assertStatus(403);
        $this->postJson('/api/super-admin/subscriptions/run-lifecycle')->assertStatus(403);
    }
}
