<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;

/**
 * الفاتورة في الشكل اللي قالب الـ PDF بيستهلكه.
 *
 * كل التنسيق (أرقام، عملة، عناوين عربية) بيحصل هنا مرة واحدة، فالقالب
 * بيفضل تخطيط خالص من غير منطق. ده اللي بيخلّي تغيير شكل الورقة مش
 * محتاج يلمس حساب ولا تقريب.
 */
class InvoiceDocumentPresenter
{
    private const SYMBOLS = ['EGP' => 'ج.م', 'USD' => '$', 'EUR' => '€', 'TRY' => '₺'];

    public function __construct(private readonly AccountSummaryService $summaries) {}

    /**
     * @return array{title: string, invoice: array<string, mixed>, summary: array<string, mixed>|null}
     */
    public function present(Invoice $invoice): array
    {
        $invoice->loadMissing([
            'items.product:id,sku,name,unit',
            'customer', 'supplier', 'warehouse:id,name',
            'salesRep:id,name', 'originalInvoice:id,number',
        ]);

        $currency = $invoice->currency;
        $isSupplier = $invoice->supplier_id !== null;
        $party = $invoice->customer ?? $invoice->supplier;

        return [
            'title' => $this->title($invoice),
            'invoice' => [
                'number' => $invoice->number,
                'date' => $invoice->date->toDateString(),
                'dueDate' => $invoice->due_date?->toDateString(),
                'warehouse' => $invoice->warehouse?->name,
                'salesRep' => $invoice->salesRep?->name,
                'original' => $invoice->originalInvoice?->number,
                'currency' => $currency,
                'isReturn' => $invoice->isReturn(),
                'partyLabel' => $isSupplier ? 'المورد' : 'التاجر',
                'party' => [
                    'name' => $party?->name,
                    'phone' => $party?->phone,
                    // المورد مالوش عنوان في الجدول، التاجر عنده
                    'address' => $party?->address ?? $party?->country,
                    'taxNumber' => $party?->tax_number,
                ],
                'items' => $invoice->items->map(fn (InvoiceItem $item): array => [
                    'sku' => $item->product?->sku,
                    'name' => $item->product?->name,
                    'unit' => $item->product?->unit,
                    'quantity' => $this->quantity((float) $item->quantity),
                    'unitPrice' => $this->number((float) $item->unit_price),
                    'discount' => (float) $item->discount > 0
                        ? $this->number((float) $item->discount)
                        : '—',
                    'total' => $this->number((float) $item->total),
                ])->all(),
                'totals' => $this->totals($invoice, $currency),
                'notes' => $invoice->notes,
            ],
            'summary' => $this->summary($invoice, $currency),
        ];
    }

    /**
     * الإجماليات بالترتيب اللي بيتقرا بيه. الأخير بياخد التمييز في
     * القالب، فـ «الإجمالي» لازم يفضل آخر واحد.
     *
     * @return array<string, string>
     */
    private function totals(Invoice $invoice, string $currency): array
    {
        $totals = ['إجمالي البنود' => $this->money((float) $invoice->subtotal, $currency)];

        if ((float) $invoice->discount > 0) {
            $totals['الخصم'] = '− '.$this->money((float) $invoice->discount, $currency);
        }

        // مصاريف الاستيراد على فاتورة الشراء بس، ولما تكون فعلاً موجودة
        foreach ([
            'الشحن' => (float) $invoice->shipping_cost,
            'الجمارك' => (float) $invoice->customs_cost,
            'التخليص' => (float) $invoice->clearance_cost,
        ] as $label => $amount) {
            if ($amount > 0) {
                $totals[$label] = $this->money($amount, $currency);
            }
        }

        if ((float) $invoice->tax > 0) {
            $totals['الضريبة'] = $this->money((float) $invoice->tax, $currency);
        }

        $totals['الإجمالي'] = $this->money((float) $invoice->total, $currency);

        return $totals;
    }

    /**
     * ملخّص الحساب — بيرجع null لو الإعداد مقفول أو مفيش طرف.
     *
     * @return array<string, mixed>|null
     */
    private function summary(Invoice $invoice, string $currency): ?array
    {
        $summary = $this->summaries->forInvoice($invoice);

        if ($summary === null) {
            return null;
        }

        /*
         * القيمة المطلقة في النص، والإشارة بتتقال بالكلام («لصالح
         * التاجر»). رقم بسالب قدامه على ورقة بيتقرا على إنه غلطة طبع.
         */
        return [
            ...$summary,
            'previousText' => $this->money(abs($summary['previous']), $currency),
            'valueText' => $this->money($summary['value'], $currency),
            'paidText' => $this->money($summary['paid'], $currency),
            'dueText' => $this->money(abs($summary['due']), $currency),
        ];
    }

    private function title(Invoice $invoice): string
    {
        return match ($invoice->type) {
            Invoice::TYPE_PURCHASE => 'فاتورة شراء '.$invoice->number,
            Invoice::TYPE_SALE_RETURN => 'مرتجع مبيعات '.$invoice->number,
            Invoice::TYPE_PURCHASE_RETURN => 'مرتجع مشتريات '.$invoice->number,
            default => 'فاتورة بيع '.$invoice->number,
        };
    }

    private function money(float $value, string $currency): string
    {
        return $this->number($value).' '.(self::SYMBOLS[$currency] ?? $currency);
    }

    private function number(float $value): string
    {
        return number_format($value, 2, '.', ',');
    }

    /** الكمية من غير أصفار على الفاضي: «3» مش «3.000» */
    private function quantity(float $value): string
    {
        $formatted = number_format($value, 3, '.', ',');

        return str_contains($formatted, '.')
            ? rtrim(rtrim($formatted, '0'), '.')
            : $formatted;
    }
}
