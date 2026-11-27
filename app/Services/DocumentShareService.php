<?php

namespace App\Services;

use App\Models\CompanyProfile;
use App\Models\DocumentLink;
use App\Models\Invoice;
use App\Models\PreparationOrder;
use App\Support\Bidi;
use Illuminate\Database\Eloquent\Model;

/**
 * نص رسالة الواتساب والرابط القصير اللي جواها.
 *
 * مكان واحد بيبني الرسالة: الواجهة بتعرضها قبل الإرسال، والإرسال
 * المباشر بالـ API بيبعتها. لو كل واحد بناها لوحده، التاجر كان
 * هياخد رسالتين مختلفتين حسب الزرار اللي اتضغط.
 *
 * كل رقم فاتورة وتاريخ ومبلغ بيتلفّ بعلامات عزل يونيكود — من غيرها
 * `S-2026-00001` بيتعرض `2026-00001-S` في واتساب. تفاصيل السبب في
 * `App\Support\Bidi`.
 */
class DocumentShareService
{
    public function __construct(private readonly AccountSummaryService $summaries) {}

    /**
     * نص الرسالة.
     *
     *     *شركة كذا*
     *     فاتورة رقم: S-2026-00001
     *     التاريخ: 2026-11-19
     *     قيمة الفاتورة: 6,840 ج.م
     *     الرصيد السابق: 1,200 ج.م
     *     *إجمالي المستحق: 8,040 ج.م*
     *
     *     لتحميل الفاتورة: https://…/i/ab12cd34ef
     */
    public function message(Model $document): string
    {
        $lines = $document instanceof PreparationOrder
            ? $this->orderLines($document)
            : $this->invoiceLines($document);

        return implode("\n", [
            // النجمة بتبقى **عريض** في واتساب
            '*'.CompanyProfile::current()->name.'*',
            ...$lines,
            '',
            'لتحميل '.$this->noun($document).': '.$this->shortUrl($document),
        ]);
    }

    /** الرابط القصير — `/i/{token}`، أسبوع */
    public function shortUrl(Model $document): string
    {
        return url('/i/'.DocumentLink::for($document)->token);
    }

    /**
     * @return list<string>
     */
    private function invoiceLines(Invoice $invoice): array
    {
        $currency = $this->currencyLabel($invoice->currency);

        $lines = [
            $this->noun($invoice).' رقم: '.Bidi::isolate($invoice->number),
            'التاريخ: '.Bidi::isolate($invoice->date->toDateString()),
            $this->valueLabel($invoice).': '.Bidi::money((float) $invoice->total, $currency),
        ];

        $summary = $this->summaries->forInvoice($invoice);

        if ($summary === null) {
            return $lines;
        }

        $lines[] = 'الرصيد السابق: '.$this->signed($summary['previous'], $currency);

        if ($summary['paid'] > 0) {
            $lines[] = 'المدفوع: '.Bidi::money($summary['paid'], $currency);
        }

        // المستحق عريض — ده الرقم اللي التاجر بيدوّر عليه
        $lines[] = '*'.$this->dueLabel($invoice).': '.$this->signed($summary['due'], $currency).'*';

        return $lines;
    }

    /**
     * طلب التحضير مفيهوش أسعار — ولا في الرسالة.
     *
     * @return list<string>
     */
    private function orderLines(PreparationOrder $order): array
    {
        $items = $order->items->map(function ($item): string {
            $quantity = rtrim(rtrim(number_format((float) ($item->prepared_quantity ?? $item->quantity), 3), '0'), '.');

            return '• '.($item->product?->name ?? '—').' — '.Bidi::isolate($quantity.' '.($item->product?->unit ?? ''));
        })->all();

        return [
            'طلب تحضير رقم: '.Bidi::isolate($order->number),
            'التاريخ: '.Bidi::isolate($order->date->toDateString()),
            'التاجر: '.($order->customer?->name ?? '—'),
            '',
            ...$items,
        ];
    }

    /**
     * الرصيد السالب لصالح التاجر — والرسالة لازم تقولها بالكلام.
     *
     * رقم بسالب قدامه بيتقرا على إنه غلط مطبعي. «١٢٠٠ لصالحك» بتتفهم
     * من غير شرح.
     */
    private function signed(float $amount, string $currency): string
    {
        return $amount < 0
            ? Bidi::money(abs($amount), $currency).' لصالح العميل'
            : Bidi::money($amount, $currency);
    }

    private function noun(Model $document): string
    {
        if ($document instanceof PreparationOrder) {
            return 'طلب التحضير';
        }

        return match ($document->type) {
            Invoice::TYPE_PURCHASE => 'فاتورة الشراء',
            Invoice::TYPE_SALE_RETURN => 'مرتجع المبيعات',
            Invoice::TYPE_PURCHASE_RETURN => 'مرتجع المشتريات',
            default => 'الفاتورة',
        };
    }

    private function valueLabel(Invoice $invoice): string
    {
        return $invoice->isReturn() ? 'قيمة المرتجع' : 'قيمة الفاتورة';
    }

    private function dueLabel(Invoice $invoice): string
    {
        return $invoice->isReturn() ? 'الرصيد بعد المرتجع' : 'إجمالي المستحق';
    }

    /** رمز العملة بالعربي — الجنيه هو الغالب فمختصره معروف */
    private function currencyLabel(string $currency): string
    {
        return match ($currency) {
            'EGP' => 'ج.م',
            'USD' => '$',
            'EUR' => '€',
            'TRY' => '₺',
            default => $currency,
        };
    }
}
