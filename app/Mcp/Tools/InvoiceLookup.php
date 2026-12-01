<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Services\CustomerService;
use App\Services\PaymentService;
use App\Services\SupplierService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[Title('تفاصيل فاتورة')]
#[Description('تفاصيل فاتورة كاملة: الطرف، التاريخ، البنود، الإجماليات والضريبة، الدفعات والمتبقي، رصيد الطرف قبل الفاتورة وبعدها، وحالة الفاتورة الإلكترونية. بتشتغل برقم الفاتورة، ولو مابعتّش رقم بترجّع آخر فاتورة من النوع المطلوب.')]
class InvoiceLookup extends Tool
{
    use FormatsErpData;

    private const TYPES = [
        Invoice::TYPE_SALE => 'فاتورة بيع',
        Invoice::TYPE_PURCHASE => 'فاتورة شراء',
        Invoice::TYPE_SALE_RETURN => 'مرتجع بيع',
        Invoice::TYPE_PURCHASE_RETURN => 'مرتجع شراء',
    ];

    private const PLURALS = [
        Invoice::TYPE_SALE => 'فواتير بيع',
        Invoice::TYPE_PURCHASE => 'فواتير شراء',
        Invoice::TYPE_SALE_RETURN => 'مرتجعات بيع',
        Invoice::TYPE_PURCHASE_RETURN => 'مرتجعات شراء',
    ];

    private const ETA = [
        Invoice::ETA_PENDING => 'في الانتظار',
        Invoice::ETA_SENT => 'مُرسلة',
        Invoice::ETA_SUBMITTED => 'مُقدّمة',
        Invoice::ETA_VALID => 'مقبولة',
        Invoice::ETA_REJECTED => 'مرفوضة',
    ];

    public function __construct(
        private readonly CustomerService $customers,
        private readonly SupplierService $suppliers,
    ) {}

    public function handle(Request $request): Response
    {
        $number = trim((string) $request->get('number'));

        $invoice = $number === ''
            ? $this->latest($this->typeOf($request->get('type')))
            : $this->byNumber($number);

        if (! $invoice) {
            return $number === ''
                ? Response::text('لسه مفيش '.self::PLURALS[$this->typeOf($request->get('type'))].' في السيستم.')
                : Response::text("مفيش فاتورة برقم «{$number}».");
        }

        $currency = $invoice->currency;

        $header = [
            (self::TYPES[$invoice->type] ?? $invoice->type).' رقم '.$invoice->number,
            'التاريخ: '.$invoice->date->toDateString()
                .($invoice->due_date ? ' · الاستحقاق: '.$invoice->due_date->toDateString() : ''),
            'الطرف: '.($invoice->customer?->name ?? $invoice->supplier?->name ?? '—'),
            'المخزن: '.($invoice->warehouse?->name ?? '—'),
            'الحالة: '.$invoice->status,
        ];

        if ($currency !== 'EGP') {
            $header[] = 'العملة: '.$currency.' · سعر الصرف: '.(float) $invoice->exchange_rate
                .' · الإجمالي بالجنيه: '.$this->money((float) $invoice->total * (float) $invoice->exchange_rate);
        }

        if ($invoice->type === Invoice::TYPE_SALE) {
            $header[] = 'الفاتورة الإلكترونية: '
                .($invoice->eta_status ? (self::ETA[$invoice->eta_status] ?? $invoice->eta_status) : 'ماتبعتتش')
                .($invoice->eta_uuid ? ' · UUID: '.$invoice->eta_uuid : '');
        }

        $rows = $invoice->items->map(fn (InvoiceItem $item) => [
            $item->product?->sku ?? '—',
            $item->product?->name ?? '—',
            $this->quantity($item->quantity, $item->product?->unit),
            $this->money($item->unit_price, $currency),
            $this->money($item->total, $currency),
        ])->all();

        $totals = [
            'الصافي: '.$this->money($invoice->subtotal, $currency),
            'الخصم: '.$this->money($invoice->discount, $currency),
            'الضريبة: '.$this->money($invoice->tax, $currency),
            'الإجمالي: '.$this->money($invoice->total, $currency),
            'المدفوع: '.$this->money($invoice->paid, $currency),
            'المتبقي: '.$this->money($invoice->remaining, $currency),
        ];

        if ($invoice->type === Invoice::TYPE_PURCHASE) {
            $landed = (float) $invoice->shipping_cost + (float) $invoice->customs_cost + (float) $invoice->clearance_cost;
            $totals[] = 'مصاريف الاستيراد (شحن + جمارك + تخليص): '.$this->money($landed);
        }

        return Response::text(
            implode("\n", $header)."\n\n"
            .$this->table(['الكود', 'الصنف', 'الكمية', 'السعر', 'الإجمالي'], $rows)."\n\n"
            .implode(' · ', $totals)."\n\n"
            .$this->paymentsOf($invoice)."\n\n"
            .$this->balanceAround($invoice)
        );
    }

