<?php

namespace App\Services;

use App\Enums\RestaurantPlan;
use App\Enums\RestaurantStatus;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\PlatformNotificationLog;
use App\Models\PromoCode;
use App\Models\Restaurant;
use App\Models\RestaurantCustomer;
use App\Models\RestaurantTable;
use App\Models\SubscriptionPayment;
use App\Support\MoneyCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

class SubscriptionLifecycleService
{
    public const STAGES = [
        'welcome' => 'ترحيب وتدشين الحساب',
        'activation_day3' => 'فحص التفعيل والميزات (اليوم 3)',
        'midpoint_value' => 'تقرير الإنجاز (منتصف الاشتراك)',
        'expiry_7d' => 'تذكير ما قبل الانتهاء (7 أيام)',
        'expiry_3d' => 'تذكير حماية الاستمرارية (3 أيام)',
        'expiry_1d' => 'التنبيه الأخير (24 ساعة)',
        'grace_started' => 'إشعار تفعيل فترة السماح (72 ساعة)',
        'renewal_receipt' => 'إيصال تأكيد التجديد والترقية',
    ];

    public const FEATURE_LABELS = [
        'analytics' => 'التحليلات الذكية',
        'offers' => 'العروض وعجلة الحظ',
        'ai_waiter' => 'الويتر الذكي AI',
        'custom_branding' => 'الهوية المخصصة (QR)',
        'whatsapp_reminders' => 'تذكيرات الولاء بالواتساب',
        'whatsapp_ai_reply' => 'الرد التلقائي الذكي بالواتساب',
        'menu_engineering' => 'هندسة المنيو والربحية',
        'floor_plan' => 'مخطط الصالة التفاعلي',
    ];

    public function __construct(
        private WhatsAppGatewayService $gatewayService
    ) {}

    /**
     * Summarize real restaurant activity & feature utilization for value-driven retention.
     *
     * @return array{
     *   orders_30d: int,
     *   revenue_30d: string,
     *   revenue_display: string,
     *   currency_display: string,
     *   customers_total: int,
     *   customers_30d: int,
     *   tables_count: int,
     *   menu_items_count: int,
     *   enabled_features: array<int, string>,
     *   unused_features: array<int, string>,
     *   utilization_score: int
     * }
     */
    public function buildRestaurantMetrics(Restaurant $restaurant): array
    {
        $since = now()->subDays(30);

        $orders30dQuery = Order::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->where('created_at', '>=', $since);

        $orders30d = (clone $orders30dQuery)->count();
        $recognizedTotals = (clone $orders30dQuery)
            ->recognizedRevenue()
            ->pluck('total');

        $revenueStr = '0.00';
        foreach ($recognizedTotals as $amount) {
            $revenueStr = MoneyCalculator::add($revenueStr, MoneyCalculator::normalize((string) $amount));
        }

        $currencyDisplay = MoneyCalculator::displayCurrency($restaurant->billing_currency ?: $restaurant->currency);
        $hasFraction = ! str_ends_with($revenueStr, '.00');
        $revenueDisplay = number_format((float) $revenueStr, $hasFraction ? 2 : 0);

        $customersTotal = RestaurantCustomer::where('restaurant_id', $restaurant->id)->count();
        $customers30d = RestaurantCustomer::where('restaurant_id', $restaurant->id)
            ->where('created_at', '>=', $since)
            ->count();

        $tablesCount = RestaurantTable::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->count();

        $menuItemsCount = MenuItem::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->count();

        $offersCount = MenuItem::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->whereNotNull('compare_at_price')
            ->whereColumn('compare_at_price', '>', 'price')
            ->count();

        $promosCount = PromoCode::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->count();

        $movedFloorTables = RestaurantTable::withoutGlobalScopes()
            ->where('restaurant_id', $restaurant->id)
            ->where(function ($q) {
                $q->where('pos_x', '!=', 50)->orWhere('pos_y', '!=', 50);
            })
            ->count();

        $effective = $restaurant->computedFeatures();
        $enabledLabels = [];
        $unusedLabels = [];

        foreach (self::FEATURE_LABELS as $key => $label) {
            if (empty($effective[$key])) {
                continue;
            }
            $enabledLabels[] = $label;

            $isUsed = match ($key) {
                'offers' => ($offersCount + $promosCount) > 0,
                'whatsapp_reminders' => $restaurant->isWhatsappConnected() && (bool) $restaurant->whatsapp_expiring_reminders_enabled,
                'whatsapp_ai_reply' => $restaurant->isWhatsappConnected() && (bool) $restaurant->whatsapp_auto_reply_enabled,
                'floor_plan' => $movedFloorTables > 0,
                'custom_branding' => ! empty($restaurant->logo) || ! empty($restaurant->navbar_image),
                'analytics', 'menu_engineering', 'ai_waiter' => $orders30d > 0 && $menuItemsCount >= 3,
                default => true,
            };

            if (! $isUsed) {
                $unusedLabels[] = $label;
            }
        }

        $enabledCount = count($enabledLabels);
        $usedCount = $enabledCount - count($unusedLabels);
        $utilizationScore = $enabledCount > 0
            ? (int) round(($usedCount / $enabledCount) * 100)
            : ($menuItemsCount > 0 && $tablesCount > 0 ? 100 : 50);

        return [
            'orders_30d' => $orders30d,
            'revenue_30d' => $revenueStr,
            'revenue_display' => $revenueDisplay,
            'currency_display' => $currencyDisplay,
            'customers_total' => $customersTotal,
            'customers_30d' => $customers30d,
            'tables_count' => $tablesCount,
            'menu_items_count' => $menuItemsCount,
            'enabled_features' => $enabledLabels,
            'unused_features' => $unusedLabels,
            'utilization_score' => $utilizationScore,
        ];
    }

