<?php

namespace App\Http\Controllers\Erp;

use App\Enums\ErpAbility;
use App\Http\Controllers\Controller;
use App\Http\Requests\StorePreparationOrderDraftRequest;
use App\Http\Requests\StorePreparationOrderRequest;
use App\Models\Attachment;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\IncomingOrder;
use App\Models\PreparationOrder;
use App\Models\PreparationOrderItem;
use App\Models\Warehouse;
use App\Services\AttachmentService;
use App\Services\CustomerService;
use App\Services\IncomingOrderService;
use App\Services\InventoryService;
use App\Services\InvoiceService;
use App\Services\PdfService;
use App\Services\PreparationOrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * طلبات التحضير.
 *
 * **ولا سطر هنا بيطلّع سعر.** لا القائمة ولا الصفحة ولا الـ PDF. أي
 * تعديل جاي لازم يفضل كده: الورقة بتروح لعامل المخزن.
 */
class PreparationOrderController extends Controller
{
    public function __construct(
        private readonly PreparationOrderService $orders,
        private readonly InventoryService $inventory,
        private readonly CustomerService $customers,
        private readonly PdfService $pdf,
        private readonly AttachmentService $attachments,
        private readonly IncomingOrderService $incoming,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);

        $filters = $request->only(['search', 'status', 'customer_id', 'warehouse_id', 'from', 'to']);

