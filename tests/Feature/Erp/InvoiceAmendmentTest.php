<?php

namespace Tests\Feature\Erp;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PreparationOrder;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\Erp\InvoiceAmended;
use App\Services\InvoiceAmendmentService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\PurchaseService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * تعديل وإلغاء الفواتير المؤكّدة.
 *
 * الفاتورة المؤكّدة مستند حصل: خصمت بضاعة، وحرّكت رصيد تاجر، ودخلت
 * في متوسط التكلفة. فتعديلها مش تعديل صفوف — ده **عكس كل أثر وإعادة
 * تطبيقه** في معاملة واحدة، والرقم بيفضل زي ما هو عشان الورقة اللي
 * عند التاجر تفضل تشاور على نفس المستند.
 *
 * وأصعب جزء هو متوسط التكلفة: المعادلة تراكمية، فحركة بتتغيّر من نص
 * التاريخ بتخلّي كل المتوسطات اللي بعدها غلط. العلاج إعادة تشغيل
 * تاريخ الأصناف اللي اتمسّت — مش مزج للأمام.
 */
class InvoiceAmendmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $accountant;

    private Warehouse $warehouse;

    private Customer $customer;

    private Customer $otherCustomer;

    private Supplier $supplier;

    private Product $product;

    private Product $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->admin();
        $this->accountant = $this->accountant();
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);

        $this->customer = Customer::create([
            'name' => 'وليد عبد العظيم', 'price_tier' => 'sale', 'credit_limit' => 1_000_000,
        ]);
        $this->otherCustomer = Customer::create([
            'name' => 'تاجر تاني', 'price_tier' => 'sale', 'credit_limit' => 1_000_000,
        ]);
        $this->supplier = Supplier::create(['name' => 'مورد مصري', 'currency' => 'EGP']);

        $this->product = Product::create([
            'sku' => 'P-1', 'name' => 'ماسورة', 'unit' => 'متر',
            'purchase_price' => 10, 'average_cost' => 10, 'sale_price' => 25, 'min_stock' => 0,
        ]);
        $this->other = Product::create([
            'sku' => 'P-2', 'name' => 'كوع', 'unit' => 'قطعة',
            'purchase_price' => 5, 'average_cost' => 5, 'sale_price' => 12, 'min_stock' => 0,
        ]);

        // بضاعة على الرف: 100 من كل صنف بتكلفة 10 و5
        $this->stockUp($this->product, 100, 10);
        $this->stockUp($this->other, 100, 5);
    }

    // ── تعديل فاتورة بيع ──────────────────────────────────────────

    public function test_editing_the_quantity_moves_the_stock_by_the_difference(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $this->assertSame(90.0, $this->stockOf($this->product));

        $this->edit($invoice, [$this->line($this->product, 12, 25)]);

        // 100 ناقص 12 — مش 100 ناقص 10 ناقص 12
        $this->assertSame(88.0, $this->stockOf($this->product));
    }

    public function test_editing_the_price_moves_the_total_and_the_trader_balance(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $before = $this->customer->balance();

        $this->edit($invoice, [$this->line($this->product, 10, 30)]);

        $invoice->refresh();

        // 300 + ضريبة، بدل 250 + ضريبة
        $this->assertSame(300.0, (float) $invoice->subtotal);
        $this->assertSame(
            round($before + 50 * (1 + InvoiceService::VAT_RATE), 2),
            round($this->customer->balance(), 2),
        );
    }

    /** تبديل الصنف بيرجّع الأول ويخصم التاني */
    public function test_editing_the_product_returns_the_old_one_and_issues_the_new(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $this->edit($invoice, [$this->line($this->other, 10, 12)]);

        $this->assertSame(100.0, $this->stockOf($this->product));
        $this->assertSame(90.0, $this->stockOf($this->other));
    }

    public function test_editing_the_party_moves_the_balance_between_traders(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $this->assertGreaterThan(0, $this->customer->balance());

        $this->edit(
            $invoice,
            [$this->line($this->product, 10, 25)],
            ['customer_id' => $this->otherCustomer->id],
        );

        $this->assertSame(0.0, round($this->customer->balance(), 2));
        $this->assertGreaterThan(0, $this->otherCustomer->balance());
    }

    /**
     * الفاتورة اتحصّلت كاملة وبعدين نزلت: الفرق بيبقى **لصالح التاجر**.
     *
     * السند مابيتمسحش ولا بيتظبّط — دي فلوس دخلت الخزينة فعلاً. الرصيد
     * محسوب (فواتير ناقص تحصيل)، فلما الإجمالي ينزل تحت اللي اتحصّل
     * الرصيد بيقلب بالسالب، ودي علامة إن التاجر ليه فلوس عندنا.
     */
    public function test_an_edit_below_what_was_collected_leaves_the_trader_in_credit(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);
        $invoice->refresh();

        $collected = round((float) $invoice->total, 2);

        app(PaymentService::class)->recordReceipt($this->customer, [
            'amount' => $collected,
            'method' => 'cash',
            'date' => Carbon::today()->toDateString(),
            'invoice_id' => $invoice->id,
        ], $this->admin);

        $this->assertSame(0.0, round($this->customer->balance(), 2));

        // الكمية نزلت للنص — الإجمالي بقى نص اللي اتحصّل
        $this->edit($invoice, [$this->line($this->product, 5, 25)]);

        $invoice->refresh();

        // السند زي ما هو، لا اتمسح ولا اتقصّ
        $this->assertSame(1, $invoice->payments()->count());
        $this->assertSame($collected, round((float) $invoice->payments()->sum('amount'), 2));

        // والفرق بقى رصيد دائن للتاجر
        $this->assertSame(
            round($collected - (float) $invoice->total, 2),
            round(-$this->customer->balance(), 2),
        );
        $this->assertLessThan(0, $this->customer->balance());
    }

    public function test_the_invoice_number_survives_the_edit(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);
        $number = $invoice->number;

        $this->edit($invoice, [$this->line($this->product, 5, 25)]);

        $this->assertSame($number, $invoice->refresh()->number);
        $this->assertSame(Invoice::STATUS_CONFIRMED, $invoice->status);
    }

    // ── متوسط التكلفة ─────────────────────────────────────────────

    /**
     * المتوسط بيتعاد من تاريخ الحركات، مش بيتمزج للأمام.
     *
     * شحنة بـ 10 وبعدها شحنة بـ 20 => المتوسط 15. نعدّل **الشحنة
     * الأولى** لـ 14: التاريخ بقى 14 وبعدها 20 => 17. المزج للأمام
     * كان هيسيب الـ 10 القديمة متحوّشة في البسط والرقم يطلع غلط
     * للأبد.
     */
    public function test_editing_an_old_purchase_replays_the_average_cost(): void
    {
        // صنف لوحده: الرصيد الابتدائي بتاع `setUp` كان هيلخبط الحساب
        $pipe = Product::create([
            'sku' => 'P-3', 'name' => 'وصلة', 'unit' => 'قطعة',
            'purchase_price' => 10, 'average_cost' => 0, 'sale_price' => 30, 'min_stock' => 0,
        ]);

        $first = $this->purchase([$this->line($pipe, 100, 10)], days: 20);
        $this->purchase([$this->line($pipe, 100, 20)], days: 10);

        $this->assertSame(15.0, $this->averageOf($pipe));

        $this->editPurchase($first, [$this->line($pipe, 100, 14)]);

        // (100×14 + 100×20) ÷ 200
        $this->assertSame(17.0, $this->averageOf($pipe));
    }

    /** الصنف اللي اتشال من الفاتورة بيترجع متوسطه هو كمان */
    public function test_replacing_a_product_recosts_both_products(): void
    {
        $invoice = $this->purchase([$this->line($this->product, 100, 20)], days: 5);

        $this->assertSame(15.0, $this->averageOf($this->product));

        $this->editPurchase($invoice, [$this->line($this->other, 100, 9)]);

        // الماسورة رجعت لتكلفتها الأصلية، والكوع اتمزج
        $this->assertSame(10.0, $this->averageOf($this->product));
        $this->assertSame(7.0, $this->averageOf($this->other));
    }

    // ── فحص الرصيد ────────────────────────────────────────────────

    /** الفحص كأن الكميات القديمة رجعت الأول — مش فوقها */
    public function test_the_stock_check_counts_the_old_quantity_as_returned(): void
    {
        // كل الرصيد على الفاتورة دي
        $invoice = $this->sale([$this->line($this->product, 100, 25)]);

        $this->assertSame(0.0, $this->stockOf($this->product));

        // نفس الكمية لازم تعدّي — الرصيد صفر بس الفاتورة دي هي اللي صفّرته
        $this->edit($invoice, [$this->line($this->product, 100, 25)]);

        $this->assertSame(0.0, $this->stockOf($this->product));
    }

    public function test_the_edit_is_rejected_when_stock_would_go_negative(): void
    {
        $invoice = $this->sale([$this->line($this->product, 100, 25)]);

        $this->expectException(ValidationException::class);

        try {
            $this->edit($invoice, [$this->line($this->product, 101, 25)]);
        } finally {
            // الرفض بيرجّع كل حاجة زي ما كانت — مفيش نص تعديل
            $this->assertSame(0.0, $this->stockOf($this->product));
            $this->assertSame(100.0, (float) $invoice->refresh()->items()->sum('quantity'));
        }
    }

    // ── الحالات الممنوعة ──────────────────────────────────────────

    public function test_an_invoice_sent_to_eta_cannot_be_edited(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);
        $invoice->forceFill(['eta_status' => Invoice::ETA_SENT])->save();

        $this->assertBlocked($invoice, 'منظومة');
    }

    public function test_an_invoice_with_returns_against_it_cannot_be_edited(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        Invoice::create([
            'type' => Invoice::TYPE_SALE_RETURN,
            'number' => 'SR-2026-00001',
            'original_invoice_id' => $invoice->id,
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'user_id' => $this->admin->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'EGP', 'exchange_rate' => 1,
            'subtotal' => 25, 'discount' => 0, 'tax' => 0, 'total' => 25, 'paid' => 0,
            'status' => Invoice::STATUS_CONFIRMED,
        ]);

        $this->assertBlocked($invoice, 'مرتجع');
    }

    public function test_an_invoice_whose_preparation_order_changed_cannot_be_edited(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $order = PreparationOrder::create([
            'number' => 'PO-2026-00001',
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'user_id' => $this->admin->id,
            'date' => Carbon::today()->toDateString(),
            'status' => PreparationOrder::STATUS_CONVERTED,
            'invoice_id' => $invoice->id,
        ]);

        // الطلب اتمس بعد ما الفاتورة اتعملت
        $order->forceFill(['updated_at' => now()->addMinute()])->save();

        $this->assertBlocked($invoice, 'طلب التحضير');
    }

    /** الممنوع بيقترح المرتجع — المستخدم محتاج يعرف يعمل إيه بدلها */
    public function test_the_block_message_suggests_a_return(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);
        $invoice->forceFill(['eta_status' => Invoice::ETA_SENT])->save();

        $this->assertStringContainsString(
            'مرتجع',
            app(InvoiceAmendmentService::class)->blockReason($invoice) ?? '',
        );
    }

    // ── السبب والسجل ──────────────────────────────────────────────

    public function test_the_reason_is_required(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $this->actingAs($this->admin)
            ->put('/sales/'.$invoice->id, [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'date' => Carbon::today()->toDateString(),
                'items' => [$this->line($this->product, 5, 25)],
            ])
            ->assertSessionHasErrors('reason');
    }

    public function test_the_invoice_counts_its_amendments_and_keeps_their_history(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $this->edit($invoice, [$this->line($this->product, 9, 25)], reason: 'الكمية اتكتبت غلط');
        $this->edit($invoice, [$this->line($this->product, 8, 25)], reason: 'التاجر رجّع واحدة');

        $history = app(InvoiceAmendmentService::class)->history($invoice->refresh());

        $this->assertCount(2, $history);
        // الأحدث الأول
        $this->assertSame('التاجر رجّع واحدة', $history[0]['reason']);
        $this->assertSame('الكمية اتكتبت غلط', $history[1]['reason']);
        $this->assertSame($this->admin->name, $history[0]['user']);
        // الإجماليات قبل وبعد — عشان السجل يتقرا من غير ما حد يحسب
        $this->assertArrayHasKey('from', $history[0]);
        $this->assertArrayHasKey('to', $history[0]);
    }

    /**
     * الشاشة بتاخد العدّاد والسجل من السيرفر.
     *
     * الصفحة بترسم في المتصفح، فالنص نفسه بيتفحص في اختبار الكومبوننت
     * — واللي بيتفحص هنا هو العقد: السيرفر بيبعت العدد والسجل وحالة
     * المنع.
     */
    public function test_the_invoice_page_carries_the_amendment_count_and_history(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);
        $this->edit($invoice, [$this->line($this->product, 9, 25)], reason: 'الكمية غلط');

        $this->actingAs($this->admin)
            ->get('/sales/'.$invoice->id)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('amendments.count', 1)
                ->where('amendments.editable', true)
                ->where('amendments.history.0.reason', 'الكمية غلط')
            );
    }

    /** الفاتورة الممنوعة بتوصل للشاشة ومعاها السبب — الزرار بيتخفي بيه */
    public function test_a_blocked_invoice_sends_its_reason_to_the_screen(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);
        $invoice->forceFill(['eta_status' => Invoice::ETA_SENT])->save();

        $this->actingAs($this->admin)
            ->get('/sales/'.$invoice->id)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('amendments.editable', false)
                ->where(
                    'amendments.blockedReason',
                    fn (?string $reason): bool => str_contains($reason ?? '', 'منظومة'),
                )
            );
    }

    // ── الصلاحيات ─────────────────────────────────────────────────

    public function test_the_accountant_can_edit_a_confirmed_invoice(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $this->actingAs($this->accountant)
            ->get('/sales/'.$invoice->id.'/edit')
            ->assertOk();
    }

    public function test_a_sales_user_cannot_edit_a_confirmed_invoice(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $this->actingAs($this->salesUser())
            ->get('/sales/'.$invoice->id.'/edit')
            ->assertForbidden();
    }

    public function test_only_the_admin_can_cancel(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        $this->actingAs($this->accountant)
            ->post('/sales/'.$invoice->id.'/cancel', ['reason' => 'اتكتبت بالغلط'])
            ->assertForbidden();
    }

    // ── فاتورة الشراء ─────────────────────────────────────────────

    public function test_a_purchase_invoice_edits_through_the_screen(): void
    {
        $invoice = $this->purchase([$this->line($this->product, 50, 12)], days: 2);

        $this->actingAs($this->admin)
            ->get('/purchases/'.$invoice->id.'/edit')
            ->assertOk();

        $this->actingAs($this->admin)
            ->put('/purchases/'.$invoice->id, [
                'supplier_id' => $this->supplier->id,
                'warehouse_id' => $this->warehouse->id,
                'date' => $invoice->date->toDateString(),
                'currency' => 'EGP',
                'exchange_rate' => 1,
                'items' => [$this->line($this->product, 60, 12)],
                'reason' => 'الكمية اتكتبت ناقصة',
            ])
            ->assertRedirect('/purchases/'.$invoice->id);

        $this->assertSame(60.0, (float) $invoice->refresh()->items()->sum('quantity'));
        // 100 الابتدائي + 60
        $this->assertSame(160.0, $this->stockOf($this->product));
    }

    /** مصاريف الوصول بتتوزّع من الأول على البنود الجديدة */
    public function test_editing_a_purchase_reallocates_the_landed_costs(): void
    {
        $invoice = app(PurchaseService::class)->createPurchase([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'shipping_cost' => 1_000,
            'items' => [$this->line($this->other, 100, 10)],
        ], $this->admin);

        // 10 + (1000 ÷ 100)
        $this->assertSame(20.0, (float) $invoice->movements()->first()->unit_cost);

        app(InvoiceAmendmentService::class)->updatePurchase($invoice, [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => $invoice->date->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'shipping_cost' => 1_000,
            'items' => [$this->line($this->other, 200, 10)],
        ], $this->admin, 'الكمية اتكتبت نص');

        // نفس الشحن على ضعف الكمية => 10 + 5
        $this->assertSame(15.0, (float) $invoice->refresh()->movements()->first()->unit_cost);
    }

    // ── الإلغاء ───────────────────────────────────────────────────

    public function test_cancelling_reverses_the_stock_and_keeps_the_number(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);
        $number = $invoice->number;

        app(InvoiceAmendmentService::class)
            ->cancel($invoice, $this->admin, 'اتكتبت بالغلط');

        $invoice->refresh();

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->status);
        $this->assertSame($number, $invoice->number);
        $this->assertSame(100.0, $this->stockOf($this->product));
    }

    public function test_a_cancelled_invoice_leaves_the_balance_and_the_reports(): void
    {
        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        app(InvoiceAmendmentService::class)
            ->cancel($invoice, $this->admin, 'اتكتبت بالغلط');

        $this->assertSame(0.0, round($this->customer->balance(), 2));

        $report = app(ReportService::class)->salesByPeriod(
            Carbon::today()->subDays(30)->toDateString(),
            Carbon::today()->toDateString(),
        );

        $this->assertSame(0.0, $report['totals']['total']);
    }

    // ── التنبيه ───────────────────────────────────────────────────

    public function test_an_edit_notifies_the_admin(): void
    {
        Notification::fake();

        $invoice = $this->sale([$this->line($this->product, 10, 25)]);
        $this->edit($invoice, [$this->line($this->product, 9, 25)]);

        Notification::assertSentTo($this->admin, InvoiceAmended::class);
    }

    public function test_a_cancellation_notifies_the_admin(): void
    {
        Notification::fake();

        $invoice = $this->sale([$this->line($this->product, 10, 25)]);

        app(InvoiceAmendmentService::class)
            ->cancel($invoice, $this->admin, 'اتكتبت بالغلط');

        Notification::assertSentTo($this->admin, InvoiceAmended::class);
    }

    // ── مساعدات ───────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function line(Product $product, float $quantity, float $price): array
    {
        return [
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $price,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function sale(array $items): Invoice
    {
        return app(InvoiceService::class)->createSale([
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'items' => $items,
        ], $this->admin);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function purchase(array $items, int $days = 0): Invoice
    {
        return app(PurchaseService::class)->createPurchase([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->subDays($days)->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'items' => $items,
        ], $this->admin);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $extra
     */
    private function edit(
        Invoice $invoice,
        array $items,
        array $extra = [],
        string $reason = 'تصحيح',
    ): Invoice {
        return app(InvoiceAmendmentService::class)->updateSale(
            $invoice,
            array_merge([
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'date' => $invoice->date->toDateString(),
                'items' => $items,
            ], $extra),
            $this->admin,
            $reason,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function editPurchase(Invoice $invoice, array $items): Invoice
    {
        return app(InvoiceAmendmentService::class)->updatePurchase(
            $invoice,
            [
                'supplier_id' => $this->supplier->id,
                'warehouse_id' => $this->warehouse->id,
                'date' => $invoice->date->toDateString(),
                'currency' => 'EGP',
                'exchange_rate' => 1,
                'items' => $items,
            ],
            $this->admin,
            'تصحيح',
        );
    }

    private function assertBlocked(Invoice $invoice, string $needle): void
    {
        $service = app(InvoiceAmendmentService::class);

        $this->assertNotNull($service->blockReason($invoice));
        $this->assertStringContainsString($needle, $service->blockReason($invoice) ?? '');

        try {
            $this->edit($invoice, [$this->line($this->product, 5, 25)]);
            $this->fail('التعديل كان المفروض يترفض');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                $needle,
                implode(' ', $exception->validator->errors()->all()),
            );
        }
    }

    private function stockUp(Product $product, float $quantity, float $cost): void
    {
        app(PurchaseService::class)->createPurchase([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->subDays(60)->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'items' => [$this->line($product, $quantity, $cost)],
        ], $this->admin);
    }

    private function stockOf(Product $product): float
    {
        return round((float) $product->movements()->sum('quantity'), 3);
    }

    private function averageOf(Product $product): float
    {
        return round((float) $product->fresh()->average_cost, 2);
    }
}