    /**
     * Build a psychologically grounded Arabic WhatsApp message for a lifecycle stage.
     *
     * @param array<string, mixed> $context
     */
    public function composeMessage(Restaurant $restaurant, string $stage, array $context = []): string
    {
        $metrics = $this->buildRestaurantMetrics($restaurant);
        $planLabel = $restaurant->planLabel();
        $loginUrl = rtrim((string) config('app.url', 'https://tedallal.tech'), '/') . '/login';
        $expiryDate = $restaurant->subscription_expires_at?->format('Y-m-d') ?? 'غير محدد';
        $daysLeft = $restaurant->daysRemaining();
        $graceHours = $restaurant->graceHours();
        $graceRemaining = $restaurant->graceHoursRemaining();

        $featuresBullet = ! empty($metrics['enabled_features'])
            ? '• ' . implode("\n• ", $metrics['enabled_features'])
            : '• المنيو الذكي QR وإدارة الطاولات والمطبخ KDS';

        $valueLine = $metrics['orders_30d'] > 0
            ? "📊 خلال آخر 30 يوماً أدار *تدلّل* لمطعمكم *{$metrics['orders_30d']} طلباً* بمبيعات مسجلة *{$metrics['revenue_display']} {$metrics['currency_display']}*"
              . ($metrics['customers_total'] > 0 ? " وبناء قاعدة ولاء تضم *{$metrics['customers_total']} عميل*." : '.')
            : "🍽️ مطعمكم جاهز على المنظومة لاستقبال طلبات الطاولات وتسريع المطبخ وبناء قاعدة عملاء الـ CRM.";

        $agreedLine = ($restaurant->agreed_price !== null && (float) $restaurant->agreed_price > 0)
            ? "\n💳 قيمة الباقة المعتمدة لمطعمكم: *"
              . $this->formatMoneyAmount((float) $restaurant->agreed_price)
              . ' ' . MoneyCalculator::displayCurrency($restaurant->billing_currency ?: $restaurant->currency) . '*'
            : '';

        if ($stage === 'welcome') {
            return "👑 *أهلاً بكم في منظومة «تدلّل» — شريككم للضيافة الذكية*\n"
                . "يسعدنا انضمام *{$restaurant->name}* إلينا!\n\n"
                . "📦 *باقتكم الحالية:* {$planLabel}"
                . ($restaurant->subscription_expires_at ? " (فعّالة حتى {$expiryDate})" : '') . "\n"
                . "✨ *الميزات المفعّلة لكم:*\n{$featuresBullet}\n\n"
                . "🚀 *خطواتكم الأولى خلال 5 دقائق:*\n"
                . "1️⃣ مراجعة أصناف المنيو وأسعارها\n"
                . "2️⃣ طباعة رموز QR للطاولات\n"
                . "3️⃣ تجربة طلب مباشر من أي طاولة\n\n"
                . "🔗 رابط لوحة الإدارة: {$loginUrl}\n"
                . "نحن معكم خطوة بخطوة — لأي مساعدة، ردّوا على هذه الرسالة مباشرة ✨";
        }

        if ($stage === 'activation_day3') {
            $tips = [];
            if ($metrics['menu_items_count'] < 5) {
                $tips[] = "إضافة باقي أطباقكم مع صور شهية ترفع متوسط الطلب";
            }
            if (! empty($metrics['unused_features'])) {
                $tips[] = 'تفعيل ميزات باقتكم غير المستخدمة بعد: *' . implode('، ', array_slice($metrics['unused_features'], 0, 3)) . '*';
            }
            $tipText = ! empty($tips)
                ? "💡 *فرص سريعة جاهزة في حسابكم اليوم:*\n• " . implode("\n• ", $tips)
                : "✅ انطلاقتكم ممتازة! جميع الميزات الأساسية تعمل لديكم بنشاط.";

            return "👋 *متابعة اطمئنان من فريق «تدلّل» — {$restaurant->name}*\n"
                . "مضت 3 أيام على انطلاقكم، وأردنا التأكد أن كل شيء يسير بسلاسة مع فريق الصالة والمطبخ.\n\n"
                . "{$tipText}\n\n"
                . "🔗 الدخول السريع: {$loginUrl}\n"
                . "إذا احتجتم أن نضبط أي خطوة معكم عن بُعد، فقط أرسلوا لنا كلمة *مساعدة* 🤝";
        }

        if ($stage === 'midpoint_value') {
            $unusedHint = ! empty($metrics['unused_features'])
                ? "\n\n🎁 *هدية استغلال باقتكم:* ما زال بإمكانكم تشغيل *" . $metrics['unused_features'][0] . "* لرفع مبيعات هذا الشهر أكثر!"
                : '';

            return "🌟 *تقرير إنجاز منتصف الفترة — {$restaurant->name}*\n"
                . "{$valueLine}{$unusedHint}\n\n"
                . "شكراً لثقتكم بمنظومة «تدلّل» — هدفنا أن يحقق مطعمكم أعلى عائد بأقل مجهود تشغيلي ✨";
        }

        if ($stage === 'expiry_7d') {
            return "🗓️ *تنبيه لطيف من «تدلّل» — {$restaurant->name}*\n"
                . "بقي *{$daysLeft} أيام* على نهاية صلاحية باقة *{$planLabel}* (تاريخ الانتهاء: *{$expiryDate}*).\n\n"
                . "{$valueLine}\n\n"
                . "✨ *الميزات المستمرة باشتراككم:*\n{$featuresBullet}{$agreedLine}\n\n"
                . "للتجديد المبكر دون انقطاع أو للاستفسار عن باقة 3 أشهر / السنوية المخفّضة، ردّوا على هذه الرسالة وسنرتبها لكم فوراً 👑";
        }

        if ($stage === 'expiry_3d') {
            return "⏳ *حفاظاً على استمرارية الصالة والمطبخ — {$restaurant->name}*\n"
                . "تبقّى *{$daysLeft} أيام* فقط على انتهاء اشتراككم في باقة *{$planLabel}* ({$expiryDate}).\n\n"
                . "{$valueLine}{$agreedLine}\n\n"
                . "تجديدكم قبل الموعد يضمن بقاء منيو الطاولات وشاشات المطبخ وقاعدة عملائكم تعمل بسلاسة دون أي توقف.\n"
                . "💬 لتأكيد التجديد الآن، يكفي الرد بكلمة *تجديد* هنا.";
        }

        if ($stage === 'expiry_1d') {
            return "🔔 *تذكير أخير قبل موعد التجديد — {$restaurant->name}*\n"
                . "ينتهي اشتراككم في باقة *{$planLabel}* غداً (*{$expiryDate}*).\n\n"
                . "نحن جاهزون لتجديد اشتراككم في دقيقة واحدة لضمان استمرار كل خدماتكم وميزاتكم دون توقف{$agreedLine}.\n"
                . "أرسلوا لنا تأكيدكم أو تواصلوا معنا عبر الواتساب الآن ✨";
        }

        if ($stage === 'grace_started') {
            $hoursText = $graceRemaining > 0 ? $graceRemaining : $graceHours;

            return "🛡️ *فعّلنا لكم فترة سماح مجانية ({$graceHours} ساعة) — {$restaurant->name}*\n"
                . "انتهت مدة اشتراككم المجدولة في {$expiryDate}، *ولكي لا يتأثر عمل الصالة أو ضيوفكم أثناء الخدمة* قمنا بتمديد التشغيل تلقائياً لفترة سماح *{$hoursText} ساعة إضافية*.\n\n"
                . "{$valueLine}{$agreedLine}\n\n"
                . "يرجى إتمام التجديد قبل انتهاء مهلة الـ {$graceHours} ساعة لتفادي التوقف المؤقت للمنيو والنظام. ردّوا علينا الآن لإتمام التجديد خلال ثوانٍ 🤝";
        }

        // renewal_receipt
        $amountVal = $context['amount'] ?? null;
        $currencyVal = MoneyCalculator::displayCurrency((string) ($context['currency'] ?? $restaurant->billing_currency ?: $restaurant->currency));
        $methodLabel = $this->paymentMethodLabel((string) ($context['payment_method'] ?? 'cash'));
        $daysAdded = (int) ($context['days_added'] ?? 30);

        $paymentLine = ($amountVal !== null && (float) $amountVal > 0)
            ? "\n💵 *الدفعة المستلمة:* " . $this->formatMoneyAmount((float) $amountVal) . " {$currencyVal} ({$methodLabel})"
            : '';

        return "✅ *تم تجديد اشتراككم بنجاح — {$restaurant->name}*\n"
            . "شكراً لشراكتكم المستمرة مع منظومة «تدلّل» 👑\n\n"
            . "📦 *الباقة:* {$planLabel}\n"
            . "⏳ *المدة المضافة:* {$daysAdded} يوماً\n"
            . "📅 *صالح لغاية:* {$expiryDate}{$paymentLine}\n\n"
            . "✨ *الميزات الفعالة حالياً:*\n{$featuresBullet}\n\n"
            . "🔗 دخول لوحة الإدارة: {$loginUrl}\n"
            . "نتمنى لكم موسماً مليئاً بالنجاح والطلبات! ✨";
    }

