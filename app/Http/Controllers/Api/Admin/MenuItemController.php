<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\MenuItemResource;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Services\MenuImageOptimizer;
use App\Services\RestaurantContext;
use App\Http\Requests\StoreMenuItemRequest;
use App\Http\Requests\UpdateMenuItemRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MenuItemController extends ApiController
{
    public function __construct(
        private readonly RestaurantContext $restaurantContext,
    ) {}

    public function index(Request $request)
    {
        $restaurant = $this->restaurantContext->current();

        $query = MenuItem::query()
            
            ->with('category')
            ->orderBy('sort_order');

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        return $this->success(MenuItemResource::collection($query->get()));
    }

    public function store(StoreMenuItemRequest $request)
    {
        $restaurant = $this->restaurantContext->current();
        $validated = $request->validated();

        $category = MenuCategory::query()->findOrFail($validated['category_id']);

        if ($category->restaurant_id !== $restaurant->id) {
            abort(422);
        }

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = app(MenuImageOptimizer::class)->store($request->file('image'));
        }

        $item = MenuItem::query()->create([
            ...$validated,
            'image' => $imagePath,
            'restaurant_id' => $restaurant->id,
        ]);

        \App\Services\ActivityLogger::log('create_item', "قام بإضافة صنف جديد للمنيو: {$item->name}");

        return $this->success(new MenuItemResource($item), 201);
    }

    public function update(UpdateMenuItemRequest $request, MenuItem $item)
    {
        $this->authorizeItem($item);
        $validated = $request->validated();
        $oldImagePath = null;

        if (isset($validated['category_id'])) {
            $category = MenuCategory::query()->findOrFail($validated['category_id']);
            if ((int) $category->restaurant_id !== (int) $this->restaurantContext->current()->id) {
                abort(422, 'التصنيف المحدد لا ينتمي لهذا المطعم.');
            }
        }

        if ($request->hasFile('image')) {
            $newImagePath = app(MenuImageOptimizer::class)->store($request->file('image'));
            if ($item->image) {
                // Safely remove the prefix without stripping characters inside the directory name
                $oldImagePath = preg_replace('~^/storage/~', '', $item->image);
            }
            $validated['image'] = $newImagePath;
        }

        if ($request->exists('price') && ! $request->exists('compare_at_price') && $item->compare_at_price !== null) {
            if ((float) $validated['price'] >= (float) $item->compare_at_price) {
                $validated['compare_at_price'] = null;
            }
        }

        $item->update($validated);

        if (is_string($oldImagePath) && $oldImagePath !== '') {
            Storage::disk('public')->delete($oldImagePath);
        }

        \App\Services\ActivityLogger::log('update_item', "قام بتعديل بيانات الصنف: {$item->name}");

        return $this->success(new MenuItemResource($item->fresh()));
    }

    public function destroy(MenuItem $item)
    {
        $this->authorizeItem($item);
        $itemName = $item->name;
        
        if ($item->image) {
            // Safely remove the prefix without stripping characters inside the directory name
            $oldPath = preg_replace('~^/storage/~', '', $item->image);
            Storage::disk('public')->delete($oldPath);
        }

        $item->delete();

        \App\Services\ActivityLogger::log('delete_item', "قام بحذف الصنف: {$itemName}");

        return response()->json(['success' => true, 'data' => null]);
    }

    private function authorizeItem(MenuItem $item): void
    {
        if ((int) $item->restaurant_id !== (int) $this->restaurantContext->current()->id) {
            abort(404);
        }
    }
}
