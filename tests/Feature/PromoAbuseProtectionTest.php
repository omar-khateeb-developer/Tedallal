<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderWheelToken;
use App\Models\PromoCode;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\TableSessionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PromoAbuseProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_fixed_discount_enforces_safe_minimum_order_and_blocks_free_meal_exploit(): void
    {
        $admin = User::role(UserRole::Admin->value)->firstOrFail();
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);
        $features = $restaurant->features ?? [];
        $features['offers'] = true;
        $features['wheel_require_whatsapp'] = false;
        $features['wheel_activation_delay_hours'] = 0;
        $restaurant->update(['features' => $features]);

        // Reject unsafe min_order_value == discount_value (25 for 25 = free meal)
        $this->actingAs($admin)->postJson('/api/admin/promo-codes', [
            'discount_type' => 'fixed',
            'discount_value' => 25,
            'min_order_value' => 25,
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['min_order_value']);

        // Reject unsafe min_order_value < 2x (40 for 25)
        $this->actingAs($admin)->postJson('/api/admin/promo-codes', [
            'discount_type' => 'fixed',
            'discount_value' => 25,
            'min_order_value' => 40,
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['min_order_value']);

        // Valid creation auto-defaults to 3x (75) when omitted
        $this->actingAs($admin)->postJson('/api/admin/promo-codes', [
            'discount_type' => 'fixed',
            'discount_value' => 25,
        ])->assertCreated()
          ->assertJsonPath('data.min_order_value', '75.00');

        // Even if a fixed master offer exists with unsafe min_order_value=10 in DB, wheel spin lifts floor to 3x (75)
        PromoCode::where('restaurant_id', $restaurant->id)->update(['is_active' => false]);
        PromoCode::create([
            'restaurant_id' => $restaurant->id,
            'code' => 'UNSAFE-FIXED-25',
            'discount_type' => 'fixed',
            'discount_value' => 25,
            'min_order_value' => 10,
            'is_active' => true,
            'is_single_use' => false,
        ]);

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);
        $order = Order::create([
            'restaurant_id' => $restaurant->id,
            'table_id' => $table->id,
            'table_session_id' => $session->id,
            'order_number' => 'ORD-ABUSE-FIXED',
            'status' => OrderStatus::Served,
            'subtotal' => 100,
            'total' => 100,
        ]);

        $token = OrderWheelToken::create([
            'restaurant_id' => $restaurant->id,
            'order_id' => $order->id,
            'token' => 'abuse_fixed_wheel_token_01',
            'expires_at' => now()->addDays(14),
        ]);

        $spinRes = $this->postJson("/wheel/{$token->token}/spin")->assertOk();
        $this->assertEquals(75.0, (float) $spinRes->json('voucher.min_order_value'));
    }

    public function test_percentage_discount_inherits_and_enforces_max_discount_amount_cap_on_large_orders(): void
    {
        $admin = User::role(UserRole::Admin->value)->firstOrFail();
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);
        $features = $restaurant->features ?? [];
        $features['offers'] = true;
        $features['wheel_require_whatsapp'] = false;
        $features['wheel_activation_delay_hours'] = 0;
        $restaurant->update(['features' => $features]);

        PromoCode::where('restaurant_id', $restaurant->id)->update(['is_active' => false]);

        $this->actingAs($admin)->postJson('/api/admin/promo-codes', [
            'discount_type' => 'percentage',
            'discount_value' => 25,
            'max_discount_amount' => 50,
        ])->assertCreated()
          ->assertJsonPath('data.max_discount_amount', '50.00');

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);
        $order = Order::create([
            'restaurant_id' => $restaurant->id,
            'table_id' => $table->id,
            'table_session_id' => $session->id,
            'order_number' => 'ORD-ABUSE-CAP',
            'status' => OrderStatus::Served,
            'subtotal' => 100,
            'total' => 100,
        ]);

        $token = OrderWheelToken::create([
            'restaurant_id' => $restaurant->id,
            'order_id' => $order->id,
            'token' => 'abuse_cap_wheel_token_01',
            'expires_at' => now()->addDays(14),
        ]);

        $spin = $this->postJson("/wheel/{$token->token}/spin")->assertOk();
        $this->assertEquals(50.0, (float) $spin->json('voucher.max_discount_amount'));
        $voucherCode = $spin->json('voucher.code');

        // Build a large cart (subtotal >= 1000 so uncapped 25% >= 250) -> must cap at 50!
        $session->close();
        $whaleSession = app(TableSessionService::class)->resolveOrCreate($table);
        $item = MenuItem::where('restaurant_id', $restaurant->id)->where('is_available', true)->firstOrFail();
        $item->update(['price' => 1000]);

        $this->withHeader('X-Session-Token', $whaleSession->session_token)
            ->postJson('/api/public/cart/items', [
                'menu_item_id' => $item->id,
                'quantity' => 1,
            ])->assertSuccessful();

        $valRes = $this->withHeader('X-Session-Token', $whaleSession->session_token)
            ->postJson('/api/public/promo-codes/validate', ['code' => $voucherCode])
            ->assertOk();

        $this->assertEquals(50.0, (float) $valRes->json('data.discount_amount'));
        $this->assertTrue((bool) $valRes->json('data.is_capped'));

        $orderRes = $this->withHeader('X-Session-Token', $whaleSession->session_token)
            ->postJson('/api/public/orders', [
                'service_type' => 'dine_in',
                'promo_code' => $voucherCode,
            ])->assertCreated();

        $this->assertEquals(50.0, (float) $orderRes->json('data.discount_amount'));
        $this->assertEquals(950.0, (float) $orderRes->json('data.total'));
    }

    public function test_wheel_blocks_pending_orders_session_split_farming_wheel_loop_and_revokes_on_cancel(): void
    {
        $admin = User::role(UserRole::Admin->value)->firstOrFail();
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);
        $features = $restaurant->features ?? [];
        $features['offers'] = true;
        $features['wheel_require_whatsapp'] = false;
        $features['wheel_activation_delay_hours'] = 0;
        $restaurant->update(['features' => $features]);

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);

        // 1. Pending order in postpaid cannot spin wheel before acceptance
        $pendingOrder = Order::create([
            'restaurant_id' => $restaurant->id,
            'table_id' => $table->id,
            'table_session_id' => $session->id,
            'order_number' => 'ORD-PEND-WHEEL',
            'status' => OrderStatus::Pending,
            'subtotal' => 100,
            'total' => 100,
        ]);
        $pendingToken = OrderWheelToken::create([
            'restaurant_id' => $restaurant->id,
            'order_id' => $pendingOrder->id,
            'token' => 'pending_blocked_token_01',
            'expires_at' => now()->addDays(14),
        ]);
        $this->postJson("/wheel/{$pendingToken->token}/spin")->assertStatus(422);

        // 2. Accept/prepare order -> now spin succeeds, then split order in SAME session is blocked
        $pendingOrder->update(['status' => OrderStatus::Preparing]);
        $firstSpin = $this->postJson("/wheel/{$pendingToken->token}/spin")->assertOk();
        $spawnedCode = $firstSpin->json('voucher.code');

        $splitOrderSameSession = Order::create([
            'restaurant_id' => $restaurant->id,
            'table_id' => $table->id,
            'table_session_id' => $session->id,
            'order_number' => 'ORD-SPLIT-SAME-SESSION',
            'status' => OrderStatus::Served,
            'subtotal' => 200,
            'total' => 200,
        ]);
        $splitToken = OrderWheelToken::create([
            'restaurant_id' => $restaurant->id,
            'order_id' => $splitOrderSameSession->id,
            'token' => 'split_same_session_token_02',
            'expires_at' => now()->addDays(14),
        ]);
        $this->postJson("/wheel/{$splitToken->token}/spin")->assertStatus(422);

        // 3. Cancelling original order automatically revokes the unused spawned wheel voucher
        $this->actingAs($admin)->patchJson("/api/admin/orders/{$pendingOrder->id}/status", [
            'status' => 'cancelled',
        ])->assertOk();

        $revokedPromo = PromoCode::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->where('code', $spawnedCode)
            ->firstOrFail();
        $this->assertFalse((bool) $revokedPromo->is_active);

        // 4. An order that used a wheel voucher cannot spin a new wheel (no infinite wheel loop)
        $wheelUsedPromo = PromoCode::create([
            'restaurant_id' => $restaurant->id,
            'code' => 'LUCK-USED-ON-ORDER',
            'source' => 'wheel',
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'min_order_value' => 0,
            'is_active' => false,
            'is_single_use' => true,
            'times_used' => 1,
        ]);
        $session->close();
        $newSession = app(TableSessionService::class)->resolveOrCreate($table);
        $loopOrder = Order::create([
            'restaurant_id' => $restaurant->id,
            'table_id' => $table->id,
            'table_session_id' => $newSession->id,
            'order_number' => 'ORD-LOOP-BLOCK',
            'status' => OrderStatus::Served,
            'subtotal' => 100,
            'promo_code_id' => $wheelUsedPromo->id,
            'discount_amount' => 15,
            'total' => 85,
        ]);
        $loopToken = OrderWheelToken::create([
            'restaurant_id' => $restaurant->id,
            'order_id' => $loopOrder->id,
            'token' => 'wheel_loop_blocked_token_03',
            'expires_at' => now()->addDays(14),
        ]);
        $this->postJson("/wheel/{$loopToken->token}/spin")->assertStatus(422);
    }
}
