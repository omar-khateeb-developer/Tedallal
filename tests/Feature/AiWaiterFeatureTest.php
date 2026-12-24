<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\TableSessionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AiWaiterFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_super_admin_can_toggle_ai_waiter_feature_for_restaurant(): void
    {
        $superAdmin = User::where('email', 'super@tedallal.test')->firstOrFail();
        $restaurant = Restaurant::firstOrFail();
        $restaurant->update(['subscription_expires_at' => now()->addMonth(), 'status' => 'active']);

        // Initially disable
        $restaurant->features = ['ai_waiter' => false];
        $restaurant->save();

        $this->assertFalse($restaurant->fresh()->hasAiWaiterFeature());

        // Toggle on via SuperAdmin API
        $response = $this->actingAs($superAdmin)
            ->patchJson("/api/super-admin/restaurants/{$restaurant->id}", [
                'features' => ['ai_waiter' => true],
            ]);

        $response->assertOk();
        $this->assertTrue((bool) $restaurant->fresh()->features['ai_waiter']);

        // Toggle off via SuperAdmin API
        $response = $this->actingAs($superAdmin)
            ->patchJson("/api/super-admin/restaurants/{$restaurant->id}", [
                'features' => ['ai_waiter' => false],
            ]);

        $response->assertOk();
        $this->assertFalse((bool) $restaurant->fresh()->features['ai_waiter']);
    }

    public function test_super_admin_can_update_restaurant_operating_settings_and_behavior(): void
    {
        $superAdmin = User::where('email', 'super@tedallal.test')->firstOrFail();
        $restaurant = Restaurant::firstOrFail();
        $restaurant->update(['subscription_expires_at' => now()->addMonth(), 'status' => 'active']);

        $this->actingAs($superAdmin)
            ->patchJson("/api/super-admin/restaurants/{$restaurant->id}", [
                'name' => 'مقهى تجريبي',
                'type' => 'prepaid',
                'windows_count' => 2,
                'phone' => '+963900000000',
                'features' => [
                    'offers' => true,
                    'whatsapp_reminders' => true,
                    'auto_print_trigger' => 'on_served',
                    'wheel_require_whatsapp' => false,
                    'wheel_activation_delay_hours' => 12,
                    'loyalty_enabled' => true,
                    'loyalty_target_visits' => 8,
                ],
            ])
            ->assertOk();

        $updated = $restaurant->fresh();
        $this->assertSame('مقهى تجريبي', $updated->name);
        $this->assertSame('prepaid', $updated->type);
        $this->assertSame(2, $updated->windows_count);
        $this->assertTrue((bool) $updated->features['offers']);
        $this->assertSame('on_served', $updated->autoPrintTrigger());
        $this->assertFalse($updated->shouldRequireWheelWhatsapp());
        $this->assertSame(12, $updated->wheelActivationDelayHours());
        $this->assertTrue((bool) $updated->features['loyalty_enabled']);
        $this->assertSame(8, (int) $updated->features['loyalty_target_visits']);
    }

    public function test_ai_waiter_chat_returns_403_when_feature_is_disabled(): void
    {
        $restaurant = Restaurant::firstOrFail();
        $features = $restaurant->features ?? [];
        $features['ai_waiter'] = false;
        $restaurant->features = $features;
        $restaurant->save();

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);

        $response = $this->withHeaders(['X-Session-Token' => $session->session_token])
            ->postJson('/api/public/ai-waiter/chat', [
                'message' => 'اقترح لي وجبة خفيفة',
            ]);

        $response->assertStatus(403);
        $response->assertJsonFragment([
            'success' => false,
        ]);
    }

    public function test_ai_waiter_status_endpoint_returns_correct_flag(): void
    {
        $restaurant = Restaurant::firstOrFail();
        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);

        // Disabled state
        $restaurant->features = ['ai_waiter' => false];
        $restaurant->save();

        $response = $this->withHeaders(['X-Session-Token' => $session->session_token])
            ->getJson('/api/public/ai-waiter/status');

        $response->assertOk();
        $response->assertJsonPath('data.enabled', false);

        // Enabled state
        $restaurant->features = ['ai_waiter' => true];
        $restaurant->save();

        $response = $this->withHeaders(['X-Session-Token' => $session->session_token])
            ->getJson('/api/public/ai-waiter/status');

        $response->assertOk();
        $response->assertJsonPath('data.enabled', true);
    }

    public function test_ai_waiter_chat_works_with_smart_fallback_when_enabled(): void
    {
        $restaurant = Restaurant::firstOrFail();
        $restaurant->features = ['ai_waiter' => true];
        $restaurant->save();

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);

        $response = $this->withHeaders(['X-Session-Token' => $session->session_token])
            ->postJson('/api/public/ai-waiter/chat', [
                'message' => 'أريد وجبة عائلية غنية أو مشاوي مشكلة',
            ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $this->assertNotEmpty($response->json('data.reply'));
        $this->assertIsArray($response->json('data.recommended_items'));
    }

    public function test_ai_waiter_chat_rate_limits_after_exceeding_session_quota(): void
    {
        $restaurant = Restaurant::firstOrFail();
        $restaurant->features = ['ai_waiter' => true];
        $restaurant->save();

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);

        // Simulate 20 usage counts already reached
        $sessionKey = "ai_waiter_count_{$session->id}";
        Cache::put($sessionKey, 20, now()->addHours(1));

        $response = $this->withHeaders(['X-Session-Token' => $session->session_token])
            ->postJson('/api/public/ai-waiter/chat', [
                'message' => 'مرحبا',
            ]);

        $response->assertStatus(429);
        $response->assertJsonFragment([
            'success' => false,
        ]);
    }

    public function test_ai_waiter_handles_greetings_conversational(): void
    {
        $restaurant = Restaurant::firstOrFail();
        $restaurant->features = ['ai_waiter' => true];
        $restaurant->save();

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);

        $response = $this->withHeaders(['X-Session-Token' => $session->session_token])
            ->postJson('/api/public/ai-waiter/chat', [
                'message' => 'هلا',
            ]);

        $response->assertOk();
        $this->assertNotEmpty($response->json('data.reply'));
        $this->assertIsArray($response->json('data.recommended_items'));
    }

    public function test_ai_waiter_handles_gratitude_conversational(): void
    {
        $restaurant = Restaurant::firstOrFail();
        $restaurant->features = ['ai_waiter' => true];
        $restaurant->save();

        $table = RestaurantTable::where('restaurant_id', $restaurant->id)->firstOrFail();
        $session = app(TableSessionService::class)->resolveOrCreate($table);

        $response = $this->withHeaders(['X-Session-Token' => $session->session_token])
            ->postJson('/api/public/ai-waiter/chat', [
                'message' => 'شكراً لك يعطيك العافية',
            ]);

        $response->assertOk();
        $this->assertNotEmpty($response->json('data.reply'));
        $this->assertIsArray($response->json('data.recommended_items'));
    }
}
