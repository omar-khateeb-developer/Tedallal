<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\ApiController;
use App\Models\Restaurant;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RestaurantController extends ApiController
{
    public function index()
    {
        return $this->success(Restaurant::latest()->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'sometimes|string|in:postpaid,prepaid,mini_coffee',
            'plan' => 'sometimes|string|in:basic,pro,max',
            'subscription_days' => 'sometimes|nullable|integer|min:0|max:3650',
            'is_trial' => 'sometimes|boolean',
            'grace_hours' => 'sometimes|nullable|integer|min:0|max:336',
            'agreed_price' => 'sometimes|nullable|numeric|min:0',
            'billing_currency' => 'sometimes|nullable|string|max:3',
            'windows_count' => 'sometimes|nullable|integer|min:1|max:50',
            'tables_count' => 'sometimes|nullable|integer|min:0|max:200',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:1000',
            'currency' => 'sometimes|nullable|string|max:3',
            'manager_name' => 'required|string|max:255',
            'manager_email' => 'required|string|email|max:255|unique:users,email',
            'manager_password' => 'nullable|string|min:6',
        ]);

        $subscriptionExpiresAt = null;
        if (!empty($validated['subscription_days']) && (int)$validated['subscription_days'] > 0) {
            $subscriptionExpiresAt = now()->addDays((int)$validated['subscription_days']);
        }

        $restaurantData = [
            'name' => $validated['name'],
            'type' => $validated['type'] ?? 'postpaid',
            'plan' => $validated['plan'] ?? 'basic',
            'subscription_expires_at' => $subscriptionExpiresAt,
            'is_trial' => (bool) ($validated['is_trial'] ?? false),
            'grace_hours' => isset($validated['grace_hours']) ? (int) $validated['grace_hours'] : 72,
            'agreed_price' => $validated['agreed_price'] ?? null,
            'billing_currency' => isset($validated['billing_currency']) ? strtoupper((string) $validated['billing_currency']) : null,
            'windows_count' => ($validated['type'] ?? 'postpaid') === 'mini_coffee'
                ? 1
                : (($validated['type'] ?? 'postpaid') === 'prepaid' ? (int) ($validated['windows_count'] ?? 1) : 1),
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'currency' => $validated['currency'] ?? 'SYP',
            'slug' => Restaurant::generateUniqueSlug($validated['name']),
            'status' => 'active',
        ];

        $restaurant = Restaurant::create($restaurantData);

        // إنشاء الطاولات تلقائياً إذا تم تحديد عددها
        $tablesCount = (int) ($validated['tables_count'] ?? 0);
        if ($tablesCount > 0) {
            $tokenGen = app(\App\Services\TokenGenerator::class);
            $qrService = app(\App\Services\QrCodeService::class);
            for ($i = 1; $i <= $tablesCount; $i++) {
                $table = \App\Models\RestaurantTable::create([
                    'restaurant_id' => $restaurant->id,
                    'name' => 'طاولة ' . $i,
                    'public_token' => $tokenGen->generatePublicToken(),
                    'status' => 'active',
                ]);
                try {
                    $qrService->generateForTable($table);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('QR generation failed for table: ' . $e->getMessage());
                }
            }
        }

        $manager = \App\Models\User::create([
            'restaurant_id' => $restaurant->id,
            'name' => $validated['manager_name'],
            'email' => $validated['manager_email'],
            'password' => \Illuminate\Support\Facades\Hash::make($validated['manager_password'] ?: 'password'),
            'status' => \App\Enums\UserStatus::Active,
        ]);
        $manager->assignRole(\App\Enums\UserRole::Admin->value);

        return response()->json($restaurant, 201);
    }

    public function update(Request $request, Restaurant $restaurant)
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'type' => 'sometimes|required|string|in:postpaid,prepaid,mini_coffee',
            'plan' => 'sometimes|required|string|in:basic,pro,max',
            'subscription_expires_at' => 'sometimes|nullable|date',
            'extend_days' => 'sometimes|nullable|integer|min:1|max:3650',
            'is_trial' => 'sometimes|boolean',
            'grace_hours' => 'sometimes|nullable|integer|min:0|max:336',
            'agreed_price' => 'sometimes|nullable|numeric|min:0',
            'billing_currency' => 'sometimes|nullable|string|max:3',
            'windows_count' => 'sometimes|nullable|integer|min:1|max:50',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:1000',
            'currency' => 'sometimes|required|string|max:3',
            'status' => 'sometimes|required|string|in:active,inactive',
            'features' => 'sometimes|nullable|array',
            'features.auto_print_trigger' => 'sometimes|string|in:off,on_ready,on_served',
            'features.wheel_require_whatsapp' => 'sometimes|boolean',
            'features.wheel_reveal_code_after_save' => 'sometimes|boolean',
            'features.wheel_activation_delay_hours' => 'sometimes|integer|in:0,2,12,24',
            'features.loyalty_enabled' => 'sometimes|boolean',
            'features.loyalty_target_visits' => 'sometimes|integer|min:2|max:50',
            'features.loyalty_reward_type' => 'sometimes|string|in:percentage,fixed,free_item',
            'features.loyalty_reward_value' => 'sometimes|numeric|min:0|max:1000000',
        ]);

        if (!empty($validated['extend_days'])) {
            $base = ($restaurant->subscription_expires_at && $restaurant->subscription_expires_at->isFuture())
                ? $restaurant->subscription_expires_at
                : now();
            $validated['subscription_expires_at'] = $base->copy()->addDays((int) $validated['extend_days']);
            unset($validated['extend_days']);
        }

        // Merge features with existing ones instead of replacing
        if ($request->has('features')) {
            $existingFeatures = is_array($restaurant->features) ? $restaurant->features : [];
            $featureUpdates = $request->input('features', []);
            $validated['features'] = array_merge($existingFeatures, is_array($featureUpdates) ? $featureUpdates : []);
        }

        $restaurant->update($validated);

        return response()->json($restaurant->fresh());
    }
}
