<?php

namespace App\Http\Requests;

use App\Enums\ErpAbility;

/**
 * تعديل فاتورة شراء مؤكّدة — نفس قواعد الإنشاء وزيادة سبب التعديل.
 */
class UpdatePurchaseInvoiceRequest extends StorePurchaseInvoiceRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(ErpAbility::EditConfirmedInvoice->value) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'reason.required' => 'اكتب سبب التعديل — بيتسجّل على الفاتورة وبيتشاف في السجل.',
            'reason.min' => 'سبب التعديل قصير أوي — اكتب جملة تفهّم اللي هيقراها.',
        ];
    }
}
