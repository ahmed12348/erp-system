<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Supplier;
use App\Services\CustomerService;
use App\Services\PaymentService;
use App\Services\SupplierService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[Description('كارت تاجر أو مورد: رقم التليفون، العنوان، المحافظة أو البلد، المندوب المسؤول، حد الائتمان، الرصيد الحالي، وآخر فاتورة وآخر سند معاه. البحث بالاسم الكامل أو جزء منه أو برقم التليفون. **دي الأداة اللي بتجيب رقم تليفون أي طرف** — لما المستخدم يقول «هات رقمه» بعد سؤال عن فاتورة أو دفعة، هو قاصد رقم التاجر أو المورد بتاع المستند ده، فابعت اسمه هنا. أرقام الموظفين حاجة تانية خالص ومالهاش علاقة بالسؤال ده.')]
#[Title('بيانات تاجر أو مورد')]
class PartyInfo extends Tool
{
    use FormatsErpData;

    public function __construct(
        private readonly CustomerService $customers,
        private readonly SupplierService $suppliers,
    ) {}

    public function handle(Request $request): Response
    {
        $term = trim((string) $request->get('name'));
        $kind = (string) $request->get('kind');

        if ($term === '') {
            return Response::text('محتاج اسم التاجر أو المورد (أو جزء منه) عشان أدوّر.');
        }

        $customers = $kind === 'supplier' ? collect() : $this->customers($term);
        $suppliers = $kind === 'customer' ? collect() : $this->suppliers($term);

        $total = $customers->count() + $suppliers->count();

        if ($total === 0) {
            return Response::text("مفيش تاجر ولا مورد اسمه أو رقمه يشبه «{$term}».");
        }

        /*
         * أكتر من نتيجة: نرجّع القايمة عشان المستخدم يحدّد.
         *
         * الاختيار من عندنا هنا بيبقى تخمين — و«أحمد» في نظام توزيع
         * بيبقى ستة تجار.
         */
        if ($total > 1) {
            return Response::text($this->choices($term, $customers, $suppliers));
        }

        return Response::text($customers->isNotEmpty()
            ? $this->customerCard($customers->first())
            : $this->supplierCard($suppliers->first()));
    }

    /**
     * كارت التاجر.
     *
     * التليفون في أول سطرين عن قصد: ده أكتر حاجة بتتطلب على الكارت ده.
     */
    private function customerCard(Customer $customer): string
    {
        $summary = $this->customers->summary($customer);

        $lines = [
            'تاجر: '.$customer->name,
            'التليفون: '.($customer->phone ?? 'مش مسجّل'),
            'المحافظة: '.($customer->city ?? '—'),
            'العنوان: '.($customer->address ?? '—'),
            'المندوب المسؤول: '.($customer->salesRep?->name ?? 'مفيش مندوب متعيّن'),
            'الشريحة: '.($customer->price_tier === 'wholesale' ? 'جملة الجملة' : 'تجزئة'),
            'الرصيد المستحق: '.$this->money($summary['balance']),
            'إجمالي المبيعات: '.$this->money($summary['sales'])
                .' · المحصّل: '.$this->money($summary['paid'])
                .' · عدد الفواتير: '.$summary['invoiceCount'],
        ];

        if ($summary['creditLimit'] !== null) {
            $lines[] = 'حد الائتمان: '.$this->money($summary['creditLimit'])
                .' (مستخدم '.$summary['creditUsage'].'%)'
                .($summary['overLimit'] ? ' ⚠ متعدّي الحد' : '');
        }

        $lines[] = 'الحالة: '.($customer->is_active ? 'شغّال' : 'موقوف');
        $lines[] = $this->lastInvoiceLine(
            Invoice::query()->where('customer_id', $customer->id),
            [Invoice::TYPE_SALE, Invoice::TYPE_SALE_RETURN],
        );
        $lines[] = $this->lastPaymentLine(Payment::query()->where('customer_id', $customer->id));

        return implode("\n", $lines);
    }

