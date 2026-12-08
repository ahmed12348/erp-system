<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\AttachesScannedInvoice;
use App\Enums\ErpAbility;
use App\Http\Controllers\Controller;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\StorePurchaseInvoiceRequest;
use App\Http\Requests\UpdatePurchaseInvoiceRequest;
use App\Models\Attachment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\AccountSummaryService;
use App\Services\AttachmentService;
use App\Services\CategoryService;
use App\Services\DocumentShareService;
use App\Services\InvoiceAmendmentService;
use App\Services\ProductService;
use App\Services\PurchaseQueryService;
use App\Services\PurchaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseInvoiceController extends Controller
{
    use AttachesScannedInvoice;

    public function __construct(
        private readonly PurchaseService $purchases,
        private readonly PurchaseQueryService $queries,
        private readonly AttachmentService $attachments,
        private readonly AccountSummaryService $summaries,
        private readonly DocumentShareService $share,
        private readonly ProductService $products,
        private readonly CategoryService $categories,
        private readonly InvoiceAmendmentService $amendments,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->only(['search', 'supplier_id', 'currency', 'status', 'from', 'to']);

        return Inertia::render('purchases/Index', [
            'invoices' => $this->queries->paginate($filters)
                ->through(fn (Invoice $invoice) => $this->queries->row($invoice)),
            'hasAny' => Invoice::query()->purchases()->exists(),
            'filters' => $filters,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'المشتريات', 'href' => route('purchases.index')],
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('purchases/Create', [
            'suppliers' => Supplier::active()->orderBy('name')->get(['id', 'name', 'country', 'currency']),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'products' => $this->products->options(),
            // بيغذّوا نافذة «صنف جديد» اللي جوه الفورم
            'categories' => $this->categories->options(),
            'units' => Product::UNITS,
            'suggestedSku' => $this->products->suggestSku(),
            'rates' => Invoice::SUGGESTED_RATES,
            'today' => now()->toDateString(),
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'المشتريات', 'href' => route('purchases.index')],
                ['title' => 'فاتورة شراء جديدة', 'href' => route('purchases.create')],
            ],
        ]);
    }

    public function store(StorePurchaseInvoiceRequest $request): RedirectResponse
    {
        $invoice = $this->purchases->createPurchase(
            $request->safe()->except('attachment'),
            $request->user(),
        );

        $this->attachScan($request, $invoice);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'تم حفظ فاتورة الشراء '.$invoice->number.' وإضافة الكميات للمخزن وتحديث تكلفة الأصناف.',
        ]);

        return redirect()->route('purchases.show', $invoice);
    }

    /** تعديل فاتورة شراء مؤكّدة — نفس فورم الإنشاء متملّي */
    public function edit(Invoice $purchase): Response
    {
        abort_unless($purchase->type === Invoice::TYPE_PURCHASE, 404);
        Gate::authorize(ErpAbility::EditConfirmedInvoice->value);

        $this->amendments->assertEditable($purchase);

        $purchase->load('items');

        return Inertia::render('purchases/Create', [
            'suppliers' => Supplier::active()->orderBy('name')->get(['id', 'name', 'country', 'currency']),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'products' => $this->products->options(),
            'categories' => $this->categories->options(),
            'units' => Product::UNITS,
            'suggestedSku' => $this->products->suggestSku(),
            'rates' => Invoice::SUGGESTED_RATES,
            'today' => now()->toDateString(),
            // وجود المفتاح ده هو اللي بيحوّل الفورم لوضع التعديل
            'editing' => [
                'id' => $purchase->id,
                'number' => $purchase->number,
                'supplierId' => $purchase->supplier_id,
                'warehouseId' => $purchase->warehouse_id,
                'date' => $purchase->date->toDateString(),
                'dueDate' => $purchase->due_date?->toDateString(),
                'currency' => $purchase->currency,
                'exchangeRate' => (float) $purchase->exchange_rate,
                'discount' => (float) $purchase->discount,
                'shippingCost' => (float) $purchase->shipping_cost,
                'customsCost' => (float) $purchase->customs_cost,
                'clearanceCost' => (float) $purchase->clearance_cost,
                'notes' => $purchase->notes,
                'items' => $purchase->items->map(fn ($item): array => [
                    'product_id' => $item->product_id,
                    'quantity' => (float) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                ])->all(),
            ],
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'المشتريات', 'href' => route('purchases.index')],
                ['title' => $purchase->number, 'href' => route('purchases.show', $purchase)],
                ['title' => 'تعديل', 'href' => route('purchases.edit', $purchase)],
            ],
        ]);
    }

    public function update(UpdatePurchaseInvoiceRequest $request, Invoice $purchase): RedirectResponse
    {
        abort_unless($purchase->type === Invoice::TYPE_PURCHASE, 404);

        $this->amendments->updatePurchase(
            $purchase,
            $request->safe()->except(['attachment', 'reason']),
            $request->user(),
            $request->string('reason')->toString(),
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'اتعدّلت فاتورة الشراء '.$purchase->number.' واتظبطت الكميات والتكاليف.',
        ]);

        return redirect()->route('purchases.show', $purchase);
    }

    public function cancel(CancelInvoiceRequest $request, Invoice $purchase): RedirectResponse
    {
        abort_unless($purchase->type === Invoice::TYPE_PURCHASE, 404);

        $this->amendments->cancel($purchase, $request->user(), $request->string('reason')->toString());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'اتلغت فاتورة الشراء '.$purchase->number.' واترجعت كمياتها من المخزن.',
        ]);

        return redirect()->route('purchases.show', $purchase);
    }

    public function show(Invoice $purchase): Response
    {
        abort_unless($purchase->type === Invoice::TYPE_PURCHASE, 404);

        return Inertia::render('purchases/Show', [
            'invoice' => $this->present($purchase),
            // رابط موقّع — بيتبعت للمورد على الواتساب وبيفتح من غير تسجيل دخول
            'pdfUrl' => $this->signedPdfUrl($purchase),
            'summary' => $this->summaries->forInvoice($purchase),
            'whatsappText' => $this->share->message($purchase),
            'amendments' => [
                'count' => $this->amendments->amendmentCount($purchase),
                'history' => $this->amendments->history($purchase),
                'editable' => $this->amendments->isEditable($purchase),
                'blockedReason' => $this->amendments->blockReason($purchase),
            ],
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'المشتريات', 'href' => route('purchases.index')],
                ['title' => $purchase->number, 'href' => route('purchases.show', $purchase)],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Invoice $invoice): array
    {
        $invoice->load([
            'items.product:id,sku,name,unit', 'supplier', 'warehouse:id,name',
            'user:id,name', 'payments', 'movements', 'attachments.user:id,name',
        ]);

        $rate = (float) $invoice->exchange_rate;
        $costByProduct = $invoice->movements->keyBy('product_id');

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'date' => $invoice->date->toDateString(),
            'dueDate' => $invoice->due_date?->toDateString(),
            'currency' => $invoice->currency,
            'exchangeRate' => $rate,
            'subtotal' => (float) $invoice->subtotal,
            'discount' => (float) $invoice->discount,
            'shipping' => (float) $invoice->shipping_cost,
            'customs' => (float) $invoice->customs_cost,
            'clearance' => (float) $invoice->clearance_cost,
            'total' => (float) $invoice->total,
            'totalEgp' => round((float) $invoice->total * $rate, 2),
            'landedTotal' => (float) $invoice->shipping_cost + (float) $invoice->customs_cost + (float) $invoice->clearance_cost,
            'paid' => (float) $invoice->paid,
            'remaining' => $invoice->remaining,
            'notes' => $invoice->notes,
            'createdBy' => $invoice->user?->name,
            'warehouse' => $invoice->warehouse?->name,
            'supplier' => $invoice->supplier ? [
                'id' => $invoice->supplier->id,
                'name' => $invoice->supplier->name,
                'country' => $invoice->supplier->country,
                'phone' => $invoice->supplier->phone,
                'currency' => $invoice->supplier->currency,
            ] : null,
            'items' => $invoice->items->map(function (InvoiceItem $item) use ($costByProduct, $rate) {
                // التكلفة الواصلة بالجنيه زي ما اتسجّلت في حركة المخزون
                $landed = (float) ($costByProduct->get($item->product_id)?->unit_cost ?? 0);
                $quantity = (float) $item->quantity;

                // سعر البند بالجنيه قبل ما المصاريف تتوزّع عليه
                $base = round((float) $item->unit_price * $rate, 2);

                return [
                    'id' => $item->id,
                    'sku' => $item->product?->sku,
                    'name' => $item->product?->name,
                    'unit' => $item->product?->unit,
                    'quantity' => $quantity,
                    'unitPrice' => (float) $item->unit_price,
                    'total' => (float) $item->total,
                    'basePriceEgp' => $base,
                    'landedUnitCost' => $landed,
                    /*
                     * نصيب البند من الشحن والجمارك والتخليص.
                     *
                     * الفرق بين السعر بالجنيه والتكلفة الواصلة — وده
                     * الرقم اللي المستخدم بيدوّر عليه: «المصاريف دي
                     * زوّدت الكرتونة بكام؟». من غيره هو شايف رقمين
                     * ومش عارف إيه اللي بينهم.
                     */
                    'expenseShareUnit' => round($landed - $base, 2),
                    'expenseShare' => round(($landed - $base) * $quantity, 2),
                ];
            }),
            'payments' => $invoice->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'date' => $payment->date->toDateString(),
                'amount' => (float) $payment->amount,
                'currency' => $payment->currency,
                'method' => $payment->method,
                'reference' => $payment->reference,
            ]),
            'attachments' => $invoice->attachments->map(
                fn (Attachment $attachment) => $this->attachments->present($attachment)
            ),
            // المرتجعات اللي اتعملت عليها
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
            'canReturn' => $invoice->status === Invoice::STATUS_CONFIRMED,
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