    private function formatMoneyAmount(float $amount): string
    {
        $rounded = round($amount, 2);

        return $rounded == (int) $rounded
            ? number_format($rounded, 0)
            : number_format($rounded, 2);
    }

    public function paymentMethodLabel(string $method): string
    {
        return match ($method) {
            'cash' => 'نقدي (Cash)',
            'bank_transfer' => 'حوالة بنكية / صرافة',
            'syriatel_cash' => 'سيريتل كاش',
            'sham_cash' => 'شام كاش',
            'mtn_cash' => 'MTN كاش',
            default => 'اتفاق مباشر',
        };
    }

    public function resolveCycleKey(Restaurant $restaurant, string $stage): string
    {
        if (in_array($stage, ['welcome', 'activation_day3'], true)) {
            return 'onboarding';
        }

        if ($stage === 'renewal_receipt') {
            return 'renewal_' . now()->format('Y-m-d_His');
        }

        return $restaurant->subscription_expires_at
            ? $restaurant->subscription_expires_at->format('Y-m-d')
            : 'unlimited';
    }

    public function hasSentStage(Restaurant $restaurant, string $stage, ?string $cycleKey = null): bool
    {
        $key = $cycleKey ?? $this->resolveCycleKey($restaurant, $stage);

        return PlatformNotificationLog::where('restaurant_id', $restaurant->id)
            ->where('stage', $stage)
            ->where('cycle_key', $key)
            ->where('status', 'sent')
            ->exists();
    }