        return Inertia::render('preparation-orders/Index', [
            'orders' => $this->orders->paginate($filters)
                ->through(fn (PreparationOrder $order) => [
                    'id' => $order->id,
                    'number' => $order->number,
                    'date' => $order->date->toDateString(),
                    'status' => $order->status,
                    'statusLabel' => $order->statusLabel(),
                    'customer' => $order->customer?->name,
                    'warehouse' => $order->warehouse?->name,
                    'createdBy' => $order->user?->name,
                    'itemCount' => $order->items_count,
                    'invoiceId' => $order->invoice_id,
                    // المسودة ليها شاشة تانية وبادچ لوحده
                    'isDraft' => $order->isDraft(),
                ]),
            'hasAny' => PreparationOrder::query()->exists(),
            'filters' => $filters,
            'statuses' => $this->statusOptions(),
            'customers' => Customer::orderBy('name')->get(['id', 'name']),
            'warehouses' => Warehouse::orderBy('name')->get(['id', 'name']),
            // زرار «مسح طلب» بيختفي لو المساعد مقفول
            'breadcrumbs' => $this->breadcrumbs(),
        ]);
    }

    /**
     * فورم الطلب — ممكن ييجي من ورقة واردة.
     *
     * لما ييجي منها، التاجر بيتملّي والصور بتتثبّت جنب الفورم: اللي
     * بيكتب بيبص على الورقة وهو بيكتب، مش بيفتحها في تاب تاني ويروح
     * وييجي. ده كل الفرق بين إن الصندوق يوفّر خطوة أو يزوّد واحدة.
     */
    public function create(Request $request): Response
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);

        $incoming = $this->incomingSource($request);

        return Inertia::render('preparation-orders/Create', [
            'incoming' => $incoming,
            'customers' => Customer::active()->orderBy('name')->get(['id', 'name', 'city']),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            /*
             * الكتالوج بيجي بالمتاح لكل مخزن (الرصيد ناقص المحجوز) —
             * الصنف اللي متاحه صفر بيتعرض ومتقفل، والكمية ما تعدّيش
             * المتاح. نفس الأرقام اللي الحفظ بيتفحص عليها.
             */
            'products' => $this->priceFreeCatalogue(),
            'today' => now()->toDateString(),
            'breadcrumbs' => [...$this->breadcrumbs(), [
                'title' => 'طلب تحضير جديد',
                'href' => route('preparation-orders.create'),
            ]],
        ]);
    }

    public function store(StorePreparationOrderRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $note = $this->resolveIncoming($data['incoming_order_id'] ?? null);

        /*
         * الطلب وقفل الورقة في معاملة واحدة.
         *
         * من غير كده ينفع الطلب يتسجّل والورقة تفضل «قيد التنفيذ»،
         * فيفضل حد تاني شايفها في صندوقه ويكتبها تاني — ودي بالظبط
         * الحاجة اللي الصندوق اتعمل عشان يمنعها.
         */
        $order = DB::transaction(function () use ($data, $note, $request) {
            $order = $this->orders->create($data, $request->user());

            if ($note !== null) {
                $this->incoming->linkPreparationOrder($note, $order);
            }

            return $order;
        });

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'تم فتح طلب التحضير '.$order->number.' وحجز الكميات.'
                .($note !== null ? ' والطلب الوارد اتقفل.' : ''),
        ]);

        return redirect()->route('preparation-orders.show', $order);
    }

    /**
     * الورقة الواردة اللي الفورم اتفتح منها — للعرض جنب الفورم.
     *
     * @return array<string, mixed>|null
     */
    private function incomingSource(Request $request): ?array
    {
        $note = $this->resolveIncoming($request->query('incoming_order'));

        if ($note === null) {
            return null;
        }

        $note->load(['customer:id,name', 'attachments.user:id,name']);

        return [
            'id' => $note->id,
            'customerId' => $note->customer_id,
            'customer' => $note->customer?->name,
            'note' => $note->note,
            'images' => $this->incoming->images($note),
        ];
    }

    /**
     * ورقة لسه مفتوحة بالرقم ده — أو مفيش.
     *
     * الورقة اللي اتعملت أو اتلغت مابترجعش: لينك قديم في تاب مفتوح
     * من ساعة مايعرفش إن حد تاني خلّصها، والمفروض يعمل طلب عادي مش
     * يقفل ورقة مقفولة تاني.
     */
    private function resolveIncoming(mixed $id): ?IncomingOrder
    {
        /*
         * `is_scalar` مش دفاع زيادة: `?incoming_order[]=1&incoming_order[]=2`
         * بتوصل كمصفوفة، و`find()` بمصفوفة بترجّع **مجموعة** مش سطر —
         * وبعدها `linkPreparationOrder` بتاخد حاجة مش اللي متوقّعها.
         */
        if (! is_scalar($id) || blank($id)) {
            return null;
        }

        return IncomingOrder::query()->pending()->find((int) $id);
    }

    // ── المسودات الممسوحة من صورة ──────────────────────────────────

    /**
     * صفحة مراجعة الطلب الممسوح.
     *
     * نفس فورم الطلب العادي بس متملّي من الصورة، وجنبه الصورة الأصلية،
     * والمشكوك فيه معلّم أصفر. **ولا كرتونة محجوزة لحد دلوقتي** —
     * الحجز بيبدأ من «تأكيد الطلب».
     */
    public function showDraft(PreparationOrder $draft): Response
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);
        abort_unless($draft->isDraft(), 404);

        $draft->load('attachments.user:id,name');

        $payload = $draft->scan_payload ?? [];

        return Inertia::render('preparation-orders/Draft', [
            'draft' => [
                'id' => $draft->id,
                'number' => $draft->number,
                'form' => $payload['form'] ?? [],
                'review' => $payload['review'] ?? null,
                'warehouseId' => $draft->warehouse_id,
                'scannedAt' => $draft->scanned_at?->toDateString(),
                // صورة الطلب بتتعرض جنب الفورم وهو بيراجع
                'image' => $draft->attachments->map(
                    fn (Attachment $attachment) => $this->attachments->present($attachment)
                )->first(),
            ],
            'customers' => Customer::active()->orderBy('name')->get(['id', 'name', 'city']),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            // الكتالوج من غير أسعار — زي فورم الطلب العادي بالظبط
            'products' => $this->priceFreeCatalogue(),
            'today' => now()->toDateString(),
            'breadcrumbs' => [...$this->breadcrumbs(), [
                'title' => 'مراجعة طلب ممسوح',
                'href' => route('preparation-orders.drafts.show', $draft),
            ]],
        ]);
    }

    /** «حفظ المسودة» — بيحفظ المراجعة من غير ما يحجز حاجة */
    public function updateDraft(StorePreparationOrderDraftRequest $request, PreparationOrder $draft): RedirectResponse
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);
        abort_unless($draft->isDraft(), 404);

        $this->orders->updateDraft($draft, $request->validated(), $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'اتحفظت كمسودة. مفيش كميات اتحجزت.',
        ]);

        return back();
    }

    /** «تأكيد الطلب» — دلوقتي بس بيتفحص المتاح وبيتحجز */
    public function confirmDraft(StorePreparationOrderRequest $request, PreparationOrder $draft): RedirectResponse
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);
        abort_unless($draft->isDraft(), 404);

        $order = $this->orders->confirmDraft($draft, $request->validated(), $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'تم تأكيد الطلب '.$order->number.' وحجز الكميات.',
        ]);

        return redirect()->route('preparation-orders.show', $order);
    }

    public function destroyDraft(PreparationOrder $draft): RedirectResponse
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);
        abort_unless($draft->isDraft(), 404);

        $this->orders->discardDraft($draft);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'اتلغت المسودة.',
        ]);

        return redirect()->route('preparation-orders.index');
    }

    public function show(PreparationOrder $preparationOrder): Response
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);

        // المسودة ليها شاشتها — الصفحة دي بتفترض بنود متكتبة وحجز قايم
        if ($preparationOrder->isDraft()) {
            return $this->showDraft($preparationOrder);
        }

        return Inertia::render('preparation-orders/Show', [
            'order' => $this->present($preparationOrder),
            /*
             * رابط موقّع للـ PDF عشان زرار الواتساب.
             * الواتساب بيتفتح بـ wa.me من غير أي API، فاللينك اللي
             * بيتبعت لازم يفتح من غير تسجيل دخول — التوقيع هو اللي
             * بيحميه، وبيقع لوحده بعد أسبوع.
             */
            'pdfUrl' => $this->signedPdfUrl($preparationOrder),
            'breadcrumbs' => [...$this->breadcrumbs(), [
                'title' => $preparationOrder->number,
                'href' => route('preparation-orders.show', $preparationOrder),
            ]],
        ]);
    }

    /** المخزن جهّز الطلب — ومعاه الكميات اللي طلّعها فعلاً */
    public function prepare(Request $request, PreparationOrder $preparationOrder): RedirectResponse
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer'],
            'items.*.prepared_quantity' => ['required', 'numeric', 'min:0'],
        ], [
            'items.*.prepared_quantity.min' => 'الكمية المحضّرة ماينفعش تكون بالسالب.',
        ]);

        $this->orders->markPrepared($preparationOrder, $data['items'], $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'الطلب '.$preparationOrder->number.' اتعلّم إنه اتحضّر.',
        ]);

        return back();
    }

    public function cancel(Request $request, PreparationOrder $preparationOrder): RedirectResponse
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);

        $this->orders->cancel($preparationOrder, $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'الطلب '.$preparationOrder->number.' اتلغى والكميات اتفكّت.',
        ]);

        return back();
    }

    /**
     * ورقة التحضير A4 — للطباعة من المتصفح.
     *
     * فيها خانة «تم» فاضية جنب كل صنف عشان عامل المخزن يعلّم بالقلم
     * وهو بيجمّع، وتوقيعين تحت.
     */
    public function print(PreparationOrder $preparationOrder): Response
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);

        return Inertia::render('print/PreparationOrder', [
            'company' => CompanyProfile::current()->present(),
            'order' => $this->present($preparationOrder),
            'printedAt' => now()->toDateString(),
        ]);
    }

    /**
     * نفس الورقة PDF.
     *
     * المسار ده بيتفتح بتوقيع من غير تسجيل دخول كمان — ده اللي بيخلّي
     * مشاركة الواتساب تشتغل من غير أي API: بنبعت لينك، واللي بيستلمه
     * بيفتحه على طول.
     */
    public function pdf(PreparationOrder $preparationOrder): HttpResponse
    {
        $order = $this->present($preparationOrder);

        return $this->pdf->download('pdf.preparation-order', [
            'title' => 'طلب تحضير '.$order['number'],
            'company' => CompanyProfile::current()->present(),
            'order' => $order,
            'printedAt' => now()->toDateString(),
        ], 'طلب تحضير '.$order['number']);
    }

    /**
     * فورم فاتورة البيع متملّي من الطلب.
     *
     * بنعيد استخدام نفس شاشة `sales/Create` — مش نسخة تانية منها.
     * الفاتورة اللي جاية من طلب لازم تمشي بنفس قواعد أي فاتورة بيع
     * (الضريبة، فحص المتاح، حد الائتمان)، ونسختين من الفورم كانوا
     * هيفرقوا عن بعض مع أول تعديل.
     */
    public function convert(PreparationOrder $preparationOrder): Response
    {
        Gate::authorize(ErpAbility::ManagePreparationOrders->value);

        abort_unless($preparationOrder->isEditable(), 404);

        $preparationOrder->load(['customer', 'warehouse']);

        return Inertia::render('sales/Create', [
            'customers' => $this->customers->invoiceOptions(),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            // حجز الطلب ده متشال من الحساب — الفاتورة بتنفّذه مش بتزاحمه
            'products' => $this->catalogue($preparationOrder->id),
            'vatRate' => InvoiceService::VAT_RATE,
            'today' => now()->toDateString(),
            /*
             * الفورم بيتملّي من هنا. الأسعار بتتحسب من شريحة التاجر —
             * ده أول وآخر مكان بيدخل فيه سعر على طلب التحضير.
             */
            'prefill' => [
                'preparationOrderId' => $preparationOrder->id,
                'orderNumber' => $preparationOrder->number,
                'customerId' => $preparationOrder->customer_id,
                'warehouseId' => $preparationOrder->warehouse_id,
                'items' => $this->orders->invoiceLines($preparationOrder),
            ],
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'طلبات التحضير', 'href' => route('preparation-orders.index')],
                ['title' => $preparationOrder->number, 'href' => route('preparation-orders.show', $preparationOrder)],
                ['title' => 'تحويل لفاتورة بيع', 'href' => route('preparation-orders.convert', $preparationOrder)],
            ],
        ]);
    }

    /**
     * كتالوج الأصناف بالمتاح لكل مخزن — **من غير أسعار**.
     *
     * الكتالوج مشترك مع فاتورة البيع وفيه أعمدة أسعار وتكلفة. ده
     * بالظبط إزاي سعر بيوصل لشاشة المخزن من غير ما حد ياخد باله —
     * فبنشيلها هنا، مش بنعتمد على إن الواجهة مش هتعرضها.
     *
     * والتكلفة أخطر من السعر: `averageCost` بيقول للي في المخزن إحنا
     * بنشتري بكام، وده مش شغله.
     *
     * @return array<int, array<string, mixed>>
     */
    private function priceFreeCatalogue(): array
    {
        return $this->inventory->catalogueWithStock()
            ->map(fn (array $product): array => collect($product)
                ->except(['salePrice', 'wholesalePrice', 'purchasePrice', 'averageCost'])
                ->all())
            ->all();
    }

    /**
     * الكتالوج الكامل بأسعاره — لفورم فاتورة البيع بس.
     *
     * @return array<int, array<string, mixed>>
     */
    private function catalogue(?int $exceptOrderId = null): array
    {
        return $this->inventory->catalogueWithStock($exceptOrderId)->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PreparationOrder $order): array
    {
        $order->load([
            'items.product:id,sku,name,unit',
            'customer:id,name,phone,city,address',
            'warehouse:id,name',
            'user:id,name',
            'invoice:id,number',
        ]);

        return [
            'id' => $order->id,
            'number' => $order->number,
            'date' => $order->date->toDateString(),
            'status' => $order->status,
            'statusLabel' => $order->statusLabel(),
            'isEditable' => $order->isEditable(),
            'notes' => $order->notes,
            'preparedAt' => $order->prepared_at?->toDateTimeString(),
            'cancelledAt' => $order->cancelled_at?->toDateTimeString(),
            'createdBy' => $order->user?->name,
            'warehouse' => $order->warehouse?->name,
            'customer' => $order->customer ? [
                'id' => $order->customer->id,
                'name' => $order->customer->name,
                'phone' => $order->customer->phone,
                'city' => $order->customer->city,
                'address' => $order->customer->address,
            ] : null,
            'invoice' => $order->invoice ? [
                'id' => $order->invoice->id,
                'number' => $order->invoice->number,
            ] : null,
            // ولا كلمة سعر — الكمية والوحدة وبس
            'items' => $order->items->map(fn (PreparationOrderItem $item) => [
                'id' => $item->id,
                'sku' => $item->product?->sku,
                'name' => $item->product?->name,
                'unit' => $item->product?->unit,
                'quantity' => (float) $item->quantity,
                'preparedQuantity' => $item->prepared_quantity !== null
                    ? (float) $item->prepared_quantity
                    : null,
            ])->all(),
        ];
    }

    /** رابط PDF موقّع وصالح أسبوع */
    private function signedPdfUrl(PreparationOrder $order): string
    {
        return URL::temporarySignedRoute(
            'preparation-orders.pdf',
            now()->addWeek(),
            ['preparationOrder' => $order->id],
        );
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        return array_map(
            fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
            array_keys(PreparationOrder::STATUS_LABELS),
            array_values(PreparationOrder::STATUS_LABELS),
        );
    }

    /**
     * @return array<int, array{title: string, href: string}>
     */
    private function breadcrumbs(): array
    {
        return [
            ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
            ['title' => 'طلبات التحضير', 'href' => route('preparation-orders.index')],
        ];
    }
}
