<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\ApiController;
use App\Models\PlatformNotificationLog;
use App\Models\Restaurant;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionLifecycleService;
use App\Support\MoneyCalculator;
use Illuminate\Http\Request;

class SubscriptionController extends ApiController
{
    public function __construct(
        private SubscriptionLifecycleService $lifecycleService
    ) {}

    public function overview()
    {
        $restaurants = Restaurant::with([
            'subscriptionPayments' => fn ($q) => $q->limit(1),
            'platformNotificationLogs' => fn ($q) => $q->limit(1),
        ])->latest()->get();

        $counts = [
            'total' => $restaurants->count(),
            'active_paid' => 0,
            'trial' => 0,
            'expiring_soon' => 0,
            'grace_period' => 0,
            'suspended' => 0,
            'unlimited' => 0,
        ];

        $lowUtilizationCount = 0;
        $metricsById = [];

        foreach ($restaurants as $restaurant) {
            $state = $restaurant->subscriptionStatus();
            if ($state === 'active') {
                $counts['active_paid']++;
            } elseif (isset($counts[$state])) {
                $counts[$state]++;
            }

            $metrics = $this->lifecycleService->buildRestaurantMetrics($restaurant);
            $metricsById[$restaurant->id] = $metrics;
            if (! empty($metrics['unused_features']) && $restaurant->isActive()) {
                $lowUtilizationCount++;
            }
        }

        // إجمالي التحصيل خلال الشهر الحالي حسب العملة
        $monthPayments = SubscriptionPayment::where('created_at', '>=', now()->startOfMonth())->get();
        $collectedByCurrency = [];
        foreach ($monthPayments as $pay) {
            $curr = MoneyCalculator::displayCurrency($pay->currency);
            if (! isset($collectedByCurrency[$curr])) {
                $collectedByCurrency[$curr] = '0.00';
            }
            $collectedByCurrency[$curr] = MoneyCalculator::add(
                $collectedByCurrency[$curr],
                MoneyCalculator::normalize((string) $pay->amount)
            );
        }

        $recentPayments = SubscriptionPayment::with('restaurant:id,name')
            ->latest()
            ->limit(15)
            ->get();

        $recentLogs = PlatformNotificationLog::with('restaurant:id,name')
            ->latest('sent_at')
            ->limit(20)
            ->get();

        return $this->success([
            'counts' => $counts,
            'low_utilization_count' => $lowUtilizationCount,
            'monthly_collected' => $collectedByCurrency,
            'total_payments_this_month' => $monthPayments->count(),
            'metrics_by_restaurant' => $metricsById,
            'recent_payments' => $recentPayments,
            'recent_notifications' => $recentLogs,
            'stages' => SubscriptionLifecycleService::STAGES,
        ]);
    }

    public function show(Restaurant $restaurant)
    {
        $metrics = $this->lifecycleService->buildRestaurantMetrics($restaurant);
        $payments = $restaurant->subscriptionPayments()->with('recorder:id,name')->limit(30)->get();
        $notifications = $restaurant->platformNotificationLogs()->with('sender:id,name')->limit(30)->get();

        return $this->success([
            'restaurant' => $restaurant,
            'metrics' => $metrics,
            'payments' => $payments,
            'notifications' => $notifications,
            'stages' => SubscriptionLifecycleService::STAGES,
            'due_stage' => $this->lifecycleService->determineDueStage($restaurant),
        ]);
    }

    public function renew(Request $request, Restaurant $restaurant)
    {
        $validated = $request->validate([
            'plan' => 'required|string|in:basic,pro,max',
            'billing_cycle' => 'required|string|in:monthly,quarterly,yearly,trial,custom',
            'days_added' => 'required|integer|min:1|max:3650',
            'amount' => 'required|numeric|min:0',
            'currency' => 'required|string|max:3',
            'payment_method' => 'required|string|in:cash,bank_transfer,syriatel_cash,sham_cash,mtn_cash,other',
            'reference_note' => 'nullable|string|max:255',
            'agreed_price' => 'nullable|numeric|min:0',
            'billing_currency' => 'nullable|string|max:3',
            'grace_hours' => 'nullable|integer|min:0|max:336',
            'send_whatsapp' => 'sometimes|boolean',
        ]);

        $result = $this->lifecycleService->recordSubscriptionAction(
            $restaurant,
            $validated,
            $request->user()?->id
        );

        return $this->success([
            'restaurant' => $result['restaurant'],
            'payment' => $result['payment'],
            'notification' => $result['notification'],
            'message' => 'تم تحديث الاشتراك وتسجيل الدفعة بنجاح.',
        ]);
    }

    public function previewMessage(Request $request, Restaurant $restaurant)
    {
        $stages = array_keys(SubscriptionLifecycleService::STAGES);
        $validated = $request->validate([
            'stage' => 'required|string|in:' . implode(',', $stages),
        ]);

        $message = $this->lifecycleService->composeMessage($restaurant, $validated['stage']);

        return $this->success([
            'stage' => $validated['stage'],
            'recipient_phone' => $restaurant->phone ?: $restaurant->whatsapp_phone,
            'message' => $message,
        ]);
    }

    public function sendMessage(Request $request, Restaurant $restaurant)
    {
        $stages = array_keys(SubscriptionLifecycleService::STAGES);
        $validated = $request->validate([
            'stage' => 'required|string|in:' . implode(',', $stages),
            'message_body' => 'nullable|string|max:4000',
        ]);

        $res = $this->lifecycleService->sendStageMessage(
            $restaurant,
            $validated['stage'],
            $validated['message_body'] ?? null,
            $request->user()?->id
        );

        if (! $res['success']) {
            return $this->error($res['error'] ?: 'فشل إرسال الرسالة عبر واتساب المنصة.', 422, [
                'log' => $res['log'],
            ]);
        }

        return $this->success([
            'log' => $res['log'],
            'message' => 'تم إرسال رسالة الواتساب للمطعم وتوثيقها بنجاح.',
        ]);
    }

    public function runLifecycle(Request $request)
    {
        $dryRun = (bool) $request->boolean('dry_run', false);
        $summary = $this->lifecycleService->processDailyLifecycle($dryRun, true);

        return $this->success(array_merge($summary, [
            'message' => $dryRun
                ? 'تمت معاينة التنبيهات المستحقة دون إرسال.'
                : 'تم تنفيذ دورة فحص الاشتراكات وإرسال التنبيهات المستحقة.',
        ]));
    }
}
