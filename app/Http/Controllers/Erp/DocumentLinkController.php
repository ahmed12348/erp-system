<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\DocumentLink;
use App\Models\Invoice;
use App\Models\PreparationOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\URL;

/**
 * `/i/{token}` — الرابط القصير اللي بيروح في رسالة الواتساب.
 *
 * بيحوّل على الرابط الموقّع بتاع الـ PDF. التحويل مش الخدمة المباشرة
 * عشان منطق الـ PDF يفضل في مكان واحد — ولو اتغيّر، الروابط القديمة
 * بتمشي على الجديد لوحدها.
 */
class DocumentLinkController extends Controller
{
    public function show(string $token): RedirectResponse
    {
        $link = DocumentLink::query()
            ->alive()
            ->where('token', $token)
            ->first();

        /*
         * 404 مش 410 للرابط المنتهي: اللي بيفتح الرابط تاجر مش مبرمج،
         * و«الصفحة مش موجودة» أوضح له من «الصفحة راحت». والأهم إن
         * التوكن الغلط والتوكن المنتهي بيدّوا نفس الرد — فمحدش يقدر
         * يفرّق بين توكن اتخترع وتوكن حقيقي خلص.
         */
        abort_if($link === null, 404);

        $document = $link->document;

        abort_if($document === null, 404);

        // عدّاد بسيط: «بعتهالك» بتبقى إجابة أوضح لما نعرف اتفتحت ولا لأ
        $link->forceFill([
            'hits' => $link->hits + 1,
            'last_seen_at' => now(),
        ])->save();

        return redirect()->away($this->target($document, $link));
    }

    private function target(object $document, DocumentLink $link): string
    {
        /*
         * الرابط الموقّع بينتهي مع الرابط القصير بالظبط — مش بعده.
         * لو إداه أسبوع جديد من ساعة الفتح، التاجر اللي فتح الرابط في
         * آخر يوم كان هياخد أسبوع زيادة من غير ما حد يقصد.
         */
        $expiry = $link->expires_at;

        if ($document instanceof PreparationOrder) {
            return URL::temporarySignedRoute(
                'preparation-orders.pdf',
                $expiry,
                ['preparationOrder' => $document->id],
            );
        }

        if ($document instanceof Invoice) {
            return URL::temporarySignedRoute(
                'invoices.pdf',
                $expiry,
                ['invoice' => $document->id],
            );
        }

        abort(404);
    }
}
