<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\TableSession;
use App\Services\RestaurantContext;
use App\Support\MoneyCalculator;
use Illuminate\View\View;

class TableSessionInvoiceController extends Controller
{
    public function __construct(private readonly RestaurantContext $restaurantContext) {}

    public function __invoke(TableSession $session): View
    {
        $restaurant = $this->restaurantContext->current();
        $session->load(['table', 'orders.items']);

        abort_unless(
            $restaurant->isMiniCoffee()
            && (int) $session->table?->restaurant_id === (int) $restaurant->id
            && $session->closed_at !== null,
            404
        );

        $orders = $session->orders
            ->reject(fn ($order) => $order->status->value === 'cancelled')
            ->sortBy('id')
            ->values();
        $ordersTotal = MoneyCalculator::add(...$orders->map(fn ($order) => (string) $order->total)->all());
        $ordersPaid = MoneyCalculator::add(...$orders->filter(fn ($order) => $order->paid_at !== null)->map(fn ($order) => (string) $order->total)->all());
        $feesPaid = $session->settled_at ? (string) $session->session_fee_total : '0.00';
        $amountDueParts = $orders->filter(fn ($order) => $order->paid_at === null)->map(fn ($order) => (string) $order->total)->all();
        $amountDueParts[] = $session->settled_at ? '0.00' : (string) $session->session_fee_total;
        $amountDue = MoneyCalculator::add(...$amountDueParts);
        $grandTotal = MoneyCalculator::add($ordersTotal, (string) $session->session_fee_total);
        $amountPaid = MoneyCalculator::add($ordersPaid, $feesPaid);

        return view('admin.orders.session-invoice', compact(
            'restaurant', 'session', 'orders', 'grandTotal', 'amountPaid', 'amountDue'
        ));
    }
}
