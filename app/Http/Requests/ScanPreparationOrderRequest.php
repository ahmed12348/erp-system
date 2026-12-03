<?php

namespace App\Http\Requests;

use App\Enums\ErpAbility;
use App\Services\AttachmentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ScanPreparationOrderRequest extends FormRequest
{
    /**
     * نفس صلاحية فتح طلب التحضير بالإيد.
     *
     * المسح طريقة تانية لنفس الحاجة — مش باب جانبي: اللي مش بيفتح
     * طلبات مالوش يعمل مسودة طلب كمان.
     */
    public function authorize(): bool
    {
        return $this->user() !== null
            && Gate::allows(ErpAbility::ManagePreparationOrders->value);
    }

    /**
     * نفس قيود المرفقات بالظبط — الملف ده هو اللي هيتعلّق على المسودة.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                'mimes:'.implode(',', AttachmentService::ALLOWED_MIMES),
                'max:'.AttachmentService::MAX_SIZE_KB,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'اختار صورة الطلب الأول.',
            'file.mimes' => 'الملف لازم يكون صورة (JPG أو PNG أو WEBP) أو PDF.',
            'file.max' => 'الملف لازم يكون أقل من 8 ميجا.',
        ];
    }
}
