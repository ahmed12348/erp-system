<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\AttachesScannedInvoice;
use App\Enums\ErpAbility;
use App\Http\Controllers\Controller;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\StoreSaleInvoiceRequest;
use App\Http\Requests\UpdateSaleInvoiceRequest;
use App\Models\Attachment;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Warehouse;
use App\Services\AccountSummaryService;
use App\Services\AttachmentService;
use App\Services\CustomerService;
use App\Services\DocumentShareService;
use App\Services\InventoryService;
use App\Services\InvoiceAmendmentService;
use App\Services\InvoiceService;
use App\Services\SalesQueryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;

class SaleInvoiceController extends Controller
{
    use AttachesScannedInvoice;

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly SalesQueryService $sales,
        private readonly InventoryService $inventory,
        private readonly CustomerService $customers,
        private readonly AttachmentService $attachments,
        private readonly AccountSummaryService $summaries,
        private readonly DocumentShareService $share,
        private readonly InvoiceAmendmentService $amendments,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->only(['search', 'customer_id', 'warehouse_id', 'eta', 'payment', 'status', 'from', 'to']);

        return Inertia::render('sales/Index', [
            'invoices' => $this->sales->paginate($filters)->through(fn (Invoice $invoice) => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'type' => $invoice->type,
                'status' => $invoice->status,
                'date' => $invoice->date->toDateString(),
                'customer' => $invoice->customer?->name,
                'warehouse' => $invoice->warehouse?->name,
                'total' => (float) $invoice->total,
                'paid' => (float) $invoice->paid,
                'remaining' => $invoice->remaining,
                'etaStatus' => $invoice->eta_status,
            ]),
            'totals' => $this->sales->totals($filters),
            'hasAny' => Invoice::query()->sales()->exists(),
            'filters' => $filters,
            'customers' => Customer::orderBy('name')->get(['id', 'name']),
            'warehouses' => Warehouse::orderBy('name')->get(['id', 'name']),
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'المبيعات', 'href' => route('sales.index')],
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('sales/Create', [
            'customers' => $this->customers->invoiceOptions(),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'products' => $this->inventory->catalogueWithStock(),
            'vatRate' => InvoiceService::VAT_RATE,
            'today' => now()->toDateString(),
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'المبيعات', 'href' => route('sales.index')],
                ['title' => 'فاتورة بيع جديدة', 'href' => route('sales.create')],
            ],
        ]);
    }

    public function store(StoreSaleInvoiceRequest $request): RedirectResponse
    {
        $invoice = $this->invoices->createSale(
            $request->safe()->except('attachment'),
            $request->user(),
        );

        $this->attachScan($request, $invoice);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'تم حفظ الفاتورة '.$invoice->number.' وخصم الكميات من المخزن.',
        ]);

        return redirect()->route('sales.show', $invoice);
    }

    /**
     * تعديل فاتورة مؤكّدة — **نفس فورم الإنشاء** متملّي.
     *
     * الفورم واحد عن قصد: فورم تاني للتعديل كان هيفرق عن الأصلي مع
     * أول حقل بيتزوّد، واللي بيعدّل بيلاقي شاشة مش اللي بيعرفها.
     */
    public function edit(Invoice $sale): Response
    {
        abort_unless($sale->type === Invoice::TYPE_SALE, 404);
        Gate::authorize(ErpAbility::EditConfirmedInvoice->value);

        $this->amendments->assertEditable($sale);

        $sale->load('items');

        return Inertia::render('sales/Create', [
            'customers' => $this->customers->invoiceOptions(),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'products' => $this->inventory->catalogueWithStock(),
            'vatRate' => InvoiceService::VAT_RATE,
            'today' => now()->toDateString(),
            // وجود المفتاح ده هو اللي بيحوّل الفورم لوضع التعديل
            'editing' => [
                'id' => $sale->id,
                'number' => $sale->number,
                'customerId' => $sale->customer_id,
                'warehouseId' => $sale->warehouse_id,
                'date' => $sale->date->toDateString(),
                'dueDate' => $sale->due_date?->toDateString(),
                'discount' => (float) $sale->discount,
                'notes' => $sale->notes,
                'items' => $sale->items->map(fn ($item): array => [
                    'product_id' => $item->product_id,
                    'quantity' => (float) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'discount' => (float) $item->discount,
                ])->all(),
            ],
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'المبيعات', 'href' => route('sales.index')],
                ['title' => $sale->number, 'href' => route('sales.show', $sale)],
                ['title' => 'تعديل', 'href' => route('sales.edit', $sale)],
            ],
        ]);
    }

    public function update(UpdateSaleInvoiceRequest $request, Invoice $sale): RedirectResponse
    {
        abort_unless($sale->type === Invoice::TYPE_SALE, 404);

        $data = $request->safe()->except(['attachment', 'reason']);

        $this->amendments->updateSale($sale, $data, $request->user(), $request->string('reason')->toString());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'اتعدّلت الفاتورة '.$sale->number.' واتظبطت الكميات والأرصدة.',
        ]);

        return redirect()->route('sales.show', $sale);
    }

    public function cancel(CancelInvoiceRequest $request, Invoice $sale): RedirectResponse
    {
        abort_unless($sale->type === Invoice::TYPE_SALE, 404);

        $this->amendments->cancel($sale, $request->user(), $request->string('reason')->toString());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'اتلغت الفاتورة '.$sale->number.' ورجعت بضاعتها للمخزن.',
        ]);

        return redirect()->route('sales.show', $sale);
    }

    public function show(Invoice $sale): Response
    {
        abort_unless(in_array($sale->type, [Invoice::TYPE_SALE, Invoice::TYPE_SALE_RETURN], true), 404);

        return Inertia::render('sales/Show', [
            'invoice' => $this->present($sale),
            // رابط موقّع — بيتبعت للتاجر على الواتساب وبيفتح من غير تسجيل دخول
            'pdfUrl' => $this->signedPdfUrl($sale),
            // ملخّص حساب التاجر وقت الفاتورة دي — بيتحسب من الدفتر
            'summary' => $this->summaries->forInvoice($sale),
            'whatsappText' => $this->share->message($sale),
            // حالة التعديل: الزرار بيتخفي ومعاه السبب، والسجل بيتعرض
            'amendments' => $this->amendmentState($sale),
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'المبيعات', 'href' => route('sales.index')],
                ['title' => $sale->number, 'href' => route('sales.show', $sale)],
            ],
        ]);
    }

    /**
     * حالة التعديل اللي الشاشة بتقراها.
     *
     * `blockedReason` بتخلّي الزرار يتخفي **ومعاه السبب** — المستخدم
     * بيعرف ليه مش متاح من غير ما يدوس ويلاقي رفض.
     *
     * @return array<string, mixed>
     */
    private function amendmentState(Invoice $invoice): array
    {
        return [
            'count' => $this->amendments->amendmentCount($invoice),
            'history' => $this->amendments->history($invoice),
            'editable' => $this->amendments->isEditable($invoice),
            'blockedReason' => $this->amendments->blockReason($invoice),
        ];
    }

    public function print(Invoice $sale): Response
    {
        abort_unless(in_array($sale->type, [Invoice::TYPE_SALE, Invoice::TYPE_SALE_RETURN], true), 404);

        return Inertia::render('print/SaleInvoice', [
            'company' => CompanyProfile::current()->present(),
            'invoice' => $this->present($sale),
            'summary' => $this->summaries->forInvoice($sale),
            'printedAt' => now()->toDateString(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Invoice $invoice): array
    {
        $invoice->load([
            'items.product:id,sku,name,unit', 'customer', 'warehouse:id,name',
            'user:id,name', 'payments', 'attachments.user:id,name',
        ]);

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'type' => $invoice->type,
            'date' => $invoice->date->toDateString(),
            'dueDate' => $invoice->due_date?->toDateString(),
            'status' => $invoice->status,
            'currency' => $invoice->currency,
            'subtotal' => (float) $invoice->subtotal,
            'discount' => (float) $invoice->discount,
            'tax' => (float) $invoice->tax,
            'total' => (float) $invoice->total,
            'paid' => (float) $invoice->paid,
            'remaining' => $invoice->remaining,
            'notes' => $invoice->notes,
            'etaStatus' => $invoice->eta_status,
            'etaUuid' => $invoice->eta_uuid,
            'createdBy' => $invoice->user?->name,
            'warehouse' => $invoice->warehouse?->name,
            'customer' => $invoice->customer ? [
                'id' => $invoice->customer->id,
                'name' => $invoice->customer->name,
                'phone' => $invoice->customer->phone,
                'city' => $invoice->customer->city,
                'address' => $invoice->customer->address,
            ] : null,
            'items' => $invoice->items->map(fn (InvoiceItem $item) => [
                'id' => $item->id,
                'sku' => $item->product?->sku,
                'name' => $item->product?->name,
                'unit' => $item->product?->unit,
                'quantity' => (float) $item->quantity,
                'unitPrice' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'total' => (float) $item->total,
            ]),
            'payments' => $invoice->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'date' => $payment->date->toDateString(),
                'amount' => (float) $payment->amount,
                'method' => $payment->method,
                'reference' => $payment->reference,
            ]),
            'attachments' => $invoice->attachments->map(
                fn (Attachment $attachment) => $this->attachments->present($attachment)
            ),
            // المرتجعات اللي اتعملت عليها — عشان الفاتورة تحكي قصتها كاملة
            'returns' => $invoice->returns()
                ->where('status', Invoice::STATUS_CONFIRMED)
                ->latest('date')
                ->get()
                ->map(fn (Invoice $return) => [
                    'id' => $return->id,
                    'number' => $return->number,
                    'date' => $return->date->toDateString(),
                    'total' => (float) $return->total,
                    'reason' => $return->returnReasonLabel(),
                ])->all(),
        ];
    }

    /** رابط PDF موقّع للفاتورة — صالح أسبوع */
    private function signedPdfUrl(Invoice $invoice): string
    {
        return URL::temporarySignedRoute(
            'invoices.pdf',
            now()->addWeek(),
            ['invoice' => $invoice->id],
        );
    }
}