    /**
     * Send a WhatsApp lifecycle message using the Platform Gateway and persist audit log.
     *
     * @param array<string, mixed> $context
     * @return array{success: bool, log: PlatformNotificationLog, error: ?string}
     */
    public function sendStageMessage(
        Restaurant $restaurant,
        string $stage,
        ?string $customBody = null,
        ?int $sentBy = null,
        array $context = []
    ): array {
        $phone = trim((string) ($restaurant->phone ?: $restaurant->whatsapp_phone));
        $body = trim((string) ($customBody ?: $this->composeMessage($restaurant, $stage, $context)));
        $cycleKey = $this->resolveCycleKey($restaurant, $stage);

        if ($phone === '') {
            $log = PlatformNotificationLog::create([
                'restaurant_id' => $restaurant->id,
                'stage' => $stage,
                'cycle_key' => $cycleKey,
                'recipient_phone' => null,
                'message_body' => $body,
                'status' => 'failed',
                'error_message' => 'لا يوجد رقم هاتف أو واتساب مسجل للمطعم.',
                'sent_by' => $sentBy,
                'sent_at' => now(),
            ]);

            return [
                'success' => false,
                'log' => $log,
                'error' => $log->error_message,
            ];
        }

        $res = $this->gatewayService->sendPlatformMessage($phone, $body, false);
        $ok = (bool) ($res['success'] ?? false);

        $log = PlatformNotificationLog::create([
            'restaurant_id' => $restaurant->id,
            'stage' => $stage,
            'cycle_key' => $cycleKey,
            'recipient_phone' => $phone,
            'message_body' => $body,
            'status' => $ok ? 'sent' : 'failed',
            'error_message' => $ok ? null : ($res['error'] ?? 'تعذر الإرسال عبر بوابة واتساب المنصة'),
            'sent_by' => $sentBy,
            'sent_at' => now(),
        ]);

        return [
            'success' => $ok,
            'log' => $log,
            'error' => $ok ? null : $log->error_message,
        ];
    }