    private function supplierCard(Supplier $supplier): string
    {
        $summary = $this->suppliers->summary($supplier);

        $lines = [
            'مورد: '.$supplier->name,
            'التليفون: '.($supplier->phone ?? 'مش مسجّل'),
            'البلد: '.($supplier->country ?? '—'),
            'العنوان: '.($supplier->address ?? '—'),
            'العملة: '.$supplier->currency,
            'المستحق للمورد: '.$this->money($summary['balance'], $supplier->currency),
            'إجمالي المشتريات: '.$this->money($summary['purchases'], $supplier->currency)
                .' · المدفوع: '.$this->money($summary['paid'], $supplier->currency)
                .' · عدد الفواتير: '.$summary['invoiceCount'],
            'الحالة: '.($supplier->is_active ? 'شغّال' : 'موقوف'),
            $this->lastInvoiceLine(
                Invoice::query()->where('supplier_id', $supplier->id),
                [Invoice::TYPE_PURCHASE, Invoice::TYPE_PURCHASE_RETURN],
            ),
            $this->lastPaymentLine(Payment::query()->where('supplier_id', $supplier->id)),
        ];

        return implode("\n", $lines);
    }

    /**
     * آخر فاتورة مع الطرف ده.
     *
     * @param  Builder<Invoice>  $query
     * @param  array<int, string>  $types
     */
    private function lastInvoiceLine(Builder $query, array $types): string
    {
        $invoice = $query->whereIn('type', $types)
            ->where('status', Invoice::STATUS_CONFIRMED)
            ->latest('date')
            ->latest('id')
            ->first();

        if ($invoice === null) {
            return 'آخر فاتورة: لسه مفيش فواتير مؤكّدة معاه.';
        }

        return 'آخر فاتورة: '.$invoice->number.' بتاريخ '.$invoice->date->toDateString()
            .' بقيمة '.$this->money($invoice->total, $invoice->currency)
            .' · المتبقي '.$this->money($invoice->remaining, $invoice->currency);
    }

    /**
     * آخر سند مع الطرف ده.
     *
     * @param  Builder<Payment>  $query
     */
    private function lastPaymentLine(Builder $query): string
    {
        $payment = $query->latest('date')->latest('id')->first();

        if ($payment === null) {
            return 'آخر سند: لسه مفيش دفع ولا تحصيل معاه.';
        }

        return 'آخر سند: رقم '.$payment->id.' بتاريخ '.$payment->date->toDateString()
            .' بمبلغ '.$this->money($payment->amount, $payment->currency)
            .' ('.(PaymentService::METHOD_LABELS[$payment->method] ?? $payment->method).')';
    }

    /**
     * @param  Collection<int, Customer>  $customers
     * @param  Collection<int, Supplier>  $suppliers
     */
    private function choices(string $term, Collection $customers, Collection $suppliers): string
    {
        $rows = [
            ...$customers->map(fn (Customer $c): array => [
                'تاجر', $c->name, $c->phone ?? '—', $c->city ?? '—',
            ])->all(),
            ...$suppliers->map(fn (Supplier $s): array => [
                'مورد', $s->name, $s->phone ?? '—', $s->country ?? '—',
            ])->all(),
        ];

        return "في أكتر من طرف بيطابقوا «{$term}» — اسأل المستخدم يحدّد مين فيهم:\n\n"
            .$this->table(['النوع', 'الاسم', 'التليفون', 'المكان'], $rows);
    }

    /** @return Collection<int, Customer> */
    private function customers(string $term): Collection
    {
        return $this->matching(Customer::query()->with('salesRep:id,name'), $term)->get();
    }

    /** @return Collection<int, Supplier> */
    private function suppliers(string $term): Collection
    {
        return $this->matching(Supplier::query(), $term)->get();
    }

    /**
     * البحث بالاسم أو جزء منه أو بالتليفون.
     *
     * التليفون هنا مقصود: المستخدم ساعات بيلزق الرقم اللي جاله من غير
     * ما يعرف صاحبه مين.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function matching(Builder $query, string $term): Builder
    {
        return $query
            ->where(fn (Builder $inner) => $inner
                ->where('name', 'like', '%'.$term.'%')
                ->orWhere('phone', 'like', '%'.$term.'%'))
            ->orderBy('name')
            ->limit(10);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()
                ->description('اسم التاجر أو المورد أو جزء منه، أو رقم تليفونه.')
                ->required(),
            'kind' => $schema->string()
                ->description('تحديد النوع لو عارفه: customer تاجر أو supplier مورد (الافتراضي: بيدوّر في الاتنين).')
                ->enum(['customer', 'supplier']),
        ];
    }
}
