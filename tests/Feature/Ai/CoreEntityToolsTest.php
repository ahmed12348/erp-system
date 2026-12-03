<?php

namespace Tests\Feature\Ai;

use App\Mcp\Tools\ExpensesSummary;
use App\Mcp\Tools\PartyInfo;
use App\Mcp\Tools\PaymentDetails;
use App\Mcp\Tools\PreparationOrders;
use App\Mcp\Tools\RecentPayments;
use App\Mcp\Tools\RecentReturns;
use App\Mcp\Tools\ReturnDetails;
use App\Mcp\Tools\StockDocuments;
use App\Mcp\Tools\TreasurySummary;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PreparationOrder;
use App\Models\Product;
use App\Models\SalesRep;
use App\Models\StockAdjustment;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Tests\Support\RoutesQuestions;
use Tests\TestCase;

/**
 * أدوات الكيانات الأساسية — الفجوات اللي بانت على السيرفر.
 *
 * تلات أسئلة حقيقية وقعت في الإنتاج وهي السبب في الملف ده:
 *
 *  1. «هات آخر عملية دفع» → المساعد رد من **سجل النشاط**: «أضاف سند
 *     رقم 2»، من غير مبلغ ولا طرف ولا طريقة دفع. السبب إن مكانش فيه
 *     أداة سندات أصلاً، فالموجّه ودّى السؤال على الإدارة واللي لقاه
 *     قدامه هو السجل.
 *  2. «هات تفاصيل أكتر» → مكانش فيه أداة تفاصيل سند.
 *  3. «هات رقمه أكلمه» → فهمها على إنها رقم **موظف**، لأن اللي كان
 *     معاه أدوات مستخدمين مش كارت تاجر.
 *
 * القاعدة اللي الملف ده بيقفل عليها: **سجل النشاط بيقول «مين عمل إيه»
 * وبس** — مش بديل عن بيانات الشغل. وكل كيان أساسي ليه أداة قراءة
 * بترجّع الأرقام والأسماء اللي السؤال العادي بيطلبها.
 *
 * البيانات مزروعة بإيد عشان الأرقام تبقى متوقّعة بالظبط.
 */
class CoreEntityToolsTest extends TestCase
{
    use RefreshDatabase, RoutesQuestions;

    private User $admin;

    private Warehouse $warehouse;

    private Customer $customer;

    private Supplier $supplier;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('prism.providers.gemini.api_key', 'test-key');
        config()->set('ai.enabled', true);
        config()->set('ai.provider', 'gemini');

        RateLimiter::clear('ai-chat');

