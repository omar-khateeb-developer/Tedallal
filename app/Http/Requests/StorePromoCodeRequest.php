<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePromoCodeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $restaurantId = auth()->user()->restaurant_id;
        return [
            'code' => 'nullable|string|max:50|unique:promo_codes,code,NULL,id,restaurant_id,' . $restaurantId,
            'discount_type' => 'required|in:percentage,fixed',
            'discount_value' => 'required|numeric|min:0',
            'min_order_value' => 'nullable|numeric|min:0',
            'max_discount_amount' => 'nullable|numeric|min:0',
            'is_active' => 'boolean',
            'expires_at' => 'nullable|date',
        ];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator) {
            $type = $this->input('discount_type');
            $value = (float) $this->input('discount_value', 0);

            if ($type === 'percentage' && $value > 100) {
                $validator->errors()->add('discount_value', 'نسبة الخصم المئوية يجب ألا تتجاوز 100%.');
            }

            if ($type === 'fixed' && $this->exists('min_order_value') && $this->input('min_order_value') !== null && $this->input('min_order_value') !== '') {
                $minOrder = (float) $this->input('min_order_value');
                $minRequired = round($value * 2, 2);
                if ($minOrder < $minRequired) {
                    $validator->errors()->add(
                        'min_order_value',
                        "لحماية المطعم من الفواتير الصفرية، الحد الأدنى للطلب عند الخصم الثابت يجب أن يكون {$minRequired} على الأقل (ضعفي قيمة الخصم) أو اتركه فارغاً للتطبيق التلقائي (3x)."
                    );
                }
            }
        });
    }
}
