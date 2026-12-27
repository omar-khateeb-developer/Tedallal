<?php

namespace App\Http\Requests;

use App\Models\MenuItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMenuItemRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('flavors')) {
            $this->merge([
                'flavors' => MenuItem::sanitizeFlavors($this->input('flavors')),
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $restaurantId = $this->user()?->restaurant_id;

        return [
            'category_id' => [
                'required',
                Rule::exists('menu_categories', 'id')->where(fn ($q) => $q->where('restaurant_id', $restaurantId)),
            ],
            'name' => ['required', 'string', 'max:150'],
            'external_sku' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'flavors' => ['nullable', 'array', 'max:30'],
            'flavors.*' => ['required', 'string', 'max:80'],
            'price' => ['required', 'numeric', 'min:0'],
            'compare_at_price' => ['nullable', 'numeric', 'min:0', 'gt:price'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:10240', 'dimensions:max_width=5000,max_height=5000'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_available' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'compare_at_price.gt' => 'السعر قبل الخصم (المشطوب) يجب أن يكون أكبر من السعر الحالي.',
        ];
    }
}
