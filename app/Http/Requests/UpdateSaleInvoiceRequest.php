<?php

namespace App\Http\Requests;

use App\Enums\ErpAbility;

/**
 * تعديل فاتورة بيع مؤكّدة.
 *
 * نفس قواعد الإنشاء بالظبط — الفورم واحد — وزيادة **سبب التعديل**.
 * السبب مش شكليات: ده اللي بيخلّي سطر في سجل النشاط يتقرا بعد شهور،
 * وهو أول حاجة بتتسأل لما حد يلاقي إجمالي اتغيّر.
 */
class UpdateSaleInvoiceRequest extends StoreSaleInvoiceRequest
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
