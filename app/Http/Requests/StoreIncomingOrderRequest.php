<?php

namespace App\Http\Requests;

use App\Enums\ErpAbility;
use App\Models\IncomingOrder;
use App\Services\AttachmentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * رفع ورقة طلب واردة.
 *
 * **التاجر اختياري عن قصد.** الصورة بتوصل من رقم محدش سجّله، والمندوب
 * اللي بيرفعها ساعات مايعرفش هي من مين — وإجباره يختار تاجر معناه إنه
 * هيختار أي حد عشان الفورم يعدّي، والبيانات الغلط أوحش من الناقصة.
 *
 * الصورة هي الحاجة الوحيدة الإجبارية: ورقة من غير صورة مش ورقة.
 */
class StoreIncomingOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->allows(ErpAbility::ManageIncomingOrders) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_id' => ['nullable', 'exists:customers,id'],
            'note' => ['nullable', 'string', 'max:1000'],
            'priority' => ['nullable', Rule::in([
                IncomingOrder::PRIORITY_NORMAL,
                IncomingOrder::PRIORITY_URGENT,
            ])],
            'images' => ['required', 'array', 'min:1', 'max:10'],
            'images.*' => [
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
            'images.required' => 'لازم ترفع صورة واحدة على الأقل للطلب.',
            'images.min' => 'لازم ترفع صورة واحدة على الأقل للطلب.',
            'images.max' => 'أقصى حاجة عشر صور في الطلب الواحد.',
            'images.*.mimes' => 'الملف لازم يكون صورة (jpg أو png أو webp) أو PDF.',
            'images.*.max' => 'حجم الملف الواحد ما يعدّيش ٨ ميجا.',
        ];
    }
}