    /**
     * Renew/extend/upgrade a restaurant subscription inside a transaction and log billing entry.
     *
     * @param array<string, mixed> $payload
     * @return array{restaurant: Restaurant, payment: SubscriptionPayment, notification: ?array}
     */
    public function recordSubscriptionAction(Restaurant $restaurant, array $payload, ?int $actorId = null): array
    {
        $daysAdded = max(1, (int) ($payload['days_added'] ?? 30));
        $billingCycle = (string) ($payload['billing_cycle'] ?? 'monthly');
        $planValue = (string) ($payload['plan'] ?? ($restaurant->plan instanceof RestaurantPlan ? $restaurant->plan->value : (string) $restaurant->plan));
        $amount = (float) ($payload['amount'] ?? 0);
        $currency = strtoupper((string) ($payload['currency'] ?? $restaurant->billing_currency ?: $restaurant->currency ?: 'SYP'));
        $paymentMethod = (string) ($payload['payment_method'] ?? 'cash');
        $referenceNote = isset($payload['reference_note']) ? trim((string) $payload['reference_note']) : null;
        $sendWhatsapp = ! empty($payload['send_whatsapp']);

        /** @var array{restaurant: Restaurant, payment: SubscriptionPayment} $txResult */
        $txResult = DB::transaction(function () use (
            $restaurant,
            $daysAdded,
            $billingCycle,
            $planValue,
            $amount,
            $currency,
            $paymentMethod,
            $referenceNote,
            $actorId,
            $payload
        ) {
            $startBase = ($restaurant->subscription_expires_at && $restaurant->subscription_expires_at->isFuture())
                ? $restaurant->subscription_expires_at->copy()
                : now();

            $newEnd = $startBase->copy()->addDays($daysAdded);

            $updateData = [
                'plan' => $planValue,
                'status' => RestaurantStatus::Active,
                'subscription_expires_at' => $newEnd,
                'is_trial' => $billingCycle === 'trial',
            ];

            if (array_key_exists('agreed_price', $payload)) {
                $updateData['agreed_price'] = $payload['agreed_price'];
            }
            if (! empty($payload['billing_currency'])) {
                $updateData['billing_currency'] = strtoupper((string) $payload['billing_currency']);
            }
            if (array_key_exists('grace_hours', $payload) && $payload['grace_hours'] !== null) {
                $updateData['grace_hours'] = max(0, min(336, (int) $payload['grace_hours']));
            }

            $restaurant->update($updateData);

            $payment = SubscriptionPayment::create([
                'restaurant_id' => $restaurant->id,
                'recorded_by' => $actorId,
                'plan' => $planValue,
                'billing_cycle' => $billingCycle,
                'days_added' => $daysAdded,
                'amount' => $amount,
                'currency' => $currency,
                'payment_method' => $paymentMethod,
                'reference_note' => $referenceNote ?: null,
                'period_starts_at' => $startBase,
                'period_ends_at' => $newEnd,
            ]);

            return [
                'restaurant' => $restaurant->fresh(),
                'payment' => $payment,
            ];
        });

        $notification = null;
        if ($sendWhatsapp) {
            $notification = $this->sendStageMessage(
                $txResult['restaurant'],
                'renewal_receipt',
                null,
                $actorId,
                [
                    'amount' => $amount,
                    'currency' => $currency,
                    'payment_method' => $paymentMethod,
                    'days_added' => $daysAdded,
                ]
            );
        }

        return [
            'restaurant' => $txResult['restaurant'],
            'payment' => $txResult['payment'],
            'notification' => $notification,
        ];
    }

