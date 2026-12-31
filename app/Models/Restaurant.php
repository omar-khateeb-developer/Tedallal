<?php

namespace App\Models;

use App\Enums\RestaurantPlan;
use App\Enums\RestaurantStatus;
use App\Support\MoneyCalculator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Restaurant extends Model
{
    use HasFactory;

    public const MINI_COFFEE_WHEEL_ACCESS_METHODS = ['customer_page', 'invoice_qr', 'both'];

    protected $fillable = [
        'name',
        'slug',
        'type',
        'plan',
        'windows_count',
        'logo',
        'phone',
        'address',
        'currency',
        'status',
        'subscription_expires_at',
        'is_trial',
        'grace_hours',
        'agreed_price',
        'billing_currency',
        'navbar_image',
        'features',
        'whatsapp_status',
        'whatsapp_driver',
        'whatsapp_cloud_config',
        'whatsapp_phone',
        'whatsapp_connected_at',
        'whatsapp_auto_reply_enabled',
        'whatsapp_auto_reply_message',
        'whatsapp_expiring_reminders_enabled',
    ];

    protected $hidden = [
        'whatsapp_cloud_config',
    ];

    protected $attributes = [
        'currency' => 'SYP',
        'type' => 'postpaid',
        'plan' => 'basic',
        'grace_hours' => 72,
    ];

    protected $appends = [
        'logo',
        'navbar_image',
        'plan_label',
        'effective_features',
        'is_expired',
        'days_remaining',
        'hours_remaining',
        'is_in_grace_period',
        'is_hard_expired',
        'grace_hours_remaining',
        'grace_ends_at',
        'subscription_status',
    ];

    protected function casts(): array
    {
        return [
            'status' => RestaurantStatus::class,
            'plan' => RestaurantPlan::class,
            'features' => 'array',
            'windows_count' => 'integer',
            'subscription_expires_at' => 'datetime',
            'is_trial' => 'boolean',
            'grace_hours' => 'integer',
            'agreed_price' => 'decimal:2',
            'whatsapp_cloud_config' => 'encrypted:array',
            'whatsapp_connected_at' => 'datetime',
            'whatsapp_auto_reply_enabled' => 'boolean',
            'whatsapp_expiring_reminders_enabled' => 'boolean',
        ];
    }

    public function resolveWhatsappDriver(): string
    {
        $driver = (string) ($this->whatsapp_driver ?: config('whatsapp.driver', 'qr'));
        return in_array($driver, ['qr', 'cloud_api'], true) ? $driver : 'qr';
    }

    public function isPrepaid(): bool
    {
        return ($this->type ?? 'postpaid') === 'prepaid'
            || ($this->isMiniCoffee() && $this->miniCoffeePaymentMode() === 'prepaid');
    }

    public static function generateUniqueSlug(string $name): string
    {
        $base = \Illuminate\Support\Str::slug($name);
        if ($base === '') {
            $base = 'restaurant';
        }

        do {
            $slug = $base . '-' . random_int(1000, 9999);
        } while (static::where('slug', $slug)->exists());

        return $slug;
    }

    public function isPostpaid(): bool
    {
        return ! $this->isPrepaid();
    }

    public function shouldHideItemPrices(): bool
    {
        return (bool) (($this->features ?? [])['hide_item_prices'] ?? false);
    }

    public function isMiniCoffee(): bool
    {
        return ($this->type ?? 'postpaid') === 'mini_coffee';
    }

    public function miniCoffeeWheelAccessMethod(): string
    {
        $method = ($this->features ?? [])['mini_coffee_wheel_access'] ?? 'customer_page';

        return in_array($method, self::MINI_COFFEE_WHEEL_ACCESS_METHODS, true)
            ? $method
            : 'customer_page';
    }

    public function miniCoffeePaymentMode(): string
    {
        $mode = ($this->features ?? [])['mini_coffee_payment_mode'] ?? 'postpaid';

        return in_array($mode, ['prepaid', 'postpaid'], true) ? $mode : 'postpaid';
    }

    /** @return array{seat_fee: string, hourly_fee: string, session_end_method: string} */
    public function miniCoffeeSessionFeeSettings(): array
    {
        $features = is_array($this->features) ? $this->features : [];
        $endMethod = $features['mini_coffee_session_end_method'] ?? 'cashier_close';

        return [
            'seat_fee' => MoneyCalculator::normalize(isset($features['mini_coffee_seat_fee']) ? (string) $features['mini_coffee_seat_fee'] : '0'),
            'hourly_fee' => MoneyCalculator::normalize(isset($features['mini_coffee_hourly_fee']) ? (string) $features['mini_coffee_hourly_fee'] : '0'),
            'session_end_method' => in_array($endMethod, ['final_payment', 'cashier_close'], true) ? $endMethod : 'cashier_close',
        ];
    }

    protected function logo(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: function (?string $value) {
                if (! $value) return null;
                if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
                    return $value;
                }
                $clean = ltrim(parse_url($value, PHP_URL_PATH) ?? '', '/');
                $publicFile = public_path($clean);
                if (file_exists($publicFile) && is_file($publicFile)) {
                    if (preg_match('/\.(jpe?g|png)$/i', $clean) === 1) {
                        $webpPath = preg_replace('/\.(jpe?g|png)$/i', '.webp', $clean);
                        if (is_string($webpPath) && is_file(public_path($webpPath))) {
                            return '/' . $webpPath;
                        }
                    }

                    return '/' . $clean;
                }
                return null;
            },
        );
    }

    protected function navbarImage(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: function (?string $value) {
                if (! $value) return null;
                if (str_starts_with($value, 'http')) {
                    $value = parse_url($value, PHP_URL_PATH);
                }
                $clean = ltrim($value, '/');
                if (preg_match('/\.(jpe?g|png)$/i', $clean) === 1) {
                    $webpPath = preg_replace('/\.(jpe?g|png)$/i', '.webp', $clean);
                    if (is_string($webpPath) && is_file(public_path($webpPath))) {
                        return '/' . $webpPath;
                    }
                }

                return '/' . $clean;
            },
        );
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function tables(): HasMany
    {
        return $this->hasMany(RestaurantTable::class);
    }

    public function menuCategories(): HasMany
    {
        return $this->hasMany(MenuCategory::class);
    }

    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(TableReservation::class);
    }

    public function subscriptionPayments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class)->latest();
    }

    public function platformNotificationLogs(): HasMany
    {
        return $this->hasMany(PlatformNotificationLog::class)->latest('sent_at');
    }

    public function isActive(): bool
    {
        return $this->status === RestaurantStatus::Active && ! $this->isHardExpired();
    }

    public function isBasic(): bool
    {
        return $this->plan === RestaurantPlan::Basic;
    }

    public function isPro(): bool
    {
        return $this->plan === RestaurantPlan::Pro;
    }

    public function isMax(): bool
    {
        return $this->plan === RestaurantPlan::Max;
    }

    public function graceHours(): int
    {
        return $this->grace_hours !== null ? max(0, (int) $this->grace_hours) : 72;
    }

    public function graceEndsAt(): ?\Illuminate\Support\Carbon
    {
        if (! $this->subscription_expires_at) {
            return null;
        }

        return $this->subscription_expires_at->copy()->addHours($this->graceHours());
    }

    public function isExpired(): bool
    {
        if (! $this->subscription_expires_at) {
            return false;
        }
        return $this->subscription_expires_at->isPast();
    }

    public function isInGracePeriod(): bool
    {
        if (! $this->subscription_expires_at || ! $this->subscription_expires_at->isPast()) {
            return false;
        }

        $graceEnd = $this->graceEndsAt();
        return $graceEnd !== null && now()->lte($graceEnd);
    }

    public function isHardExpired(): bool
    {
        if (! $this->subscription_expires_at) {
            return false;
        }

        $graceEnd = $this->graceEndsAt();
        return $graceEnd !== null && now()->gt($graceEnd);
    }

    public function isSubscriptionActive(): bool
    {
        return $this->isActive() && ! $this->isHardExpired();
    }

    public function hoursRemaining(): ?int
    {
        if (! $this->subscription_expires_at) {
            return null;
        }
        if ($this->subscription_expires_at->isPast()) {
            return 0;
        }

        return max(1, (int) ceil(now()->diffInMinutes($this->subscription_expires_at, false) / 60));
    }

    public function daysRemaining(): ?int
    {
        if (! $this->subscription_expires_at) {
            return null;
        }
        if ($this->subscription_expires_at->isPast()) {
            return 0;
        }

        return max(1, (int) ceil(now()->diffInHours($this->subscription_expires_at, false) / 24));
    }

    public function graceHoursRemaining(): int
    {
        if (! $this->isInGracePeriod()) {
            return 0;
        }

        $graceEnd = $this->graceEndsAt();
        if (! $graceEnd) {
            return 0;
        }

        return max(1, (int) ceil(now()->diffInMinutes($graceEnd, false) / 60));
    }

    public function subscriptionStatus(): string
    {
        if ($this->status !== RestaurantStatus::Active || $this->isHardExpired()) {
            return 'suspended';
        }
        if ($this->isInGracePeriod()) {
            return 'grace_period';
        }
        if (! $this->subscription_expires_at) {
            return 'unlimited';
        }
        if ($this->is_trial) {
            return 'trial';
        }
        $days = $this->daysRemaining();
        if ($days !== null && $days <= 7) {
            return 'expiring_soon';
        }

        return 'active';
    }

    public function getPlanLabelAttribute(): string
    {
        return $this->planLabel();
    }

    public function planLabel(): string
    {
        return $this->plan?->label() ?? 'الأساسية (Basic)';
    }

    public function getIsExpiredAttribute(): bool
    {
        return $this->isExpired();
    }

    public function getDaysRemainingAttribute(): ?int
    {
        return $this->daysRemaining();
    }

    public function getHoursRemainingAttribute(): ?int
    {
        return $this->hoursRemaining();
    }

    public function getIsInGracePeriodAttribute(): bool
    {
        return $this->isInGracePeriod();
    }

    public function getIsHardExpiredAttribute(): bool
    {
        return $this->isHardExpired();
    }

    public function getGraceHoursRemainingAttribute(): int
    {
        return $this->graceHoursRemaining();
    }

    public function getGraceEndsAtAttribute(): ?string
    {
        return $this->graceEndsAt()?->format('Y-m-d H:i');
    }

    public function getSubscriptionStatusAttribute(): string
    {
        return $this->subscriptionStatus();
    }

    public function getEffectiveFeaturesAttribute(): array
    {
        return $this->computedFeatures();
    }

    public function computedFeatures(): array
    {
        $planDefaults = ($this->plan instanceof RestaurantPlan)
            ? $this->plan->features()
            : (RestaurantPlan::tryFrom((string) $this->plan)?->features() ?? RestaurantPlan::Basic->features());

        $custom = is_array($this->features) ? $this->features : [];
        return array_merge($planDefaults, $custom);
    }

    public function hasFeature(string $feature): bool
    {
        if ($this->isHardExpired()) {
            return false;
        }
        $features = $this->computedFeatures();
        return ! empty($features[$feature]);
    }

    public function hasAiWaiterFeature(): bool
    {
        return $this->hasFeature('ai_waiter');
    }

    public function hasOffersFeature(): bool
    {
        return $this->hasFeature('offers');
    }

    public function hasAnalyticsFeature(): bool
    {
        return $this->hasFeature('analytics');
    }

    public function hasWhatsappRemindersFeature(): bool
    {
        return $this->hasFeature('whatsapp_reminders');
    }

    public function isWhatsappConnected(): bool
    {
        return $this->whatsapp_status === 'connected';
    }

    public function hasWhatsappAiReplyFeature(): bool
    {
        return $this->hasFeature('whatsapp_ai_reply');
    }

    public function isWhatsappAutoReplyActive(): bool
    {
        if (! $this->hasWhatsappAiReplyFeature()) {
            return false;
        }

        return (bool) $this->whatsapp_auto_reply_enabled && ! empty($this->whatsapp_auto_reply_message);
    }

    public function hasMenuEngineeringFeature(): bool
    {
        return $this->hasFeature('menu_engineering');
    }

    public function hasFloorPlanFeature(): bool
    {
        return $this->hasFeature('floor_plan');
    }

    public function customers(): HasMany
    {
        return $this->hasMany(RestaurantCustomer::class);
    }

    public function autoPrintTrigger(): string
    {
        $trigger = ($this->features ?? [])['auto_print_trigger'] ?? null;

        if (in_array($trigger, ['off', 'on_ready', 'on_served'], true)) {
            return $trigger;
        }

        return ! empty(($this->features ?? [])['auto_print_on_ready']) ? 'on_ready' : 'off';
    }

    public function shouldAutoPrintOnReady(): bool
    {
        return $this->autoPrintTrigger() === 'on_ready';
    }

    public function shouldAutoPrintOnServed(): bool
    {
        return $this->autoPrintTrigger() === 'on_served';
    }

    public function shouldRequireWheelWhatsapp(): bool
    {
        if (! $this->hasWhatsappRemindersFeature()) {
            return false;
        }
        return (bool) (($this->features ?? [])['wheel_require_whatsapp'] ?? true);
    }

    public function shouldRevealWheelCodeAfterSave(): bool
    {
        return (bool) (($this->features ?? [])['wheel_reveal_code_after_save'] ?? false);
    }

    public function wheelActivationDelayHours(): int
    {
        $delay = (int) (($this->features ?? [])['wheel_activation_delay_hours'] ?? 2);

        return in_array($delay, [0, 2, 12, 24], true) ? $delay : 2;
    }

    /**
     * Resolve structured loyalty milestone settings for this restaurant.
     *
     * @return array{enabled: bool, target_visits: int, reward_type: string, reward_value: float, menu_item_id: ?int, reward_label: string, monetary_value: float}
     */
    public function loyaltyConfig(): array
    {
        $f = $this->features ?? [];
        $enabled = $this->hasWhatsappRemindersFeature() && (bool) ($f['loyalty_enabled'] ?? false);
        $targetVisits = max(2, min(50, (int) ($f['loyalty_target_visits'] ?? 5)));
        $rewardType = in_array($f['loyalty_reward_type'] ?? '', ['percentage', 'fixed', 'free_item'], true)
            ? $f['loyalty_reward_type']
            : 'percentage';
        $rewardValue = (float) ($f['loyalty_reward_value'] ?? 50);
        $menuItemId = ! empty($f['loyalty_menu_item_id']) ? (int) $f['loyalty_menu_item_id'] : null;

        $currency = \App\Support\MoneyCalculator::displayCurrency($this->currency);

        $rewardLabel = '';
        $monetaryValue = $rewardValue;

        if ($rewardType === 'free_item' && $menuItemId) {
            $item = MenuItem::withoutGlobalScopes()
                ->where('restaurant_id', $this->id)
                ->find($menuItemId);
            if ($item) {
                $monetaryValue = (float) $item->price;
                $cleanPrice = ($monetaryValue == (int) $monetaryValue) ? number_format($monetaryValue, 0) : number_format($monetaryValue, 2);
                $rewardLabel = "طبق مجاني: {$item->name} (بقيمة {$cleanPrice} {$currency})";
            } else {
                $rewardType = 'percentage';
                $rewardValue = 50;
                $monetaryValue = 50;
                $rewardLabel = 'خصم 50% على الطلب القادم';
            }
        } elseif ($rewardType === 'fixed') {
            $cleanVal = ($rewardValue == (int) $rewardValue) ? number_format($rewardValue, 0) : number_format($rewardValue, 2);
            $rewardLabel = "قسيمة خصم بقيمة {$cleanVal} {$currency}";
        } else {
            $cleanVal = ($rewardValue == (int) $rewardValue) ? (int) $rewardValue : $rewardValue;
            $rewardLabel = "خصم {$cleanVal}% على الطلب القادم";
        }

        return [
            'enabled' => $enabled,
            'target_visits' => $targetVisits,
            'reward_type' => $rewardType,
            'reward_value' => $rewardValue,
            'menu_item_id' => $menuItemId,
            'reward_label' => $rewardLabel,
            'monetary_value' => $monetaryValue,
        ];
    }
}
