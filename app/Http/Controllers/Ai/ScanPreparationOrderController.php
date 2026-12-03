<?php

namespace App\Http\Controllers\Ai;

use App\Exceptions\AiUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ScanPreparationOrderRequest;
use App\Services\AttachmentService;
use App\Services\PreparationOrderScanService;
use App\Services\PreparationOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * «مسح طلب» — بيقرا صورة ورقة الطلب ويعمل **مسودة**.
 *
 * المسودة طلب بحالة `draft`: **مابتحجزش** ولا كرتونة. المستخدم
 * بيتحوّل على صفحتها، يراجع اللي اتقرا ويصحّح المطابقات، وبعدين يضغط
 * «تأكيد الطلب» — وساعتها بس بيتفحص المتاح وبيتحجز.
 *
 * الصورة بتتعلّق على المسودة على طول عشان تفضل جنب الفورم وهو بيراجع.
 */
class ScanPreparationOrderController extends Controller
{
    public function __construct(
        private readonly PreparationOrderScanService $scanner,
        private readonly PreparationOrderService $orders,
        private readonly AttachmentService $attachments,
    ) {}

    public function __invoke(ScanPreparationOrderRequest $request): JsonResponse
    {
        try {
            $scan = $this->scanner->scan($request->file('file'));
        } catch (AiUnavailableException $e) {
            return response()->json([
                'message' => $e->arabicMessage,
                'reason' => $e->reason,
            ], 503);
        }

        try {
            $draft = $this->orders->createDraft($scan, $request->user());
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first(),
                'reason' => 'invalid',
            ], 422);
        }

        $this->attachments->store(
            $draft,
            $request->file('file'),
            $request->user(),
            'صورة طلب التحضير الممسوح',
        );

        return response()->json([
            'draftId' => $draft->id,
            'redirect' => route('preparation-orders.drafts.show', $draft),
        ]);
    }
}
