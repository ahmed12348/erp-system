<?php

namespace App\Services;

use App\Models\CompanyProfile;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;

/**
 * ملخّص حساب الطرف **وقت الفاتورة دي بالظبط**.
 *
 *     الرصيد السابق   — رصيده قبل الفاتورة
 *     قيمة الفاتورة
 *     المدفوع عند الفاتورة
 *     إجمالي المستحق  — رصيده بعد الفاتورة ودفعتها
 *
 * ده السؤال اللي التاجر بيسأله وهو ماسك الورقة: «أنا عليّا كام
 * دلوقتي؟». من غير الأرقام دي بيضطر يطلب كشف حساب منفصل كل مرة.
 *
 * **بيتحسب من الدفتر، مش من عمود محفوظ.** يعني إعادة طباعة فاتورة
 * قديمة بتطلع بنفس أرقامها حتى لو التاجر دفع بعدها عشر دفعات: الحساب
 * بياخد الحركة اللي **قبل** الفاتورة دي في ترتيب (التاريخ، ثم الرقم)
 * وبس. عمود محفوظ كان هيبقى أسرع، بس كان هيتعتّق — والفاتورة
 * المطبوعة بتعيش سنين في دوسيه التاجر.
 *
 * الترتيب بالتاريخ **ثم المعرّف** مقصود: فاتورتين في نفس اليوم محتاجين
 * ترتيب ثابت، وإلا الرصيد السابق بتاع التانية بيتغيّر من طبعة لطبعة.
 */
class AccountSummaryService
{
    /**
     * @return array{
     *     previous: float, value: float, paid: float, due: float,
     *     currency: string, party: string, isReturn: bool
     * }|null
     */
    public function forInvoice(Invoice $invoice): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $party = $invoice->customer ?? $invoice->supplier;

        if ($party === null) {
            // مرتجع من غير فاتورة ومن غير طرف — مفيش حساب يتلخّص
            return null;
        }

        $previous = $this->balanceBefore($invoice);

        /*
         * علامة المبلغ حسب نوع المستند: البيع والشراء بيزوّدوا
         * المستحق، والمرتجع بيقلّله. اللي بيتعرض هو القيمة المطلقة
         * مع العنوان المناسب — «قيمة المرتجع» مش «سالب قيمة الفاتورة».
         */
        $value = (float) $invoice->total;
        $signed = $invoice->isReturn() ? -$value : $value;

        $paid = $this->paidOn($invoice);

        return [
            'previous' => round($previous, 2),
            'value' => round($value, 2),
            'paid' => round($paid, 2),
            'due' => round($previous + $signed - $paid, 2),
            'currency' => $invoice->currency,
            'party' => $party->name,
            'isReturn' => $invoice->isReturn(),
        ];
    }

    /** الإعداد في «بيانات الشركة» — مفتوح افتراضيًا */
    public function enabled(): bool
    {
        return CompanyProfile::current()->showsBalance();
    }

    /**
     * الرصيد قبل الفاتورة دي.
     *
     * الرصيد الافتتاحي، زائد المستندات الأقدم، ناقص الدفعات الأقدم.
     *
     * **الأقدم** معناها حاجتين مختلفتين للجدولين:
     *
     *  - **المستندات**: تاريخ أقل، أو نفس التاريخ ومعرّف أقل.
     *    فاتورتين في نفس اليوم محتاجين ترتيب ثابت، وإلا الرصيد
     *    السابق بتاع التانية بيتغيّر من طبعة لطبعة.
     *  - **الدفعات**: تاريخ أقل، أو نفس التاريخ وغير مربوطة بالفاتورة
     *    دي. المعرّفات في الجدولين مالهاش علاقة ببعض، فالمقارنة بيها
     *    مش ترتيب حقيقي. والدفعة المربوطة بالفاتورة دي بتظهر في سطر
     *    «المدفوع عند الفاتورة» — لو عدّيناها هنا كمان كانت هتتخصم
     *    مرتين. أما دفعة نفس اليوم على حساب قديم فهي فلوس اتقبضت
     *    فعلاً قبل ما نكتب الورقة دي.
     */
    private function balanceBefore(Invoice $invoice): float
    {
        $party = $invoice->customer ?? $invoice->supplier;
        $opening = (float) ($party->opening_balance ?? 0);
        $date = $invoice->date->toDateString();

        $documents = $this->partyInvoices($invoice)
            ->where('status', Invoice::STATUS_CONFIRMED)
            ->where(fn (Builder $query) => $query
                ->whereDate('date', '<', $date)
                ->orWhere(fn (Builder $same) => $same
                    ->whereDate('date', '=', $date)
                    ->where('id', '<', $invoice->id)
                )
            )
            ->get(['type', 'total'])
            ->sum(fn (Invoice $row): float => $row->isReturn()
                ? -(float) $row->total
                : (float) $row->total);

        $payments = (float) $this->partyPayments($invoice)
            ->where(fn (Builder $query) => $query
                ->whereDate('date', '<', $date)
                ->orWhere(fn (Builder $same) => $same
                    ->whereDate('date', '=', $date)
                    ->where(fn (Builder $other) => $other
                        ->whereNull('invoice_id')
                        ->orWhere('invoice_id', '!=', $invoice->id)
                    )
                )
            )
            ->sum('amount');

        return $opening + $documents - $payments;
    }

    /** المدفوع المربوط بالفاتورة دي */
    private function paidOn(Invoice $invoice): float
    {
        return (float) $invoice->payments()->sum('amount');
    }

    /** @return Builder<Invoice> */
    private function partyInvoices(Invoice $invoice): Builder
    {
        return $invoice->customer_id !== null
            ? Invoice::query()->where('customer_id', $invoice->customer_id)
                ->whereIn('type', [Invoice::TYPE_SALE, Invoice::TYPE_SALE_RETURN])
            : Invoice::query()->where('supplier_id', $invoice->supplier_id)
                ->whereIn('type', [Invoice::TYPE_PURCHASE, Invoice::TYPE_PURCHASE_RETURN]);
    }

    /** @return Builder<Payment> */
    private function partyPayments(Invoice $invoice): Builder
    {
        return $invoice->customer_id !== null
            ? Payment::query()->where('customer_id', $invoice->customer_id)
            : Payment::query()->where('supplier_id', $invoice->supplier_id);
    }
}