    /** آخر فاتورة من نوع — «هاتلي آخر فاتورة بيع اتعملت» */
    private function latest(string $type): ?Invoice
    {
        return $this->withDetails(Invoice::query()->where('type', $type))
            ->latest('date')
            ->latest('id')
            ->first();
    }

    private function byNumber(string $number): ?Invoice
    {
        return $this->withDetails(Invoice::query())
            ->where('number', $number)
            ->orWhere('number', 'like', '%'.$number.'%')
            ->first();
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private function withDetails(Builder $query): Builder
    {
        return $query->with([
            'items.product:id,sku,name,unit',
            'customer:id,name,city',
            'supplier:id,name,country,currency',
            'warehouse:id,name',
            'payments',
        ]);
    }

    /** دفعات الفاتورة — السؤال اللي بييجي ورا «المتبقي كام؟» على طول */
    private function paymentsOf(Invoice $invoice): string
    {
        if ($invoice->payments->isEmpty()) {
            return 'الدفعات: لسه مفيش ولا دفعة على الفاتورة دي.';
        }

        return "الدفعات:\n".$this->table(
            ['التاريخ', 'المبلغ', 'الطريقة', 'المرجع'],
            $invoice->payments
                ->sortBy('date')
                ->map(fn (Payment $payment): array => [
                    $payment->date->toDateString(),
                    $this->money($payment->amount, $payment->currency),
                    PaymentService::METHOD_LABELS[$payment->method] ?? $payment->method,
                    $payment->reference ?? '—',
                ])->values()->all(),
        );
    }

    /**
     * رصيد الطرف قبل الفاتورة وبعدها.
     *
     * الرقم ده هو اللي بيخلّي الفاتورة مستند مش ورقة: «التاجر كان عليه
     * كام قبلها وبقى عليه كام بعدها». بيتاخد من كشف الحساب نفسه عشان
     * يطابق الشاشة بالظبط — مش بيتحسب هنا من جديد.
     *
     * المسودة والملغية مش في الكشف أصلاً، وده مقصود: ما أثّرتش في أي
     * رصيد لحد ما تتأكّد.
     */
    private function balanceAround(Invoice $invoice): string
    {
        $customer = $invoice->customer;
        $supplier = $invoice->supplier;

        if (! $customer && ! $supplier) {
            return 'رصيد الطرف: الفاتورة دي مش مربوطة بطرف.';
        }

        if ($invoice->status !== Invoice::STATUS_CONFIRMED) {
            return 'رصيد الطرف: الفاتورة لسه '
                .($invoice->isDraft() ? 'مسودة' : 'ملغية')
                .'، فما أثّرتش في رصيد حد.';
        }

        $statement = $customer
            ? $this->customers->statement($customer)
            : $this->suppliers->statement($supplier);

        // المفتاح النوع مع الرقم: سطور السندات في الكشف ليها مدى أرقام تاني
        $row = collect($statement['rows'])->first(
            fn (array $row): bool => $row['kind'] === $invoice->type && $row['id'] === $invoice->id,
        );

        if ($row === null) {
            return 'رصيد الطرف: مش في كشف الحساب.';
        }

        // الفاتورة بتزوّد مديونية التاجر (مدين) ومستحق المورد (دائن)
        $movement = $customer
            ? $row['debit'] - $row['credit']
            : $row['credit'] - $row['debit'];

        $after = (float) $row['balance'];
        $currency = $customer ? 'EGP' : $supplier->currency;

        $label = $customer
            ? 'رصيد التاجر '.$customer->name
            : 'المستحق للمورد '.$supplier->name;

        return $label.': قبل الفاتورة '.$this->money($after - $movement, $currency)
            .' · بعدها '.$this->money($after, $currency);
    }

    /** النوع المطلوب لما مفيش رقم — والافتراضي البيع */
    private function typeOf(mixed $type): string
    {
        $value = (string) $type;

        return isset(self::TYPES[$value]) ? $value : Invoice::TYPE_SALE;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'number' => $schema->string()
                ->description('رقم الفاتورة، مثلاً S-2026-00093 أو P-2026-00018. سيبه فاضي عشان تجيب آخر فاتورة.'),
            'type' => $schema->string()
                ->description('النوع لما مابتبعتش رقم: sale أو purchase أو sale_return أو purchase_return (الافتراضي sale).')
                ->enum([
                    Invoice::TYPE_SALE,
                    Invoice::TYPE_PURCHASE,
                    Invoice::TYPE_SALE_RETURN,
                    Invoice::TYPE_PURCHASE_RETURN,
                ]),
        ];
    }
}
