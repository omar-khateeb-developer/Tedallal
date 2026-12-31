<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Events\OrderStatusChanged;
use App\Events\TableUpdated;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class OrderStatusTransitionService
{
    public function transition(Order $order, OrderStatus $target, User $actor, array $attributes = []): Order
    {
        return DB::transaction(function () use ($order, $target, $actor, $attributes) {
            $order = Order::withoutGlobalScopes()
                ->with(['restaurant', 'table', 'tableSession'])
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $current = $order->status;

            if (! $current->canTransitionTo($target)) {
                throw ValidationException::withMessages([
                    'status' => ["لا يمكن تغيير الحالة من {$current->label()} إلى {$target->label()}."],
                ]);
            }

            // تقييد صلاحيات المحاسب (الكاشير): الكاشير يستلم المبلغ لنقل الطلب للمطبخ (Accepted)، ويسلّم الطلبات الجاهزة للزبائن (Served)
            if ($target === OrderStatus::Cancelled && ($current !== OrderStatus::Pending || $order->paid_at !== null)) {
                throw ValidationException::withMessages([
                    'status' => ['يمكن إلغاء الطلب فقط قبل الدفع وقبل إرساله إلى المطبخ.'],
                ]);
            }

            if ($actor->isCashier() && ! $actor->isAdmin()) {
                if (! in_array($target, [OrderStatus::Accepted, OrderStatus::Served, OrderStatus::Cancelled], true)) {
                    throw ValidationException::withMessages([
                        'status' => ['دور المحاسب يقتصر على تأكيد استلام المبلغ وتسليم الطلبات الجاهزة للزبائن.'],
                    ]);
                }
            }

            $updateData = ['status' => $target];

            $restaurant = $order->restaurant;

            // في مطاعم الدفع المسبق: التحقق من سداد الفاتورة قبل تحويل الطلب للتحضير
            if ($restaurant && $restaurant->isPrepaid()) {
                if ($current === OrderStatus::Pending && $target === OrderStatus::Preparing) {
                    throw ValidationException::withMessages([
                        'status' => ['لا يمكن للنافذة استلام الطلب قبل تأكيد استلام المبلغ من الكاشير.'],
                    ]);
                }
                if ($current === OrderStatus::Pending && $target === OrderStatus::Accepted && ! ($actor->isCashier() || $actor->isAdmin())) {
                    throw ValidationException::withMessages([
                        'status' => ['تأكيد استلام المبلغ يتم عبر الكاشير حصراً.'],
                    ]);
                }
                if ($target === OrderStatus::Accepted && ! $order->paid_at) {
                    $updateData['paid_at'] = now();
                    $updateData['paid_by'] = $actor->id;
                }
            }

            // تسجيل رقم النافذة عند استلام الطلب للتحضير من قبل إحدى النوافذ
            if (isset($attributes['pickup_window']) && $attributes['pickup_window'] !== null && $attributes['pickup_window'] !== '') {
                $updateData['pickup_window'] = (int) $attributes['pickup_window'];
            } elseif ($target === OrderStatus::Preparing && ! $order->pickup_window && $actor->default_window) {
                $updateData['pickup_window'] = (int) $actor->default_window;
            }

            // تسجيل وقت الحالة تلقائياً
            $timestampColumn = Order::statusTimestampFor($target);
            if ($timestampColumn) {
                $updateData[$timestampColumn] = now();
            }

            $order->update($updateData);

            if ($order->table && $order->service_type !== 'takeaway') {
                if ($target === OrderStatus::Served) {
                    $order->table->update([
                        'operational_stage' => 'served',
                        'stage_updated_at' => now(),
                    ]);
                } elseif ($target === OrderStatus::Preparing || $target === OrderStatus::Accepted) {
                    $order->table->update([
                        'operational_stage' => 'preparing',
                        'stage_updated_at' => now(),
                        'session_started_at' => $order->table->session_started_at ?? now(),
                    ]);
                } elseif ($target === OrderStatus::Cancelled) {
                    $otherActiveOrders = $order->tableSession?->orders()
                        ->where('id', '!=', $order->id)
                        ->whereNotIn('status', [OrderStatus::Served, OrderStatus::Cancelled])
                        ->get(['status']) ?? collect();
                    $hasKitchenOrders = $otherActiveOrders->contains(fn (Order $activeOrder): bool => in_array(
                        $activeOrder->status,
                        [OrderStatus::Accepted, OrderStatus::Preparing, OrderStatus::Ready],
                        true,
                    ));

                    $order->table->update([
                        'operational_stage' => $hasKitchenOrders
                            ? 'preparing'
                            : ($order->tableSession?->isActive() ? 'seated' : 'available'),
                        'stage_updated_at' => now(),
                    ]);
                }
            }

            // استرجاع رصيد استخدام الكوبون تلقائياً وبأمان تزامني عند إلغاء الطلب
            if ($target === OrderStatus::Cancelled && $order->promo_code_id) {
                $promo = PromoCode::withoutGlobalScopes()
                    ->whereKey($order->promo_code_id)
                    ->lockForUpdate()
                    ->first();

                if ($promo) {
                    if ($promo->times_used > 0) {
                        $promo->decrement('times_used');
                    }
                    if ($promo->is_single_use) {
                        $promo->update(['is_active' => true]);
                    }
                    Log::info('Reclaimed promo code usage after order cancellation', [
                        'order_id' => $order->id,
                        'promo_code_id' => $promo->id,
                        'code' => $promo->code,
                        'is_single_use' => $promo->is_single_use,
                    ]);
                }
            }

            // تعطيل أي قسيمة عجلة حظ تولدت من طلب تم إلغاؤه (لمنع استغلال أكواد الطلبات الملغاة)
            if ($target === OrderStatus::Cancelled) {
                $wheelToken = $order->wheelToken()->first();
                if ($wheelToken && $wheelToken->generated_promo_code_id) {
                    $spawnedPromo = PromoCode::withoutGlobalScopes()
                        ->whereKey($wheelToken->generated_promo_code_id)
                        ->lockForUpdate()
                        ->first();

                    if ($spawnedPromo && $spawnedPromo->times_used === 0 && $spawnedPromo->is_active) {
                        $spawnedPromo->update(['is_active' => false]);
                        Log::info('Revoked generated wheel promo code due to cancelled origin order', [
                            'order_id' => $order->id,
                            'generated_promo_code_id' => $spawnedPromo->id,
                            'code' => $spawnedPromo->code,
                        ]);
                    }
                }
            }

            // إغلاق جلسة الطاولة تلقائياً عند تقديم وسداد آخر طلب نشط لمنع تداخل الجلسات مع زبائن لاحقين
            // في المقاهي الصغيرة: تبقى الجلسة مفتوحة حتى ينهيها الكاشير ليُحتسب وقت التدفئة والجلوس بدقة
            if ($target === OrderStatus::Served && $order->table_session_id) {
                $session = $order->tableSession;
                if ($session && $session->isActive() && ! ($restaurant && $restaurant->isMiniCoffee())) {
                    $hasOtherActiveOrders = $session->orders()
                        ->where('id', '!=', $order->id)
                        ->whereNotIn('status', [OrderStatus::Served, OrderStatus::Cancelled])
                        ->exists();

                    if (! $hasOtherActiveOrders && ($order->paid_at || ($restaurant && $restaurant->isPrepaid()))) {
                        $session->close();
                        Log::info('TableSession closed automatically upon final order completion', [
                            'session_id' => $session->id,
                            'table_id' => $order->table_id,
                            'order_id' => $order->id,
                        ]);
                    }
                }
            }

            Log::info('Order status changed', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'from' => $current->value,
                'to' => $target->value,
                'pickup_window' => $order->pickup_window,
                'user_id' => $actor->id,
                'user_role' => $actor->role instanceof UserRole ? $actor->role->value : $actor->role,
            ]);

            $freshOrder = $order->fresh(['items', 'table', 'restaurant', 'paidBy', 'promoCode']);

            DB::afterCommit(function () use ($freshOrder, $current, $target) {
                try {
                    OrderStatusChanged::dispatch($freshOrder, $current, $target);
                } catch (\Throwable $e) {
                    Log::warning('Broadcast failed (Reverb may be offline): ' . $e->getMessage(), [
                        'order_id' => $freshOrder->id,
                        'order_number' => $freshOrder->order_number,
                    ]);
                }

                if ($freshOrder->table && $freshOrder->service_type !== 'takeaway') {
                    TableUpdated::dispatchSafe($freshOrder->table);
                }
            });

            return $freshOrder;
        });
    }
}
