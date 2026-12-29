<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Api\ApiController;
use App\Http\Middleware\ValidateTableSession;
use App\Http\Resources\CartItemResource;
use App\Models\CartItem;
use App\Models\MenuItem;
use App\Services\CartService;
use Illuminate\Http\Request;

class CartController extends ApiController
{
    public function __construct(
        private readonly CartService $cartService,
    ) {}

    public function index(Request $request)
    {
        $session = ValidateTableSession::sessionFrom($request);
        $summary = $this->cartService->summary($session);

        return response()->json([
            'success' => true,
            'data' => [
                'items' => CartItemResource::collection($summary['items']),
                'subtotal' => $summary['subtotal'],
                'count' => $summary['count'],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'menu_item_id' => ['required', 'integer'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:99'],
            'note' => ['nullable', 'string', 'max:500'],
            'selected_flavor' => ['nullable', 'string', 'max:80'],
            'selections' => ['sometimes', 'array', 'min:1', 'max:30'],
            'selections.*.selected_flavor' => ['required_with:selections', 'string', 'max:80'],
            'selections.*.quantity' => ['required_with:selections', 'integer', 'min:1', 'max:99'],
        ]);

        $session = ValidateTableSession::sessionFrom($request);
        $restaurant = $session->table?->restaurant;

        if (! $restaurant || ! $restaurant->isActive()) {
            return $this->error('عذراً، هذا المطعم غير متاح للطلب حالياً.', 403);
        }

        $restaurantId = $restaurant->id;

        $menuItem = MenuItem::withoutGlobalScopes()
            ->where('restaurant_id', $restaurantId)
            ->find($validated['menu_item_id']);

        if (! $menuItem) {
            return $this->error('الصنف غير موجود في قائمة هذا المطعم.', 404);
        }

        if (! $menuItem->isOrderable()) {
            return $this->error('عذراً، هذا الصنف غير متوفر حالياً.', 422);
        }

        if (! empty($validated['selections'])) {
            $addedItems = $this->cartService->addMultipleFlavors(
                $session,
                $menuItem,
                $validated['selections'],
                $validated['note'] ?? null,
            );

            return $this->success(CartItemResource::collection($addedItems), 201);
        }

        $cartItem = $this->cartService->addItem(
            $session,
            $menuItem,
            $validated['quantity'] ?? 1,
            $validated['note'] ?? null,
            $validated['selected_flavor'] ?? null,
        );

        return $this->success(new CartItemResource($cartItem), 201);
    }

    public function update(Request $request, CartItem $cartItem)
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:99'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $session = ValidateTableSession::sessionFrom($request);

        if ($cartItem->table_session_id !== $session->id) {
            return $this->error('غير مصرح.', 403);
        }

        $updated = $this->cartService->updateItem(
            $cartItem,
            $validated['quantity'],
            $validated['note'] ?? null,
        );

        return $this->success(new CartItemResource($updated));
    }

    public function destroy(Request $request, CartItem $cartItem)
    {
        $session = ValidateTableSession::sessionFrom($request);

        if ($cartItem->table_session_id !== $session->id) {
            return $this->error('غير مصرح.', 403);
        }

        $this->cartService->removeItem($cartItem);

        return response()->json(['success' => true, 'data' => null]);
    }

    public function clear(Request $request)
    {
        $session = ValidateTableSession::sessionFrom($request);
        $this->cartService->clear($session);

        return response()->json(['success' => true, 'data' => null]);
    }
}
