<?php

namespace App\Http\Requests;

use App\Enums\ErpAbility;
use Illuminate\Foundation\Http\FormRequest;

/**
 * إلغاء فاتورة مؤكّدة — المدير لوحده، وبسبب مكتوب.
 */
class CancelInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(ErpAbility::CancelInvoice->value) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'اكتب سبب الإلغاء — بيتسجّل على الفاتورة وبيتشاف في السجل.',
            'reason.min' => 'سبب الإلغاء قصير أوي — اكتب جملة تفهّم اللي هيقراها.',
        ];
    }
}
