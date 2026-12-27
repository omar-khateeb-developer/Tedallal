<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PromoCode;
use App\Services\QrCodeService;
use App\Services\RestaurantContext;
use Illuminate\Support\Str;
use Illuminate\View\View;

class OrderPrintController extends Controller
{
    public function __construct(
        private readonly RestaurantContext $restaurantContext,
        private readonly QrCodeService $qrCodeService,
    ) {}

    public function __invoke(Order $order): View
    {
        $restaurant = $this->restaurantContext->current();

        // Ensure the order belongs to the current restaurant
        if ($order->restaurant_id !== $restaurant->id) {
            abort(404);
        }

        $order->load(['items', 'table', 'wheelToken', 'promoCode']);

        $wheelQrBase64 = null;
        $wheelUrl = null;

        $miniCoffeeAllowsInvoiceQr = ! $restaurant->isMiniCoffee()
            || in_array($restaurant->miniCoffeeWheelAccessMethod(), ['invoice_qr', 'both'], true);

        // Generate a lucky wheel QR only when the restaurant's access settings allow it.
        $eligibleForWheel = $restaurant->hasOffersFeature()
            && $miniCoffeeAllowsInvoiceQr
            && $order->status !== \App\Enums\OrderStatus::Cancelled
            && (float) $order->total > 0
            && ! ($order->promoCode && $order->promoCode->source === 'wheel');

        if ($eligibleForWheel) {
            $wheelToken = $order->wheelToken;
            if (!$wheelToken) {
                $wheelToken = $order->wheelToken()->create([
                    'restaurant_id' => $restaurant->id,
                    'token' => Str::random(16),
                    'expires_at' => now()->addDays(14),
                ]);
            }

            $wheelUrl = url("/wheel/{$wheelToken->token}");
            $wheelQrBase64 = $this->qrCodeService->generateBase64ForUrl($wheelUrl, 180);
        }

        return view('admin.orders.print-invoice', [
            'restaurant' => $restaurant,
            'order' => $order,
            'wheelQrBase64' => $wheelQrBase64,
            'wheelUrl' => $wheelUrl,
        ]);
    }
}
