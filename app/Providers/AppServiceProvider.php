<?php

namespace App\Providers;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Policies\MenuCategoryPolicy;
use App\Policies\MenuItemPolicy;
use App\Policies\OrderPolicy;
use App\Policies\RestaurantPolicy;
use App\Policies\RestaurantTablePolicy;
use App\Policies\UserPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    protected $policies = [
        Restaurant::class => RestaurantPolicy::class,
        RestaurantTable::class => RestaurantTablePolicy::class,
        MenuCategory::class => MenuCategoryPolicy::class,
        MenuItem::class => MenuItemPolicy::class,
        Order::class => OrderPolicy::class,
        User::class => UserPolicy::class,
    ];

    public function register(): void
    {
        $this->app->scoped(\App\Services\RestaurantContext::class);
        $this->app->singleton(\App\Services\WhatsApp\WhatsAppManager::class);
        $this->app->bind(\App\Contracts\WhatsAppGatewayInterface::class, function ($app) {
            return $app->make(\App\Services\WhatsApp\WhatsAppManager::class)->driver();
        });
    }

    public function boot(): void
    {
        // حماية سيبرانية صارمة: إغلاق وضع التطوير تماماً في بيئة الإنتاج لمنع تسريب أي بيانات تتبع
        if ($this->app->environment('production')) {
            config(['app.debug' => false]);
        }

        Vite::prefetch(concurrency: 3);

        $this->configureRateLimiting();

        foreach ($this->policies as $model => $policy) {
            Gate::policy($model, $policy);
        }

        Gate::before(function ($user, $ability) {
            if ($user->isSuperAdmin()) {
                return true;
            }
            return null;
        });

        \Illuminate\Support\Facades\Route::bind('promoCode', function ($value) {
            $restaurantId = auth()->user()?->restaurant_id;
            if ($restaurantId) {
                return \App\Models\PromoCode::withoutGlobalScopes()
                    ->where('restaurant_id', $restaurantId)
                    ->findOrFail($value);
            }
            return \App\Models\PromoCode::withoutGlobalScopes()->findOrFail($value);
        });
    }

    /**
     * تكوين محددات معدل الطلبات (Rate Limiters) الذكية لحماية الشبكات المشتركة (Wi-Fi Aware)
     */
    protected function configureRateLimiting(): void
    {
        // 1. التصفح العام لقوائم الطعام وتفاصيل الطاولات
        RateLimiter::for('public-api', function (Request $request) {
            $session = $request->cookie('tedallal_session') 
                ?? $request->header('X-Session-Token');

            if ($session) {
                return Limit::perMinute(120)->by('public-api:session:' . $session);
            }

            // لشبكة Wi-Fi المشتركة بدون جلسة، يتم التوسيع لـ 300 طلب بالدقيقة لمنع حظر الزوار
            return Limit::perMinute(300)->by('public-api:ip:' . $request->ip());
        });

        // 2. تأكيد وإرسال الطلبات (معزول لكل جلسة طاولة على حدة)
        RateLimiter::for('public-orders', function (Request $request) {
            $session = $request->cookie('tedallal_session') 
                ?? $request->header('X-Session-Token')
                ?? $request->input('session_token');

            $key = $session ? 'order:session:' . $session : 'order:ip:' . $request->ip();

            return Limit::perMinute(15)->by($key)->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'تم تجاوز الحد المسموح من الطلبات لهذه الطاولة، يرجى الانتظار دقيقة والمحاولة مجدداً.',
                    'errors' => [
                        'order' => ['يرجى الانتظار دقيقة قبل إرسال طلب جديد.'],
                    ],
                ], 429, $headers);
            });
        });

        // 3. فحص وتطبيق كوبونات الخصم (معزول لكل طاولة لمنع التخمين)
        RateLimiter::for('public-promo-codes', function (Request $request) {
            $session = $request->cookie('tedallal_session') 
                ?? $request->header('X-Session-Token');

            $key = $session ? 'promo:session:' . $session : 'promo:ip:' . $request->ip();

            return Limit::perMinute(15)->by($key)->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'تم تجاوز عدد محاولات فحص الكوبونات لهذه الطاولة، يرجى المحاولة بعد دقيقة.',
                    'errors' => [
                        'promo_code' => ['تم تجاوز عدد محاولات إدخال الكوبون المسموح بها.'],
                    ],
                ], 429, $headers);
            });
        });

        // 4. بدء جلسات الطاولات (معزول لرمز كل طاولة على حدة)
        RateLimiter::for('public-sessions', function (Request $request) {
            $tableToken = $request->input('table_token') ?? 'generic';
            $key = 'session:' . $request->ip() . ':' . $tableToken;

            return Limit::perMinute(20)->by($key)->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'يرجى الانتظار لحظات قبل بدء جلسة جديدة لهذه الطاولة.',
                ], 429, $headers);
            });
        });

        // 5. محدد معدل الإرسال المعزول لكل مطعم عبر واتساب (رسالة واحدة كل 8-15 ثانية)
        RateLimiter::for('whatsapp-tenant', function (object $job) {
            $tenantKey = property_exists($job, 'restaurantId') ? (string) $job->restaurantId : 'platform';
            $decaySeconds = max(8, min(15, (int) config('whatsapp.governance.tenant_min_interval_seconds', 10)));

            return Limit::perSecond(1, $decaySeconds)->by("wa-tenant:{$tenantKey}");
        });

        // 6. محدد رسائل الحملات والتسويق عبر واتساب (رسالة واحدة كل 30-60 ثانية لكل مطعم)
        RateLimiter::for('whatsapp-marketing', function (object $job) {
            $tenantKey = property_exists($job, 'restaurantId') ? (string) $job->restaurantId : 'platform';
            $decaySeconds = max(30, min(60, (int) config('whatsapp.governance.marketing_min_interval_seconds', 45)));

            return Limit::perSecond(1, $decaySeconds)->by("wa-marketing:{$tenantKey}");
        });
    }
}
