<?php

namespace App\Http\Requests;

use App\Enums\ErpAbility;
use Illuminate\Foundation\Http\FormRequest;

/**
 * حفظ مسودة طلب ممسوح — قواعد أرخى من التأكيد.
 *
 * المسودة شغل نص خلصان: التاجر ممكن يكون لسه ما اتطابقش، وسطر أو
 * اتنين ممكن يكونوا لسه من غير صنف. الهدف إن المستخدم يسيب الشاشة
 * ويرجع من غير ما يضيع اللي راجعه.
 *
 * **التأكيد** هو اللي بيشدّ القواعد — `StorePreparationOrderRequest`
 * بيطلب تاجر وبنود كاملة، وساعتها بس بيتفحص المتاح وبيتحجز.
 *
 * ومفيش أي حقل سعر هنا كمان: الطلب ده بيروح للمخزن.
 */
class StorePreparationOrderDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->allows(ErpAbility::ManagePreparationOrders) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // التاجر اختياري — المسح ممكن ما يكونش طابقه
            'customer_id' => ['nullable', 'exists:customers,id'],
            'warehouse_id' => ['required', 'exists:warehouses,id'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            // وسطر من غير صنف بيعدّي — بيتحفظ في القراءة ومابيتكتبش بند
            'items' => ['present', 'array'],
            'items.*.product_id' => ['nullable', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'warehouse_id.required' => 'اختار المخزن.',
            'date.before_or_equal' => 'التاريخ ماينفعش يكون في المستقبل.',
            'items.*.quantity.gt' => 'الكمية لازم تكون أكبر من صفر.',
        ];
    }
}
