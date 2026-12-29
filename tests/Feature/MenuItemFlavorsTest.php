<?php

namespace Tests\Feature;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\TableSessionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuItemFlavorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_admin_can_manage_item_flavors_and_sanitize_duplicates(): void
    {
        $admin = User::where('email', 'admin@bait-alsham.test')->firstOrFail();
        $category = MenuCategory::where('restaurant_id', $admin->restaurant_id)->firstOrFail();

        $createRes = $this->actingAs($admin)
            ->postJson('/api/admin/menu/items', [
                'category_id' => $category->id,
                'name' => 'عصير سلس',
                'price' => 25,
                'flavors' => 'جزر وبرتقال، برتقال، أناناس، مانجو، برتقال',
            ])
            ->assertCreated();

        $itemId = $createRes->json('data.id');
        $this->assertSame(['جزر وبرتقال', 'برتقال', 'أناناس', 'مانجو'], $createRes->json('data.flavors'));

        $this->actingAs($admin)
            ->patchJson("/api/admin/menu/items/{$itemId}", [
                'flavors' => ['فراولة', 'ليمون بالنعناع'],
            ])
            ->assertOk()
            ->assertJsonPath('data.flavors', ['فراولة', 'ليمون بالنعناع']);

        $this->actingAs($admin)
            ->patchJson("/api/admin/menu/items/{$itemId}", [
                'flavors' => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.flavors', []);
    }

    public function test_customer_can_order_distinct_flavors_of_same_item_and_print_on_invoice(): void
    {
        $admin = User::where('email', 'admin@bait-alsham.test')->firstOrFail();
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);
        $category = MenuCategory::where('restaurant_id', $restaurant->id)->firstOrFail();
        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();

        $juice = MenuItem::create([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => 'عصير سلس',
            'price' => 20.00,
            'flavors' => ['جزر وبرتقال', 'برتقال', 'أناناس', 'مانجو'],
            'is_available' => true,
            'is_active' => true,
        ]);

        $session = app(TableSessionService::class)->resolveOrCreate($table);
        $headers = ['X-Session-Token' => $session->session_token];

        // Missing or invalid flavor is rejected
        $this->withHeaders($headers)->postJson('/api/public/cart/items', [
            'menu_item_id' => $juice->id,
            'quantity' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors(['selected_flavor']);

        $this->withHeaders($headers)->postJson('/api/public/cart/items', [
            'menu_item_id' => $juice->id,
            'quantity' => 1,
            'selected_flavor' => 'نكهة غير موجودة',
        ])->assertStatus(422)->assertJsonValidationErrors(['selected_flavor']);

        // Two different flavors create two distinct cart lines
        $this->withHeaders($headers)->postJson('/api/public/cart/items', [
            'menu_item_id' => $juice->id,
            'quantity' => 1,
            'selected_flavor' => 'برتقال',
        ])->assertCreated()->assertJsonPath('data.selected_flavor', 'برتقال');

        $this->withHeaders($headers)->postJson('/api/public/cart/items', [
            'menu_item_id' => $juice->id,
            'quantity' => 2,
            'selected_flavor' => 'مانجو',
        ])->assertCreated()->assertJsonPath('data.selected_flavor', 'مانجو');

        // Re-adding existing flavor increments its own line without merging the other flavor
        $this->withHeaders($headers)->postJson('/api/public/cart/items', [
            'menu_item_id' => $juice->id,
            'quantity' => 1,
            'selected_flavor' => 'برتقال',
        ])->assertCreated()->assertJsonPath('data.quantity', 2);

        $cartRes = $this->withHeaders($headers)->getJson('/api/public/cart')->assertOk();
        $this->assertCount(2, $cartRes->json('data.items'));
        $this->assertSame(4, $cartRes->json('data.count'));
        $this->assertSame('80.00', $cartRes->json('data.subtotal'));

        // Submitting order preserves selected_flavor on order_items and invoice
        $orderRes = $this->withHeaders($headers)->postJson('/api/public/orders', [
            'service_type' => 'dine_in',
        ])->assertCreated();

        $orderId = $orderRes->json('data.id');
        $order = Order::with('items')->findOrFail($orderId);
        $this->assertCount(2, $order->items);
        $this->assertSame(['برتقال', 'مانجو'], $order->items->pluck('selected_flavor')->all());

        $this->actingAs($admin)
            ->get("/admin/orders/{$order->id}/print")
            ->assertOk()
            ->assertSee('النكهة: برتقال')
            ->assertSee('النكهة: مانجو');
    }

    public function test_customer_can_batch_add_multiple_flavors_in_one_request(): void
    {
        $admin = User::where('email', 'admin@bait-alsham.test')->firstOrFail();
        $restaurant = Restaurant::findOrFail($admin->restaurant_id);
        $category = MenuCategory::where('restaurant_id', $restaurant->id)->firstOrFail();
        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();

        $barbican = MenuItem::create([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => 'باربيكا',
            'price' => 150.00,
            'flavors' => ['رمان', 'توت', 'أناناس', 'فريز', 'ليمون'],
            'is_available' => true,
            'is_active' => true,
        ]);

        $session = app(TableSessionService::class)->resolveOrCreate($table);
        $headers = ['X-Session-Token' => $session->session_token];

        // Reject if any flavor in batch is invalid
        $this->withHeaders($headers)->postJson('/api/public/cart/items', [
            'menu_item_id' => $barbican->id,
            'selections' => [
                ['selected_flavor' => 'رمان', 'quantity' => 2],
                ['selected_flavor' => 'نكهة وهمية', 'quantity' => 1],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['selections']);

        // Add 2 رمان + 1 توت + 1 ليمون atomically
        $batchRes = $this->withHeaders($headers)->postJson('/api/public/cart/items', [
            'menu_item_id' => $barbican->id,
            'note' => 'بدون ثلج',
            'selections' => [
                ['selected_flavor' => 'رمان', 'quantity' => 2],
                ['selected_flavor' => 'توت', 'quantity' => 1],
                ['selected_flavor' => 'ليمون', 'quantity' => 1],
            ],
        ])->assertCreated();

        $this->assertCount(3, $batchRes->json('data'));

        $cartRes = $this->withHeaders($headers)->getJson('/api/public/cart')->assertOk();
        $this->assertSame(4, $cartRes->json('data.count'));
        $this->assertSame('600.00', $cartRes->json('data.subtotal'));
    }
}