        $this->admin = $this->admin();
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);

        $rep = SalesRep::create(['name' => 'سامي المندوب', 'commission_rate' => 2]);

        $this->customer = Customer::create([
            'name' => 'محمد عبد الله',
            'phone' => '01012345678',
            'city' => 'الجيزة',
            'address' => 'شارع الهرم',
            'price_tier' => 'sale',
            'credit_limit' => 50_000,
            'sales_rep_id' => $rep->id,
        ]);

        $this->supplier = Supplier::create([
            'name' => 'مورد شنزن',
            'phone' => '00862112345',
            'country' => 'الصين',
            'currency' => 'USD',
        ]);

        $this->product = Product::create([
            'sku' => 'HA-9001', 'name' => 'خلاط كهربائي', 'unit' => 'قطعة',
            'purchase_price' => 100, 'average_cost' => 100, 'sale_price' => 180, 'min_stock' => 5,
        ]);

        StockMovement::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => StockMovement::TYPE_IN,
            'quantity' => 200,
            'unit_cost' => 100,
            'date' => now()->subDays(30)->toDateString(),
        ]);
    }

    // ── السؤال الأول: «هات آخر عملية دفع» ─────────────────────────

    /**
     * السند بيرجع بمبلغه وطرفه وطريقته وتاريخه — مش باسم حدث.
     *
     * ده بالظبط اللي سجل النشاط مابيقولهوش.
     */
    public function test_the_last_payment_comes_back_with_its_amount_party_and_method(): void
    {
        $this->receipt(5_000, 'bank', now()->subDay());
        $this->receipt(1_200, 'cash', now());

        $output = $this->textOf(RecentPayments::class, ['limit' => 5]);

        $this->assertStringContainsString('1,200.00 ج.م', $output);
        $this->assertStringContainsString('محمد عبد الله', $output);
        $this->assertStringContainsString('نقدي', $output);
        $this->assertStringContainsString('تحصيل (داخل)', $output);
        // والقديم لسه ظاهر تحته
        $this->assertStringContainsString('5,000.00 ج.م', $output);
    }

    /** التحصيل والدفع بيتفرقوا بوضوح */
    public function test_receipts_and_disbursements_are_told_apart(): void
    {
        $this->receipt(5_000, 'cash', now()->subDay());
        $this->disbursement(300, 'bank', now());

        $out = $this->textOf(RecentPayments::class, ['type' => Payment::TYPE_DISBURSEMENT]);

        $this->assertStringContainsString('دفع (خارج)', $out);
        $this->assertStringContainsString('مورد شنزن', $out);
        $this->assertStringNotContainsString('محمد عبد الله', $out);

        $in = $this->textOf(RecentPayments::class, ['type' => Payment::TYPE_RECEIPT]);

        $this->assertStringContainsString('محمد عبد الله', $in);
        $this->assertStringNotContainsString('مورد شنزن', $in);
    }

    public function test_payments_filter_by_party_and_method(): void
    {
        $this->receipt(5_000, 'cash', now()->subDays(2));
        $this->receipt(900, 'check', now());

        $this->assertStringContainsString(
            '900.00 ج.م',
            $this->textOf(RecentPayments::class, ['method' => 'check']),
        );

        $this->assertStringContainsString(
            'مفيش سندات خزينة لـ «مش موجود»',
            $this->textOf(RecentPayments::class, ['party' => 'مش موجود']),
        );
    }

    /** مفيش سندات خالص — جملة عربية، مش شرح فني */
    public function test_an_empty_treasury_is_said_plainly(): void
    {
        $this->assertStringContainsString(
            'لسه مفيش سندات خزينة في السيستم',
            $this->textOf(RecentPayments::class),
        );
    }

    // ── السؤال التاني: «هات تفاصيل أكتر» ──────────────────────────

    /** تفاصيل السند فيها كل اللي السؤال التاني بيطلبه */
    public function test_payment_details_carry_the_party_the_invoice_and_the_user(): void
    {
        $invoice = $this->sale(3, 180);
        $payment = $this->receipt(540, 'bank', now(), $invoice);

        $output = $this->textOf(PaymentDetails::class, ['id' => $payment->id]);

        $this->assertStringContainsString('540.00 ج.م', $output);
        $this->assertStringContainsString('تحويل بنكي', $output);
        $this->assertStringContainsString('التاجر: محمد عبد الله', $output);
        $this->assertStringContainsString('الفاتورة المربوطة: '.$invoice->number, $output);
        $this->assertStringContainsString('سجّله: '.$this->admin->name, $output);
    }

    /** من غير رقم بيرجّع آخر سند — «تفاصيل أكتر» على طول بعد السؤال الأول */
    public function test_payment_details_fall_back_to_the_latest_payment(): void
    {
        $this->receipt(100, 'cash', now()->subDays(3));
        $this->receipt(777, 'cash', now());

        $this->assertStringContainsString('777.00 ج.م', $this->textOf(PaymentDetails::class));
    }

    /** السند الأجنبي بيتقال بعملته ومعاه المقابل بالجنيه */
    public function test_a_foreign_payment_shows_both_currencies(): void
    {
        $payment = Payment::create([
            'type' => Payment::TYPE_DISBURSEMENT,
            'supplier_id' => $this->supplier->id,
            'amount' => 300,
            'currency' => 'USD',
            'exchange_rate' => 50,
            'method' => 'bank',
            'date' => now()->toDateString(),
            'user_id' => $this->admin->id,
        ]);

        $output = $this->textOf(PaymentDetails::class, ['id' => $payment->id]);

        $this->assertStringContainsString('300.00 $', $output);
        $this->assertStringContainsString('15,000.00 ج.م', $output);
    }

    public function test_an_unknown_payment_is_said_plainly(): void
    {
        $this->assertStringContainsString(
            'مفيش سند رقم 999',
            $this->textOf(PaymentDetails::class, ['id' => 999]),
        );
    }

    // ── السؤال التالت: «هات رقمه أكلمه» ───────────────────────────

    /**
     * «رقمه» = تليفون **التاجر**، مش تليفون موظف.
     *
     * تفاصيل السند نفسها بتشيل الرقم عشان السؤال ده بييجي وراها على
     * طول — من غير جولة أدوات تانية.
     */
    public function test_the_payment_details_carry_the_party_phone(): void
    {
        $payment = $this->receipt(1_000, 'cash', now());

        $output = $this->textOf(PaymentDetails::class, ['id' => $payment->id]);

        $this->assertStringContainsString('تليفون التاجر: 01012345678', $output);
    }

    /** وكارت الطرف هو المصدر الكامل للرقم والعنوان والمندوب */
    public function test_the_party_card_answers_with_phone_address_and_rep(): void
    {
        $output = $this->textOf(PartyInfo::class, ['name' => 'محمد']);

        $this->assertStringContainsString('التليفون: 01012345678', $output);
        $this->assertStringContainsString('المحافظة: الجيزة', $output);
        $this->assertStringContainsString('العنوان: شارع الهرم', $output);
        $this->assertStringContainsString('المندوب المسؤول: سامي المندوب', $output);
        $this->assertStringContainsString('حد الائتمان: 50,000.00 ج.م', $output);
    }

    /** الكارت فيه آخر فاتورة وآخر سند — ده اللي بيخلّيه يرد على المتابعة */
    public function test_the_party_card_shows_the_last_invoice_and_payment(): void
    {
        $invoice = $this->sale(2, 180);
        $this->receipt(400, 'cash', now());

        $output = $this->textOf(PartyInfo::class, ['name' => 'محمد عبد الله']);

        $this->assertStringContainsString('آخر فاتورة: '.$invoice->number, $output);
        $this->assertStringContainsString('آخر سند: رقم', $output);
        $this->assertStringContainsString('400.00 ج.م', $output);
    }

    public function test_the_party_card_finds_a_supplier_too(): void
    {
        $output = $this->textOf(PartyInfo::class, ['name' => 'شنزن']);

        $this->assertStringContainsString('مورد: مورد شنزن', $output);
        $this->assertStringContainsString('التليفون: 00862112345', $output);
        $this->assertStringContainsString('البلد: الصين', $output);
    }

    public function test_the_party_card_can_search_by_phone(): void
    {
        $this->assertStringContainsString(
            'تاجر: محمد عبد الله',
            $this->textOf(PartyInfo::class, ['name' => '01012345678']),
        );
    }

    /** أكتر من مطابقة = قايمة، مش تخمين */
    public function test_an_ambiguous_party_returns_the_choices(): void
    {
        Customer::create(['name' => 'محمد السيد', 'phone' => '01099999999', 'price_tier' => 'sale']);

        $output = $this->textOf(PartyInfo::class, ['name' => 'محمد']);

        $this->assertStringContainsString('في أكتر من طرف', $output);
        $this->assertStringContainsString('محمد عبد الله', $output);
        $this->assertStringContainsString('محمد السيد', $output);
    }

    /** `kind` بيضيّق البحث على نوع واحد */
    public function test_the_party_card_can_be_narrowed_to_suppliers(): void
    {
        Customer::create(['name' => 'شنزن للتجارة', 'price_tier' => 'sale']);

        $output = $this->textOf(PartyInfo::class, ['name' => 'شنزن', 'kind' => 'supplier']);

        $this->assertStringContainsString('مورد: مورد شنزن', $output);
        $this->assertStringNotContainsString('شنزن للتجارة', $output);
    }

    public function test_an_unknown_party_is_said_plainly(): void
    {
        $this->assertStringContainsString(
            'مفيش تاجر ولا مورد اسمه أو رقمه يشبه «مفيش كده»',
            $this->textOf(PartyInfo::class, ['name' => 'مفيش كده']),
        );
    }

    // ── الخزينة والمصروفات ────────────────────────────────────────

    public function test_the_treasury_summary_splits_in_out_and_method(): void
    {
        $this->receipt(5_000, 'cash', now()->subDays(2));
        $this->receipt(3_000, 'bank', now()->subDay());
        $this->disbursement(1_000, 'cash', now());

        $output = $this->textOf(TreasurySummary::class);

        $this->assertStringContainsString('الداخل: 8,000.00 ج.م', $output);
        $this->assertStringContainsString('الخارج: 1,000.00 ج.م', $output);
        $this->assertStringContainsString('الصافي: 7,000.00 ج.م', $output);
        $this->assertStringContainsString('نقدي', $output);
        $this->assertStringContainsString('تحويل بنكي', $output);
    }

    public function test_an_empty_treasury_period_is_said_plainly(): void
    {
        $this->assertStringContainsString(
            'مفيش حركة خزينة',
            $this->textOf(TreasurySummary::class),
        );
    }

    public function test_the_expenses_summary_totals_and_breaks_down_by_category(): void
    {
        $group = ExpenseCategory::create(['name' => 'مصاريف إدارية', 'code' => 'ADM']);
        $rent = ExpenseCategory::create([
            'name' => 'إيجار', 'code' => 'ADM-1', 'parent_id' => $group->id,
        ]);

        Expense::create([
            'number' => 'EXP-2026-00001',
            'expense_category_id' => $rent->id,
            'user_id' => $this->admin->id,
            'date' => now()->toDateString(),
            'amount' => 12_000,
            'method' => 'cash',
            'paid_to' => 'صاحب المحل',
        ]);

        $output = $this->textOf(ExpensesSummary::class);

        $this->assertStringContainsString('الإجمالي: 12,000.00 ج.م', $output);
        $this->assertStringContainsString('إيجار', $output);
        $this->assertStringContainsString('EXP-2026-00001', $output);
        $this->assertStringContainsString('صاحب المحل', $output);
    }

    public function test_an_empty_expense_period_is_said_plainly(): void
    {
        $this->assertStringContainsString(
            'مفيش مصروفات مسجّلة',
            $this->textOf(ExpensesSummary::class),
        );
    }

    // ── المرتجعات ─────────────────────────────────────────────────

    public function test_recent_returns_carry_the_reason_and_the_original_invoice(): void
    {
        $sale = $this->sale(5, 180);
        $return = $this->returnOf($sale, 2);

        $output = $this->textOf(RecentReturns::class);

        $this->assertStringContainsString($return->number, $output);
        $this->assertStringContainsString('بضاعة تالفة', $output);
        $this->assertStringContainsString($sale->number, $output);
        $this->assertStringContainsString('محمد عبد الله', $output);
    }

    public function test_return_details_carry_the_lines_and_the_refund_state(): void
    {
        $sale = $this->sale(5, 180);
        $return = $this->returnOf($sale, 2);

        $output = $this->textOf(ReturnDetails::class, ['number' => $return->number]);

        $this->assertStringContainsString('خلاط كهربائي', $output);
        $this->assertStringContainsString('سبب الإرجاع: بضاعة تالفة', $output);
        $this->assertStringContainsString('الفاتورة الأصلية: '.$sale->number, $output);
        // المرتجع من غير رد نقدي بيتقال صراحةً
        $this->assertStringContainsString('الرد النقدي: مفيش', $output);
    }

    public function test_an_empty_returns_list_is_said_plainly(): void
    {
        $this->assertStringContainsString(
            'لسه مفيش مرتجعات في السيستم',
            $this->textOf(RecentReturns::class),
        );
    }

    // ── طلبات التحضير ─────────────────────────────────────────────

    public function test_preparation_orders_list_and_detail(): void
    {
        $order = $this->preparationOrder(8);

        $listing = $this->textOf(PreparationOrders::class);

        $this->assertStringContainsString($order->number, $listing);
        $this->assertStringContainsString('محمد عبد الله', $listing);
        $this->assertStringContainsString('مفتوح', $listing);

        $details = $this->textOf(PreparationOrders::class, ['number' => $order->number]);

        $this->assertStringContainsString('خلاط كهربائي', $details);
        $this->assertStringContainsString('8 قطعة', $details);
        // الحجز لازم يتقال — ده الفرق بين الطلب والفاتورة
        $this->assertStringContainsString('محجوزة', $details);
    }

    public function test_preparation_orders_filter_on_the_reserving_ones(): void
    {
        $open = $this->preparationOrder(3);
        $done = $this->preparationOrder(2);
        $done->update(['status' => PreparationOrder::STATUS_CANCELLED]);

        $output = $this->textOf(PreparationOrders::class, ['status' => 'reserving']);

        $this->assertStringContainsString($open->number, $output);
        $this->assertStringNotContainsString($done->number, $output);
    }

    public function test_an_empty_preparation_list_is_said_plainly(): void
    {
        $this->assertStringContainsString(
            'لسه مفيش طلبات تحضير في السيستم',
            $this->textOf(PreparationOrders::class),
        );
    }

    // ── أذون المخزن والجرد ────────────────────────────────────────

    public function test_stock_documents_list_adjustments_with_their_status(): void
    {
        $adjustment = $this->adjustment(StockAdjustment::TYPE_DEDUCTION, 4);

        $output = $this->textOf(StockDocuments::class);

        $this->assertStringContainsString($adjustment->number, $output);
        $this->assertStringContainsString('إذن خصم', $output);
        // المسودة ماحركتش بضاعة — لازم تتقال
        $this->assertStringContainsString('مسودة', $output);
    }

    public function test_stock_document_details_carry_the_lines_and_the_value(): void
    {
        $adjustment = $this->adjustment(StockAdjustment::TYPE_ADDITION, 4);

        $output = $this->textOf(StockDocuments::class, ['number' => $adjustment->number]);

        $this->assertStringContainsString('خلاط كهربائي', $output);
        $this->assertStringContainsString('400.00 ج.م', $output);
        $this->assertStringContainsString('ماحركش بضاعة لسه', $output);
    }

    public function test_stock_documents_list_the_counts_too(): void
    {
        StockCount::create([
            'number' => 'CNT-2026-00001',
            'warehouse_id' => $this->warehouse->id,
            'user_id' => $this->admin->id,
            'date' => now()->toDateString(),
            'status' => StockCount::STATUS_OPEN,
        ]);

        $output = $this->textOf(StockDocuments::class, ['kind' => 'count']);

        $this->assertStringContainsString('CNT-2026-00001', $output);
        $this->assertStringContainsString('المخزن الرئيسي', $output);
    }

    public function test_an_empty_stock_document_list_is_said_plainly(): void
    {
        $this->assertStringContainsString(
            'لسه مفيش أذون إضافة ولا خصم',
            $this->textOf(StockDocuments::class),
        );
    }

    // ── التوجيه: الأسئلة التلاتة بتوصل لأدواتها ───────────────────

    /**
     * «هات آخر عملية دفع» بتوصل لأدوات السندات — مش لسجل النشاط.
     *
     * ده جوهر العطل: السؤال كان بيتجاوب من السجل لأن مكانش فيه مجال
     * للخزينة أصلاً.
     */
    public function test_the_last_payment_question_reaches_the_payment_tools(): void
    {
        $names = $this->toolsForQuestion('هات آخر عملية دفع', 'treasury');

        $this->assertContains('recent-payments', $names);
        $this->assertContains('payment-details', $names);
        $this->assertNotContains('recent-activity', $names);
    }

    /** و«رقمه» بتوصل لكارت الطرف مش لأدوات المستخدمين */
    public function test_the_phone_question_reaches_the_party_card_not_the_user_tools(): void
    {
        $names = $this->toolsForQuestion('هات رقمه أكلمه', 'treasury');

        $this->assertContains('party-info', $names);
        $this->assertNotContains('last-login', $names);
        $this->assertNotContains('who-did', $names);
    }

    /** وكارت الطرف موجود في مجال المبيعات كمان — أشهر مكان بيتسأل منه */
    public function test_the_sales_domain_reaches_the_party_card(): void
    {
        $names = $this->toolsForQuestion('رقم تليفون التاجر ده إيه؟', 'sales');

        $this->assertContains('party-info', $names);
    }

    /**
     * ومجال الإدارة — اللي السؤال كان بيقع عليه — بقى معاه كارت الطرف.
     *
     * حتى لو التوجيه ودّى السؤال على الإدارة تاني، الموديل هيلاقي
     * قدامه أداة بترجّع رقم تاجر مش رقم موظف.
     */
    public function test_the_admin_domain_reaches_the_party_card_too(): void
    {
        $names = $this->toolsForQuestion('مين عمل كده ورقمه إيه؟', 'admin');

        $this->assertContains('party-info', $names);
    }

    /** القاعدة بتتبعت مع التعليمات: سجل النشاط مش مصدر بيانات */
    public function test_the_activity_log_rule_is_in_the_prompt(): void
    {
        $fake = Prism::fake([
            $this->routedTo('treasury'),
            TextResponseFake::make()->withText('تمام.'),
        ]);

        $this->actingAs($this->admin)
            ->postJson('/ai/chat', ['message' => 'هات آخر عملية دفع']);

        $fake->assertRequest(function (array $requests): void {
            $system = collect($requests[1]->systemPrompts())
                ->map(fn ($prompt) => $prompt->content)
                ->implode("\n");

            $this->assertStringContainsString('سجل النشاط بيقول «مين عمل إيه» وبس', $system);
            $this->assertStringContainsString('المتابعة بتكمّل على آخر سجل اتقال', $system);
        });
    }

    // ── مساعدات ───────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function textOf(string $tool, array $arguments = []): string
    {
        $this->actingAs($this->admin);

        return trim((string) app($tool)->handle(new Request($arguments))->content());
    }

    /**
     * الأدوات اللي بتتبعت لسؤال اتوجّه على مجال معيّن.
     *
     * @return array<int, string>
     */
    private function toolsForQuestion(string $question, string $domain): array
    {
        $fake = Prism::fake([
            $this->routedTo($domain),
            TextResponseFake::make()->withText('تمام.'),
        ]);

        $this->actingAs($this->admin)->postJson('/ai/chat', ['message' => $question]);

        $names = [];

        $fake->assertRequest(function (array $requests) use (&$names): void {
            $names = array_map(fn ($tool) => $tool->name(), $requests[1]->tools());
        });

        return $names;
    }

    private function receipt(float $amount, string $method, \DateTimeInterface $date, ?Invoice $invoice = null): Payment
    {
        return Payment::create([
            'type' => Payment::TYPE_RECEIPT,
            'customer_id' => $this->customer->id,
            'invoice_id' => $invoice?->id,
            'amount' => $amount,
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'method' => $method,
            'date' => $date->format('Y-m-d'),
            'user_id' => $this->admin->id,
        ]);
    }

    private function disbursement(float $amount, string $method, \DateTimeInterface $date): Payment
    {
        return Payment::create([
            'type' => Payment::TYPE_DISBURSEMENT,
            'supplier_id' => $this->supplier->id,
            'amount' => $amount,
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'method' => $method,
            'date' => $date->format('Y-m-d'),
            'user_id' => $this->admin->id,
        ]);
    }

    private function sale(float $quantity, float $price): Invoice
    {
        $this->actingAs($this->admin)->post('/sales', [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => now()->toDateString(),
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => $quantity,
                'unit_price' => $price,
            ]],
        ])->assertRedirect();

        return Invoice::where('type', Invoice::TYPE_SALE)->latest('id')->firstOrFail();
    }

    private function returnOf(Invoice $sale, float $quantity): Invoice
    {
        $this->actingAs($this->admin)->post("/invoices/{$sale->id}/return", [
            'date' => now()->toDateString(),
            'return_reason' => 'damaged',
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity]],
        ])->assertRedirect();

        return Invoice::where('type', Invoice::TYPE_SALE_RETURN)->latest('id')->firstOrFail();
    }

    private function preparationOrder(float $quantity): PreparationOrder
    {
        $this->actingAs($this->admin)->post('/preparation-orders', [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity]],
        ])->assertRedirect();

        return PreparationOrder::latest('id')->firstOrFail();
    }

    private function adjustment(string $type, float $quantity): StockAdjustment
    {
        $this->actingAs($this->admin)->post('/stock-adjustments', [
            'type' => $type,
            'warehouse_id' => $this->warehouse->id,
            'date' => now()->toDateString(),
            'reason' => 'damaged',
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity]],
        ])->assertRedirect();

        return StockAdjustment::latest('id')->firstOrFail();
    }
}
