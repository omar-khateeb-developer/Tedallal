<?php

namespace App\Http\Requests;

use App\Models\PromoCode;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePromoCodeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $restaurantId = auth()->user()->restaurant_id;
        $promoCode = $this->route('promoCode') ?? $this->route('promo_code');
        $promoCodeId = $promoCode instanceof PromoCode ? $promoCode->id : $promoCode;

        return [
            'code' => [
                'sometimes',
                'nullable',
                'string',
                'max:50',
                Rule::unique('promo_codes', 'code')
                    ->where('restaurant_id', $restaurantId)
                    ->ignore($promoCodeId),
            ],
            'discount_type' => 'sometimes|required|in:percentage,fixed',
            'discount_value' => 'sometimes|required|numeric|min:0',
            'min_order_value' => 'nullable|numeric|min:0',
            'max_discount_amount' => 'nullable|numeric|min:0',
            'is_active' => 'sometimes|boolean',
            'expires_at' => 'nullable|date',
        ];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator) {
            $routePromo = $this->route('promoCode') ?? $this->route('promo_code');
            $existing = $routePromo instanceof PromoCode ? $routePromo : PromoCode::withoutGlobalScopes()->find($routePromo);

            $type = $this->input('discount_type', $existing?->discount_type);
            $value = (float) $this->input('discount_value', $existing?->discount_value ?? 0);

            if ($type === 'percentage' && $value > 100) {
                $validator->errors()->add('discount_value', 'نسبة الخصم المئوية يجب ألا تتجاوز 100%.');
            }

            if (
                $type === 'fixed'
                && ($this->exists('min_order_value') || $this->exists('discount_value') || $this->exists('discount_type'))
                && $this->input('min_order_value') !== null
                && $this->input('min_order_value') !== ''
            ) {
                $minOrder = (float) $this->input('min_order_value');
                $minRequired = round($value * 2, 2);
                if ($minOrder > 0 && $minOrder < $minRequired) {
                    $validator->errors()->add(
                        'min_order_value',
                        "لحماية المطعم من الفواتير الصفرية، الحد الأدنى للطلب عند الخصم الثابت يجب أن يكون {$minRequired} على الأقل (ضعفي قيمة الخصم) أو اتركه فارغاً للتطبيق التلقائي (3x)."
                    );
                }
            }
        });
    }
}
