<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\SessionStatus;
use App\Models\CartItem;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\OrderCreationService;
use App\Services\OrderStatusTransitionService;
use App\Services\TableSessionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MiniCoffeeSessionFeesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_mini_coffee_settings_and_payment_mode_are_saved_and_restricted_to_mini_coffee(): void
    {
        $admin = User::where('email', 'admin@bait-alsham.test')->firstOrFail();
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);

        $this->actingAs($admin)
            ->patchJson('/api/admin/restaurant', [
                'mini_coffee_payment_mode' => 'prepaid',
            ])
            ->assertStatus(422);

        $restaurant->update(['type' => 'mini_coffee']);
        $admin->unsetRelation('restaurant');

        $this->actingAs($admin)
            ->patchJson('/api/admin/restaurant', [
                'mini_coffee_payment_mode' => 'prepaid',
                'mini_coffee_seat_fee' => '1000',
                'mini_coffee_hourly_fee' => '3000',
                'mini_coffee_session_end_method' => 'final_payment',
            ])
            ->assertOk()
            ->assertJsonPath('data.payment_mode', 'prepaid')
            ->assertJsonPath('data.mini_coffee_seat_fee', '1000.00')
            ->assertJsonPath('data.mini_coffee_hourly_fee', '3000.00')
            ->assertJsonPath('data.mini_coffee_session_end_method', 'final_payment');

        $this->assertTrue($restaurant->fresh()->isPrepaid());
    }

    public function test_mini_coffee_session_billing_occupancy_close_and_invoice_tenant_isolation(): void
    {
        $admin = User::where('email', 'admin@bait-alsham.test')->firstOrFail();
        $otherAdmin = User::where('email', 'admin@al-diwan.test')->firstOrFail();
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);

        $restaurant->update([
            'type' => 'mini_coffee',
            'features' => array_merge($restaurant->features ?? [], [
                'mini_coffee_payment_mode' => 'postpaid',
                'mini_coffee_seat_fee' => '500',
                'mini_coffee_hourly_fee' => '600',
                'mini_coffee_session_end_method' => 'final_payment',
            ]),
        ]);
        $admin->unsetRelation('restaurant');

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $table->update(['capacity' => 4]);

        $session = app(TableSessionService::class)->resolveOrCreate($table);
        $menuItem = MenuItem::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->where('is_available', true)
            ->firstOrFail();
        CartItem::create([
            'table_session_id' => $session->id,
            'menu_item_id' => $menuItem->id,
            'quantity' => 1,
        ]);

        $order = app(OrderCreationService::class)->createFromCart($session);
        $session->refresh();
        $this->assertNotNull($session->billing_started_at);
        $this->assertSame('500.00', (string) $session->seat_fee_rate);

        // Over-capacity occupancy fails; valid occupancy updates cleanly
        $this->actingAs($admin)
            ->patchJson("/api/admin/tables/{$table->id}/mini-coffee/session-occupancy", ['occupied_seats' => 5])
            ->assertStatus(422);

        $this->actingAs($admin)
            ->patchJson("/api/admin/tables/{$table->id}/mini-coffee/session-occupancy", ['occupied_seats' => 3])
            ->assertOk()
            ->assertJsonPath('data.occupied_seats', 3);

        // Cannot close while order is still pending
        $this->actingAs($admin)
            ->postJson("/api/admin/tables/{$table->id}/mini-coffee/close-session", ['payment_confirmed' => true])
            ->assertStatus(422);

        $order->update(['status' => OrderStatus::Served]);

        // Requires payment confirmation when session_end_method is final_payment
        $this->actingAs($admin)
            ->postJson("/api/admin/tables/{$table->id}/mini-coffee/close-session", ['payment_confirmed' => false])
            ->assertStatus(422);

        // Set billing_started_at 30 minutes ago -> hourly fee = 600 * 30/60 = 300.00; seat fee = 500 * 3 = 1500.00
        $session->forceFill(['billing_started_at' => now()->subMinutes(30)])->save();

        $closeRes = $this->actingAs($admin)
            ->postJson("/api/admin/tables/{$table->id}/mini-coffee/close-session", ['payment_confirmed' => true])
            ->assertOk();

        $this->assertSame('1800.00', $closeRes->json('data.session_fee_total'));
        $this->assertNotNull($order->fresh()->paid_at);

        // Invoice print works for owning restaurant and returns 404 for another tenant
        $this->actingAs($admin)
            ->get("/admin/table-sessions/{$session->id}/print")
            ->assertOk()
            ->assertSee('فاتورة الجلسة النهائية');

        $this->actingAs($otherAdmin)
            ->get("/admin/table-sessions/{$session->id}/print")
            ->assertNotFound();
    }

    public function test_cashier_can_list_active_sessions_and_close_heating_session_after_served_prepaid_order(): void
    {
        $admin = User::where('email', 'admin@bait-alsham.test')->firstOrFail();
        $cashier = User::where('email', 'cashier@bait-alsham.test')->firstOrFail();
        $cashier->givePermissionTo('manage_orders');
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);

        $restaurant->update([
            'type' => 'mini_coffee',
            'features' => array_merge($restaurant->features ?? [], [
                'mini_coffee_payment_mode' => 'prepaid',
                'mini_coffee_seat_fee' => '0',
                'mini_coffee_hourly_fee' => '120',
                'mini_coffee_session_end_method' => 'cashier_close',
            ]),
        ]);

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);
        $menuItem = MenuItem::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->where('is_available', true)
            ->firstOrFail();

        CartItem::create([
            'table_session_id' => $session->id,
            'menu_item_id' => $menuItem->id,
            'quantity' => 1,
        ]);

        $order = app(OrderCreationService::class)->createFromCart($session);
        $session->refresh();
        $this->assertNotNull($session->billing_started_at);

        // Progress order through prepaid flow to Served
        $transitionService = app(OrderStatusTransitionService::class);
        $transitionService->transition($order, OrderStatus::Accepted, $cashier);
        $transitionService->transition($order->fresh(), OrderStatus::Preparing, $admin);
        $transitionService->transition($order->fresh(), OrderStatus::Ready, $admin);
        $transitionService->transition($order->fresh(), OrderStatus::Served, $cashier);

        // Session MUST stay active in mini_coffee so heating duration continues until cashier closes session
        $session->refresh();
        $this->assertSame(SessionStatus::Active, $session->status);

        // Simulate 45 minutes elapsed -> heating fee = 120 * 45/60 = 90.00
        $session->forceFill(['billing_started_at' => now()->subMinutes(45)])->save();

        $activeRes = $this->actingAs($cashier)
            ->getJson('/api/admin/orders/active-sessions')
            ->assertOk();

        $row = collect($activeRes->json('data'))->firstWhere('id', $session->id);
        $this->assertNotNull($row);
        $this->assertTrue($row['can_close']);
        $this->assertGreaterThanOrEqual(45, $row['elapsed_minutes']);
        $this->assertSame('90.00', $row['estimated_hourly_fee']);

        $closeRes = $this->actingAs($cashier)
            ->postJson("/api/admin/orders/tables/{$table->id}/close-session", [
                'occupied_seats' => 1,
                'payment_confirmed' => true,
            ])
            ->assertOk();

        $this->assertSame('90.00', $closeRes->json('data.session_fee_total'));
        $this->assertSame(SessionStatus::Closed, $session->fresh()->status);

        $this->actingAs($cashier)
            ->get("/admin/table-sessions/{$session->id}/print")
            ->assertOk()
            ->assertSee('تدفئة ومدة الجلوس');
    }

    public function test_takeaway_order_in_mini_coffee_does_not_start_heating_fee(): void
    {
        $admin = User::where('email', 'admin@bait-alsham.test')->firstOrFail();
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);
        $restaurant->update([
            'type' => 'mini_coffee',
            'features' => array_merge($restaurant->features ?? [], [
                'mini_coffee_seat_fee' => '100',
                'mini_coffee_hourly_fee' => '200',
            ]),
        ]);

        $takeawayTable = RestaurantTable::create([
            'restaurant_id' => $restaurant->id,
            'name' => 'نقطة سفري',
            'public_token' => 'takeaway-mini-test-token',
            'status' => 'active',
            'table_type' => RestaurantTable::TYPE_TAKEAWAY,
        ]);

        $session = app(TableSessionService::class)->resolveOrCreate($takeawayTable);
        $menuItem = MenuItem::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->where('is_available', true)
            ->firstOrFail();

        CartItem::create([
            'table_session_id' => $session->id,
            'menu_item_id' => $menuItem->id,
            'quantity' => 1,
        ]);

        app(OrderCreationService::class)->createFromCart($session, null, null, 'takeaway');
        $this->assertNull($session->fresh()->billing_started_at);
    }
}
