<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RestaurantSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_admin_can_update_restaurant_settings(): void
    {
        $admin = User::role(UserRole::Admin->value)->first();

        $response = $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'name' => 'مطعم محدّث',
            'phone' => '+963511111111',
            'address' => 'عنوان المطعم الجديد',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'مطعم محدّث')
            ->assertJsonPath('data.phone', '+963511111111')
            ->assertJsonPath('data.address', 'عنوان المطعم الجديد');
    }

    public function test_staff_cannot_update_restaurant_settings(): void
    {
        $staff = User::role(UserRole::Staff->value)->first();

        $response = $this->actingAs($staff)->patchJson('/api/admin/restaurant', [
            'name' => 'محاولة تغيير',
        ]);

        $response->assertForbidden();
    }

    public function test_admin_can_configure_auto_print_trigger_modes(): void
    {
        $admin = User::role(UserRole::Admin->value)->first();

        // Default is off
        $this->actingAs($admin)->getJson('/api/admin/restaurant')
            ->assertOk()
            ->assertJsonPath('data.auto_print_trigger', 'off')
            ->assertJsonPath('data.auto_print_on_ready', false);

        // Set to on_served (auto-print on kitchen/order delivery)
        $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'auto_print_trigger' => 'on_served',
        ])->assertOk()
          ->assertJsonPath('data.auto_print_trigger', 'on_served')
          ->assertJsonPath('data.auto_print_on_ready', false);

        // Set to on_ready (auto-print when ready)
        $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'auto_print_trigger' => 'on_ready',
        ])->assertOk()
          ->assertJsonPath('data.auto_print_trigger', 'on_ready')
          ->assertJsonPath('data.auto_print_on_ready', true);

        // Disable via off
        $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'auto_print_trigger' => 'off',
        ])->assertOk()
          ->assertJsonPath('data.auto_print_trigger', 'off')
          ->assertJsonPath('data.auto_print_on_ready', false);

        // Invalid value is rejected
        $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'auto_print_trigger' => 'invalid_mode',
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['auto_print_trigger']);
    }

    public function test_mini_coffee_admin_can_select_the_lucky_wheel_access_method(): void
    {
        $admin = User::where('email', 'admin@bait-alsham.test')->firstOrFail();
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);

        $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'mini_coffee_wheel_access' => 'customer_page',
        ])->assertStatus(422);

        $restaurant->update([
            'type' => 'mini_coffee',
            'plan' => 'pro',
            'subscription_expires_at' => null,
            'features' => array_merge($restaurant->features ?? [], ['offers' => true]),
        ]);
        $admin->unsetRelation('restaurant');

        $this->actingAs($admin)->getJson('/api/admin/restaurant')
            ->assertOk()
            ->assertJsonPath('data.mini_coffee_wheel_access', 'customer_page')
            ->assertJsonPath('data.has_offers_feature', true);

        $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'mini_coffee_wheel_access' => 'invoice_qr',
        ])->assertOk()
            ->assertJsonPath('data.mini_coffee_wheel_access', 'invoice_qr');

        $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'mini_coffee_wheel_access' => 'invalid',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['mini_coffee_wheel_access']);
    }

    public function test_staff_cannot_update_auto_print_trigger(): void
    {
        $staff = User::role(UserRole::Staff->value)->first();

        $this->actingAs($staff)->patchJson('/api/admin/restaurant', [
            'auto_print_trigger' => 'on_served',
        ])->assertForbidden();
    }

    public function test_admin_can_toggle_hide_item_prices_and_customer_menu_receives_flag(): void
    {
        $admin = User::where('email', 'admin@bait-alsham.test')->firstOrFail();
        $table = RestaurantTable::where('restaurant_id', $admin->restaurant_id)->firstOrFail();

        $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'hide_item_prices' => true,
        ])->assertOk()
            ->assertJsonPath('data.hide_item_prices', true);

        $this->get("/t/{$table->public_token}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Menu')
                ->where('restaurant.hide_item_prices', true)
            );

        $this->actingAs($admin)->patchJson('/api/admin/restaurant', [
            'hide_item_prices' => false,
        ])->assertOk()
            ->assertJsonPath('data.hide_item_prices', false);
    }
}
