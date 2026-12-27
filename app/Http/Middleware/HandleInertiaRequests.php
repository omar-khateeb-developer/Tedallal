<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'role' => $request->user()->isSuperAdmin() ? 'super_admin' : $request->user()->roles->first()?->name,
                    'role_label' => $request->user()->isSuperAdmin()
                        ? ($request->user()->email === 'super@tedallal.test' ? 'مدير النظام الرئيسي' : 'مدير النظام')
                        : UserRole::labelFor($request->user()->roles->first()?->name, $request->user()->default_window),
                    'default_window' => $request->user()->default_window,
                    'status' => $request->user()->status,
                    'permissions' => $request->user()->email === 'admin@tedallal.test'
                        ? $request->user()->getAllPermissions()->pluck('name')->reject(fn ($p) => $p === 'toggle_maintenance')->values()
                        : $request->user()->getAllPermissions()->pluck('name'),
                    'can_toggle_maintenance' => $request->user()->canToggleMaintenance(),
                ] : null,
                'restaurant' => $request->user() && ! $request->user()->isSuperAdmin() && $request->user()->restaurant ? [
                    'id' => $request->user()->restaurant->id,
                    'name' => $request->user()->restaurant->name,
                    'type' => $request->user()->restaurant->type ?? 'postpaid',
                    'payment_mode' => $request->user()->restaurant->isPrepaid() ? 'prepaid' : 'postpaid',
                    'type_label' => ($request->user()->restaurant->type ?? 'postpaid') === 'prepaid' ? 'دفع مسبق (Prepaid)' : 'دفع لاحق (Postpaid)',
                    'windows_count' => (int) ($request->user()->restaurant->windows_count ?? 1),
                    'currency' => $request->user()->restaurant->currency,
                    'logo' => $request->user()->restaurant->logo,
                    'navbar_image' => $request->user()->restaurant->navbar_image,
                    'plan' => $request->user()->restaurant->plan instanceof \App\Enums\RestaurantPlan ? $request->user()->restaurant->plan->value : ($request->user()->restaurant->plan ?? 'basic'),
                    'plan_label' => $request->user()->restaurant->planLabel(),
                    'features' => $request->user()->restaurant->computedFeatures(),
                    'subscription_expires_at' => $request->user()->restaurant->subscription_expires_at?->format('Y-m-d H:i'),
                    'days_remaining' => $request->user()->restaurant->daysRemaining(),
                    'hours_remaining' => $request->user()->restaurant->hoursRemaining(),
                    'is_expired' => $request->user()->restaurant->isExpired(),
                    'is_trial' => (bool) $request->user()->restaurant->is_trial,
                    'is_in_grace_period' => $request->user()->restaurant->isInGracePeriod(),
                    'is_hard_expired' => $request->user()->restaurant->isHardExpired(),
                    'grace_hours_remaining' => $request->user()->restaurant->graceHoursRemaining(),
                    'grace_ends_at' => $request->user()->restaurant->graceEndsAt()?->format('Y-m-d H:i'),
                    'subscription_status' => $request->user()->restaurant->subscriptionStatus(),
                    'whatsapp_status' => $request->user()->restaurant->whatsapp_status ?? 'disconnected',
                    'whatsapp_phone' => $request->user()->restaurant->whatsapp_phone,
                    'whatsapp_otp_alert' => Cache::get("restaurant_whatsapp_otp_alert_{$request->user()->restaurant->id}"),
                ] : null,
            ],
            'restaurantId' => $request->user()?->restaurant_id,
            'platformWhatsapp' => (string) config('tedallal.platform_whatsapp', '963947064593'),
            'locale' => app()->getLocale(),
            'translations' => __('app'),
            'vapidPublicKey' => (string) (config('webpush.vapid.public_key') ?? ''),
        ];
    }
}