    /**
     * Evaluate all active restaurants and dispatch due WhatsApp lifecycle messages once per cycle.
     *
     * @return array{checked: int, dispatched: int, skipped: int, failed: int, details: array<int, array<string, mixed>>}
     */
    public function processDailyLifecycle(bool $dryRun = false, bool $noDelay = false): array
    {
        $restaurants = Restaurant::query()
            ->where('status', RestaurantStatus::Active)
            ->whereNotNull('subscription_expires_at')
            ->get();

        $checked = 0;
        $dispatched = 0;
        $skipped = 0;
        $failed = 0;
        $details = [];

        foreach ($restaurants as $restaurant) {
            $checked++;
            $stage = $this->determineDueStage($restaurant);

            if (! $stage) {
                $skipped++;
                continue;
            }

            if ($this->hasSentStage($restaurant, $stage)) {
                $skipped++;
                continue;
            }

            if ($dryRun) {
                $dispatched++;
                $details[] = [
                    'restaurant_id' => $restaurant->id,
                    'restaurant' => $restaurant->name,
                    'stage' => $stage,
                    'status' => 'dry_run',
                ];
                continue;
            }

            if ($dispatched > 0 && ! $noDelay && ! app()->runningUnitTests()) {
                Sleep::for(random_int(8, 18))->seconds();
            }

            $result = $this->sendStageMessage($restaurant, $stage);
            if ($result['success']) {
                $dispatched++;
            } else {
                $failed++;
            }

            $details[] = [
                'restaurant_id' => $restaurant->id,
                'restaurant' => $restaurant->name,
                'stage' => $stage,
                'status' => $result['success'] ? 'sent' : 'failed',
                'error' => $result['error'],
            ];
        }

        return [
            'checked' => $checked,
            'dispatched' => $dispatched,
            'skipped' => $skipped,
            'failed' => $failed,
            'details' => $details,
        ];
    }

    public function determineDueStage(Restaurant $restaurant): ?string
    {
        if (! $restaurant->subscription_expires_at || $restaurant->isHardExpired()) {
            return null;
        }

        if ($restaurant->isInGracePeriod()) {
            return 'grace_started';
        }

        $hoursLeft = $restaurant->hoursRemaining();
        $daysLeft = $restaurant->daysRemaining();

        if ($hoursLeft !== null && $hoursLeft <= 28) {
            return 'expiry_1d';
        }
        if ($daysLeft !== null && $daysLeft <= 3) {
            return 'expiry_3d';
        }
        if ($daysLeft !== null && $daysLeft <= 7) {
            return 'expiry_7d';
        }

        if ($restaurant->created_at) {
            $daysSinceJoin = (int) $restaurant->created_at->diffInDays(now());
            if ($daysSinceJoin >= 3 && $daysSinceJoin <= 5) {
                return 'activation_day3';
            }
            if ($daysSinceJoin >= 14 && $daysSinceJoin <= 17) {
                return 'midpoint_value';
            }
        }

        return null;
    }
}
