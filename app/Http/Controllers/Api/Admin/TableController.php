<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\OrderStatus;
use App\Enums\SessionStatus;
use App\Events\TableUpdated;
use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\RestaurantTableResource;
use App\Models\RestaurantTable;
use App\Models\TableSession;
use App\Services\ActivityLogger;
use App\Services\MiniCoffeeSessionFeeService;
use App\Services\QrCodeService;
use App\Services\RestaurantContext;
use App\Services\TokenGenerator;
use App\Support\MoneyCalculator;
use App\Http\Requests\StoreTableRequest;
use App\Http\Requests\UpdateTableRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class TableController extends ApiController
{
    public function __construct(
        private readonly RestaurantContext $restaurantContext,
        private readonly TokenGenerator $tokenGenerator,
        private readonly QrCodeService $qrCodeService,
    ) {}

    public function index()
    {
        $restaurant = $this->restaurantContext->current();

        $tables = RestaurantTable::query()
            ->where('restaurant_id', $restaurant->id)
            ->with(['activeSession.orders' => fn ($q) => $q->latest('id')->withCount('items')])
            ->orderBy('name')
            ->get();

        return $this->success(RestaurantTableResource::collection($tables));
    }

    public function activeSessions(MiniCoffeeSessionFeeService $feeService)
    {
        $restaurant = $this->restaurantContext->current();
        $isMiniCoffee = $restaurant->isMiniCoffee();
        $feeSettings = $isMiniCoffee ? $restaurant->miniCoffeeSessionFeeSettings() : null;

        $sessions = TableSession::query()
            ->where('status', SessionStatus::Active)
            ->whereHas('table', function ($q) use ($restaurant) {
                $q->where('restaurant_id', $restaurant->id)
                    ->where(function ($tq) {
                        $tq->whereNull('table_type')
                            ->orWhere('table_type', '!=', RestaurantTable::TYPE_TAKEAWAY);
                    });
            })
            ->with([
                'table',
                'orders' => fn ($q) => $q->where('status', '!=', OrderStatus::Cancelled->value)->orderBy('id'),
            ])
            ->orderByDesc('started_at')
            ->get()
            ->map(function (TableSession $session) use ($feeService, $isMiniCoffee, $feeSettings) {
                $table = $session->table;
                $orders = $session->orders;
                $unfinishedCount = $orders->whereIn('status', [
                    OrderStatus::Pending,
                    OrderStatus::Accepted,
                    OrderStatus::Preparing,
                    OrderStatus::Ready,
                ])->count();

                $ordersTotal = $orders->isEmpty()
                    ? '0.00'
                    : MoneyCalculator::add(...$orders->map(fn ($o) => (string) $o->total)->all());

                $unpaidOrders = $orders->filter(fn ($o) => $o->paid_at === null);
                $ordersUnpaidTotal = $unpaidOrders->isEmpty()
                    ? '0.00'
                    : MoneyCalculator::add(...$unpaidOrders->map(fn ($o) => (string) $o->total)->all());

                $fees = $isMiniCoffee
                    ? $feeService->estimateCurrentFees($session)
                    : [
                        'elapsed_minutes' => $session->started_at ? max(0, (int) $session->started_at->diffInMinutes(now())) : 0,
                        'seat_fee_amount' => '0.00',
                        'hourly_fee_amount' => '0.00',
                        'session_fee_total' => '0.00',
                    ];

                return [
                    'id' => $session->id,
                    'table_id' => $session->table_id,
                    'table_name' => $table?->name ?? 'طاولة',
                    'table_capacity' => (int) ($table?->capacity ?? 4),
                    'operational_stage' => $table?->operational_stage ?? 'seated',
                    'started_at' => $session->started_at?->toIso8601String(),
                    'billing_started_at' => $session->billing_started_at?->toIso8601String(),
                    'occupied_seats' => max(1, (int) ($session->occupied_seats ?: 1)),
                    'seat_fee_rate' => (string) ($session->seat_fee_rate ?? '0.00'),
                    'hourly_fee_rate' => (string) ($session->hourly_fee_rate ?? '0.00'),
                    'elapsed_minutes' => $fees['elapsed_minutes'],
                    'estimated_seat_fee' => $fees['seat_fee_amount'],
                    'estimated_hourly_fee' => $fees['hourly_fee_amount'],
                    'estimated_fee_total' => $fees['session_fee_total'],
                    'orders_count' => $orders->count(),
                    'unfinished_orders_count' => $unfinishedCount,
                    'orders_total' => $ordersTotal,
                    'orders_unpaid_total' => $ordersUnpaidTotal,
                    'grand_estimated_total' => MoneyCalculator::add($ordersUnpaidTotal, $fees['session_fee_total']),
                    'can_close' => $unfinishedCount === 0,
                    'is_mini_coffee' => $isMiniCoffee,
                    'session_end_method' => $feeSettings['session_end_method'] ?? 'cashier_close',
                ];
            })
            ->values();

        return $this->success($sessions);
    }

    public function store(StoreTableRequest $request)
    {
        $restaurant = $this->restaurantContext->current();
        $validated = $request->validated();

        $table = RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => $validated['name'],
            'public_token' => $this->tokenGenerator->generatePublicToken(),
            'status' => $validated['status'] ?? 'active',
            'table_type' => $validated['table_type'] ?? RestaurantTable::TYPE_DINE_IN,
            'pos_x' => $validated['pos_x'] ?? 50,
            'pos_y' => $validated['pos_y'] ?? 50,
            'shape' => $validated['shape'] ?? 'circle',
            'rotation' => $validated['rotation'] ?? 0,
            'capacity' => $validated['capacity'] ?? 4,
            'zone' => $validated['zone'] ?? 'main',
            'width' => $validated['width'] ?? 90,
            'height' => $validated['height'] ?? 90,
            'iot_device_id' => $validated['iot_device_id'] ?? null,
        ]);

        $this->qrCodeService->generateForTable($table);
        TableUpdated::dispatchSafe($table);

        \App\Services\ActivityLogger::log('create_table', "قام بإضافة طاولة جديدة: {$table->name}");

        return $this->success(new RestaurantTableResource($table), 201);
    }

    public function batchLayout(Request $request)
    {
        $restaurant = $this->restaurantContext->current();
        $validated = $request->validate([
            'tables' => ['required', 'array'],
            'tables.*.id' => ['required', 'integer'],
            'tables.*.pos_x' => ['required', 'numeric'],
            'tables.*.pos_y' => ['required', 'numeric'],
            'tables.*.shape' => ['sometimes', 'string', 'in:circle,rectangle,booth,vip'],
            'tables.*.rotation' => ['sometimes', 'integer'],
            'tables.*.capacity' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'tables.*.zone' => ['sometimes', 'string', 'max:64'],
            'tables.*.width' => ['sometimes', 'numeric'],
            'tables.*.height' => ['sometimes', 'numeric'],
        ]);

        $tableIds = collect($validated['tables'])->pluck('id');
        $tables = RestaurantTable::where('restaurant_id', $restaurant->id)
            ->whereIn('id', $tableIds)
            ->get()
            ->keyBy('id');

        foreach ($validated['tables'] as $item) {
            if ($table = $tables->get($item['id'])) {
                $table->update(array_filter([
                    'pos_x' => $item['pos_x'],
                    'pos_y' => $item['pos_y'],
                    'shape' => $item['shape'] ?? null,
                    'rotation' => $item['rotation'] ?? null,
                    'capacity' => $item['capacity'] ?? null,
                    'zone' => $item['zone'] ?? null,
                    'width' => $item['width'] ?? null,
                    'height' => $item['height'] ?? null,
                ], fn($val) => ! is_null($val)));
            }
        }

        \App\Services\ActivityLogger::log('update_floor_layout', "قام بتحديث المخطط المكاني للصالة");

        return $this->success([
            'message' => 'تم حفظ المخطط المكاني بنجاح',
            'tables_count' => count($validated['tables']),
        ]);
    }

    public function update(UpdateTableRequest $request, RestaurantTable $table)
    {
        $this->authorizeTable($table);
        $validated = $request->validated();

        $table->update($validated);
        TableUpdated::dispatchSafe($table);

        \App\Services\ActivityLogger::log('update_table', "قام بتعديل بيانات الطاولة: {$table->name}");

        return $this->success(new RestaurantTableResource($table->fresh()));
    }

    public function destroy(RestaurantTable $table)
    {
        $this->authorizeTable($table);

        if ($table->sessions()->where('status', 'active')->exists()) {
            return $this->error('لا يمكن حذف طاولة توجد عليها جلسة نشطة حالياً. يرجى إخلاء الطاولة أولاً.', 422);
        }

        if ($table->orders()->exists()) {
            return $this->error('لا يمكن حذف طاولة لها طلبات.', 422);
        }

        $restaurantId = (int) $table->restaurant_id;
        $tableId = (int) $table->id;
        $tableName = $table->name;

        // حذف ملف QR من storage قبل حذف السجل
        $this->qrCodeService->deleteForTable($table);

        $table->delete();
        TableUpdated::dispatchDeletedSafe($restaurantId, $tableId);

        \App\Services\ActivityLogger::log('delete_table', "قام بحذف الطاولة: {$tableName}");

        return response()->json(['success' => true, 'data' => null]);
    }

    public function regenerateToken(RestaurantTable $table)
    {
        $this->authorizeTable($table);

        $newToken = $this->tokenGenerator->generatePublicToken();
        
        // Generate new QR and delete old one FIRST before saving to DB
        $this->qrCodeService->regenerate($table, $newToken);
        
        $table->update(['public_token' => $newToken]);
        TableUpdated::dispatchSafe($table);

        \App\Services\ActivityLogger::log('update_table', "قام بتوليد رمز QR جديد للطاولة: {$table->name}");

        return $this->success(new RestaurantTableResource($table->fresh()));
    }

    public function qr(RestaurantTable $table): Response
    {
        $this->authorizeTable($table);

        return response($this->qrCodeService->getPngContents($table), 200, [
            'Content-Type' => 'image/png',
        ]);
    }

    public function closeActiveSession(Request $request, RestaurantTable $table, MiniCoffeeSessionFeeService $feeService)
    {
        $this->authorizeTable($table);

        if ($table->restaurant?->isMiniCoffee()) {
            abort_unless(
                $request->user()?->isAdmin() || $request->user()?->isCashier() || $request->user()?->isSupervisor(),
                403
            );

            $validated = $request->validate([
                'occupied_seats' => ['sometimes', 'integer', 'min:1', 'max:50'],
                'payment_confirmed' => ['sometimes', 'boolean'],
            ]);

            return DB::transaction(function () use ($table, $request, $validated, $feeService) {
                $lockedTable = RestaurantTable::query()->whereKey($table->id)->lockForUpdate()->firstOrFail();
                $session = $lockedTable->sessions()->where('status', 'active')->lockForUpdate()->latest('started_at')->first();

                if (! $session) {
                    return $this->success(['message' => 'لا توجد جلسة نشطة.', 'table' => new RestaurantTableResource($lockedTable)]);
                }

                $occupiedSeats = (int) ($validated['occupied_seats'] ?? $session->occupied_seats ?? 1);
                if ($occupiedSeats > (int) $lockedTable->capacity) {
                    return $this->error('عدد الكراسي المشغولة يتجاوز سعة الطاولة.', 422);
                }

                $unfinishedOrders = $session->orders()
                    ->whereIn('status', ['pending', 'accepted', 'preparing', 'ready'])
                    ->exists();
                if ($unfinishedOrders) {
                    return $this->error('لا يمكن إغلاق الجلسة قبل اكتمال الطلبات النشطة.', 422);
                }

                $restaurant = $lockedTable->restaurant;
                $feeSettings = $restaurant->miniCoffeeSessionFeeSettings();
                $paymentConfirmed = (bool) ($validated['payment_confirmed'] ?? false);
                if ($feeSettings['session_end_method'] === 'final_payment' && ! $paymentConfirmed) {
                    return $this->error('أكد استلام الحساب النهائي قبل إنهاء الجلسة.', 422);
                }

                $closedSession = $feeService->close($session, $occupiedSeats, $paymentConfirmed);
                if ($paymentConfirmed) {
                    $closedSession->orders()
                        ->where('status', '!=', 'cancelled')
                        ->whereNull('paid_at')
                        ->update([
                            'paid_at' => $closedSession->settled_at,
                            'paid_by' => $request->user()->id,
                        ]);
                }

                $lockedTable->update([
                    'operational_stage' => 'cleaning',
                    'stage_updated_at' => now(),
                    'bill_requested_at' => null,
                    'current_guest_name' => null,
                ]);
                TableUpdated::dispatchSafe($lockedTable);
                ActivityLogger::log('close_mini_coffee_session', "تم إغلاق جلسة مقهى صغير للطاولة: {$lockedTable->name}");

                return $this->success([
                    'message' => 'تم إنهاء الجلسة وإعداد الفاتورة النهائية.',
                    'table' => new RestaurantTableResource($lockedTable->fresh()),
                    'invoice_url' => route('admin.table_sessions.print', ['session' => $closedSession->id]),
                    'session_fee_total' => $closedSession->session_fee_total,
                ]);
            });
        }

        $session = $table->activeSession;
        if ($session) {
            if ($request->boolean('payment_confirmed')) {
                $session->orders()
                    ->where('status', '!=', OrderStatus::Cancelled->value)
                    ->whereNull('paid_at')
                    ->update([
                        'paid_at' => now(),
                        'paid_by' => $request->user()?->id,
                    ]);
            }
            $session->close();
        }

        $table->update([
            'operational_stage' => 'cleaning',
            'stage_updated_at' => now(),
            'bill_requested_at' => null,
            'current_guest_name' => null,
        ]);
        TableUpdated::dispatchSafe($table);

        \App\Services\ActivityLogger::log('vacate_table', "قام بإنهاء الجلسة وإخلاء الطاولة ونقلها لمرحلة التنظيف: {$table->name}");

        return $this->success([
            'message' => "تم إخلاء الطاولة ({$table->name}) ونقلها لمرحلة التنظيف.",
            'table' => new RestaurantTableResource($table->fresh()),
        ]);
    }

    public function updateMiniCoffeeSessionOccupancy(Request $request, RestaurantTable $table)
    {
        $this->authorizeTable($table);
        abort_unless($table->restaurant?->isMiniCoffee(), 404);

        $validated = $request->validate([
            'occupied_seats' => ['required', 'integer', 'min:1', 'max:50'],
        ]);
        $occupiedSeats = (int) $validated['occupied_seats'];
        if ($occupiedSeats > (int) $table->capacity) {
            return $this->error('عدد الكراسي المشغولة يتجاوز سعة الطاولة.', 422);
        }

        return DB::transaction(function () use ($table, $occupiedSeats) {
            $lockedTable = RestaurantTable::query()->whereKey($table->id)->lockForUpdate()->firstOrFail();
            $session = $lockedTable->sessions()->where('status', 'active')->lockForUpdate()->latest('started_at')->first();
            if (! $session) {
                return $this->error('لا توجد جلسة نشطة لهذه الطاولة.', 404);
            }

            $session->update(['occupied_seats' => $occupiedSeats]);
            TableUpdated::dispatchSafe($lockedTable);

            return $this->success([
                'occupied_seats' => $session->occupied_seats,
                'table' => new RestaurantTableResource($lockedTable->fresh()),
            ]);
        });
    }

    public function updateStage(Request $request, RestaurantTable $table)
    {
        $this->authorizeTable($table);

        $validated = $request->validate([
            'stage' => ['required', 'string', 'in:available,seated,preparing,served,bill_requested,cleaning'],
            'guest_name' => ['nullable', 'string', 'max:128'],
        ]);

        $stage = $validated['stage'];
        $updates = [
            'operational_stage' => $stage,
            'stage_updated_at' => now(),
        ];

        if ($stage === 'seated') {
            if (! $table->session_started_at) {
                $updates['session_started_at'] = now();
            }
            if (isset($validated['guest_name'])) {
                $updates['current_guest_name'] = $validated['guest_name'];
            }
        } elseif ($stage === 'bill_requested') {
            $updates['bill_requested_at'] = now();
        } elseif ($stage === 'available') {
            $updates['session_started_at'] = null;
            $updates['bill_requested_at'] = null;
            $updates['current_guest_name'] = null;
            if ($table->activeSession) {
                $table->activeSession->close();
            }
        } elseif ($stage === 'cleaning') {
            $updates['bill_requested_at'] = null;
            $updates['current_guest_name'] = null;
            if ($table->activeSession) {
                $table->activeSession->close();
            }
        }

        $table->update($updates);
        TableUpdated::dispatchSafe($table);

        \App\Services\ActivityLogger::log('update_table_stage', "قام بتغيير مرحلة الطاولة {$table->name} إلى {$stage}");

        return $this->success([
            'message' => 'تم تحديث مرحلة الطاولة بنجاح',
            'table' => new RestaurantTableResource($table->fresh()),
        ]);
    }

    private function authorizeTable(RestaurantTable $table): void
    {
        $restaurant = $this->restaurantContext->current();

        if ($table->restaurant_id !== $restaurant->id) {
            abort(403, 'هذه الطاولة لا تنتمي لمطعمك.');
        }
    }
}
