<?php

namespace App\Http\Controllers\Erp;

use App\Enums\ErpAbility;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreIncomingOrderRequest;
use App\Models\Customer;
use App\Models\IncomingOrder;
use App\Services\IncomingOrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * الطلبات الواردة — صندوق وارد لصور الطلبات اللي بتيجي من التجار.
 *
 * مفيش هنا أي حساب: الشاشة بتعرض صور وبتنقل حالات. اللي بيحصل بعدها
 * (طلب التحضير) هو اللي بيحجز بضاعة، وده بيحصل في شاشته هو.
 */
class IncomingOrderController extends Controller
{
    public function __construct(private readonly IncomingOrderService $orders) {}

    public function index(Request $request): Response
    {
        Gate::authorize(ErpAbility::ManageIncomingOrders->value);

        $filters = $request->only(['search', 'status', 'customer_id', 'priority']);

        return Inertia::render('incoming-orders/Index', [
            'orders' => $this->orders->paginate($filters)
                ->through(fn (IncomingOrder $order) => $this->orders->present($order)),
            'hasAny' => IncomingOrder::query()->exists(),
            'filters' => $filters,
            'statuses' => $this->statusOptions(),
            'customers' => Customer::orderBy('name')->get(['id', 'name']),
            'breadcrumbs' => $this->breadcrumbs(),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize(ErpAbility::ManageIncomingOrders->value);

        return Inertia::render('incoming-orders/Create', [
            'customers' => Customer::active()->orderBy('name')->get(['id', 'name', 'city']),
            'breadcrumbs' => [...$this->breadcrumbs(), [
                'title' => 'طلب وارد جديد',
                'href' => route('incoming-orders.create'),
            ]],
        ]);
    }

    public function store(StoreIncomingOrderRequest $request): RedirectResponse
    {
        /** @var array<int, UploadedFile> $files */
        $files = $request->file('images', []);

        $order = $this->orders->create($request->validated(), $files, $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'اترفع الطلب الوارد، واللي بيحضّروا هيوصلهم تنبيه.',
        ]);

        return redirect()->route('incoming-orders.show', $order);
    }

    /**
     * صفحة الورقة — الصور كبيرة وجنبها بياناتها.
     *
     * **فتح الصفحة هو اللي بيمسك الورقة.** مفيش زرار «امسك دي»: اللي
     * بيفتح الورقة بيفتحها عشان يكتب منها، وزرار زيادة نصّهم مش
     * هيدوسه — والحالة ساعتها بتبقى بتكدب على اللي بيقراها.
     *
     * والمسك على «الجديد» بس، فمرور حد على ورقة شغّالة أو خلصانة
     * مابيغيّرش حاجة ولا بيسحبها من صاحبها.
     */
    public function show(IncomingOrder $incomingOrder, Request $request): Response
    {
        Gate::authorize(ErpAbility::ManageIncomingOrders->value);

        $this->orders->claim($incomingOrder, $request->user());

        $incomingOrder->load(['customer:id,name', 'user:id,name', 'claimer:id,name', 'preparationOrder:id,number', 'attachments.user:id,name']);

        return Inertia::render('incoming-orders/Show', [
            'order' => $this->orders->present($incomingOrder),
            'images' => $this->orders->images($incomingOrder),
            'breadcrumbs' => [...$this->breadcrumbs(), [
                'title' => 'طلب وارد #'.$incomingOrder->id,
                'href' => route('incoming-orders.show', $incomingOrder),
            ]],
        ]);
    }

    public function cancel(IncomingOrder $incomingOrder, Request $request): RedirectResponse
    {
        Gate::authorize(ErpAbility::ManageIncomingOrders->value);

        $this->orders->cancel($incomingOrder, $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'اتلغى الطلب الوارد.',
        ]);

        return back();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function statusOptions(): array
    {
        $options = [[
            'value' => 'pending',
            'label' => 'لسه ما اتعملش',
        ]];

        foreach (IncomingOrder::STATUS_LABELS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function breadcrumbs(): array
    {
        return [['title' => 'الطلبات الواردة', 'href' => route('incoming-orders.index')]];
    }
}
