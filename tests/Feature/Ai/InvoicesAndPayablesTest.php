<?php

namespace Tests\Feature\Ai;

use App\Ai\AgentRegistry;
use App\Mcp\Tools\InvoiceLookup;
use App\Mcp\Tools\PurchasesSummary;
use App\Mcp\Tools\RecentInvoices;
use App\Mcp\Tools\SupplierBalance;
use App\Mcp\Tools\TopPayables;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Tests\Support\RoutesQuestions;
use Tests\TestCase;

/**
 * أسئلة الفواتير والموردين — الفجوات اللي بانت في العرض للعميل.
 *
 * «هاتلي آخر تفاصيل فاتورة مبيعات اتعملت» كان بيرجع «مفيش أداة»، و«إحنا
 * علينا كام للموردين؟» زيّه. الملف ده بيمسك التلات حاجات اللي بتخلّي
 * السؤال ده يتجاوب: الأداة موجودة، التوجيه بيوصّلها، ولما مايكونش في
 * بيانات بيترد بكلام عربي مش بشرح فني.
 *
 * البيانات مزروعة بإيد عشان الأرقام تبقى متوقّعة بالظبط — الأداة بتحسب
 * في PHP، والاختبار بيتأكد من الحساب نفسه مش من كلام الموديل.
 */
class InvoicesAndPayablesTest extends TestCase
{
    use RefreshDatabase, RoutesQuestions;

    private User $admin;

    private Warehouse $warehouse;

    private Customer $customer;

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

        $category = Category::create(['name' => 'بقالة']);

        $this->product = Product::create([
            'sku' => 'HA-9001', 'name' => 'خلاط كهربائي', 'category_id' => $category->id,
            'unit' => 'قطعة', 'purchase_price' => 100, 'sale_price' => 150, 'min_stock' => 5,
        ]);

        $this->customer = Customer::create([
            'name' => 'وليد عبد العظيم',
            'city' => 'الجيزة',
            'price_tier' => 'sale',
        ]);
    }

    // ── آخر الفواتير ──────────────────────────────────────────────

    public function test_recent_invoices_lists_the_latest_sales_first(): void
    {
        $this->sale('S-2026-00001', now()->subDays(5), 1000);
        $this->sale('S-2026-00002', now()->subDay(), 2500);

        $output = $this->textOf(RecentInvoices::class);

        // الأحدث فوق
        $this->assertLessThan(
            mb_strpos($output, 'S-2026-00001'),
            mb_strpos($output, 'S-2026-00002'),
        );

        $this->assertStringContainsString('2,500.00 ج.م', $output);
    }

    public function test_recent_invoices_can_be_filtered_by_party(): void
    {
        $other = Customer::create(['name' => 'مصطفى سامي', 'price_tier' => 'sale']);

        $this->sale('S-2026-00001', now()->subDay(), 1000);
        $this->sale('S-2026-00002', now(), 4000, $other);

        $output = $this->textOf(RecentInvoices::class, ['party' => 'مصطفى']);

        $this->assertStringContainsString('S-2026-00002', $output);
        $this->assertStringNotContainsString('S-2026-00001', $output);
    }

    public function test_recent_invoices_reaches_purchases_too(): void
    {
        $this->sale('S-2026-00001', now(), 1000);
        $this->purchase('P-2026-00001', now(), 800);

        $output = $this->textOf(RecentInvoices::class, ['type' => Invoice::TYPE_PURCHASE]);

        $this->assertStringContainsString('P-2026-00001', $output);
        $this->assertStringNotContainsString('S-2026-00001', $output);
    }

    /**
     * مفيش بيانات = جملة عربية، مش شرح فني.
     *
     * دي أصل المشكلة اللي بانت في العرض: الأداة كانت بترجّع فاضي
     * والموديل بيترجمها «مفيش أداة».
     */
    public function test_an_empty_system_says_so_in_plain_arabic(): void
    {
        $output = $this->textOf(RecentInvoices::class);

        $this->assertSame('لسه مفيش فواتير بيع في السيستم.', $output);
    }

    public function test_an_empty_filter_says_what_was_filtered_on(): void
    {
        $this->sale('S-2026-00001', now(), 1000);

        $this->assertSame(
            'مفيش فواتير بيع لـ «مصطفى».',
            $this->textOf(RecentInvoices::class, ['party' => 'مصطفى']),
        );
    }

    // ── تفاصيل فاتورة ─────────────────────────────────────────────

    public function test_the_invoice_tool_returns_the_latest_one_without_a_number(): void
    {
        $this->sale('S-2026-00001', now()->subDays(5), 1000);
        $this->sale('S-2026-00002', now(), 2500);

        $output = $this->textOf(InvoiceLookup::class);

        $this->assertStringContainsString('فاتورة بيع رقم S-2026-00002', $output);
        $this->assertStringContainsString('خلاط كهربائي', $output);
    }

    public function test_the_invoice_tool_still_works_by_number(): void
    {
        $this->sale('S-2026-00001', now()->subDays(5), 1000);
        $this->sale('S-2026-00002', now(), 2500);

        $output = $this->textOf(InvoiceLookup::class, ['number' => 'S-2026-00001']);

        $this->assertStringContainsString('فاتورة بيع رقم S-2026-00001', $output);
        $this->assertStringContainsString('الإجمالي: 1,000.00 ج.م', $output);
    }

    /** الفاتورة مستند: رصيد التاجر قبلها وبعدها جزء منها */
    public function test_the_invoice_shows_the_balance_before_and_after(): void
    {
        $this->sale('S-2026-00001', now()->subDays(5), 1000);
        $this->sale('S-2026-00002', now(), 2500);

        $output = $this->textOf(InvoiceLookup::class, ['number' => 'S-2026-00002']);

        $this->assertStringContainsString(
            'رصيد التاجر وليد عبد العظيم: قبل الفاتورة 1,000.00 ج.م · بعدها 3,500.00 ج.م',
            $output,
        );
    }

    public function test_the_invoice_lists_its_payments(): void
    {
        $invoice = $this->sale('S-2026-00001', now()->subDays(5), 1000);

        Payment::create([
            'type' => Payment::TYPE_RECEIPT,
            'customer_id' => $this->customer->id,
            'invoice_id' => $invoice->id,
            'amount' => 400,
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'method' => 'cash',
            'date' => now()->subDays(2)->toDateString(),
            'reference' => 'سند 17',
            'user_id' => $this->admin->id,
        ]);

        $output = $this->textOf(InvoiceLookup::class, ['number' => 'S-2026-00001']);

        $this->assertStringContainsString('الدفعات:', $output);
        $this->assertStringContainsString('400.00 ج.م', $output);
        $this->assertStringContainsString('سند 17', $output);
        /*
         * الرصيد بعد الفاتورة هو رصيدها هي — 1,000.
         *
         * التحصيل بتاريخ بعدها، فبيتحسب في سطره هو في الكشف. «بعد
         * الفاتورة» معناها بعد ما اتقيّدت، مش رصيد التاجر النهارده.
         */
        $this->assertStringContainsString('بعدها 1,000.00 ج.م', $output);
    }

    public function test_an_invoice_without_payments_says_so(): void
    {
        $this->sale('S-2026-00001', now(), 1000);

        $this->assertStringContainsString(
            'لسه مفيش ولا دفعة على الفاتورة دي',
            $this->textOf(InvoiceLookup::class, ['number' => 'S-2026-00001']),
        );
    }

    /** المسودة ما أثّرتش في رصيد حد — ولازم الرد يقول كده مش يسكت */
    public function test_a_draft_invoice_says_it_moved_no_balance(): void
    {
        $this->sale('S-2026-00001', now(), 1000)
            ->update(['status' => Invoice::STATUS_DRAFT]);

        $this->assertStringContainsString(
            'الفاتورة لسه مسودة، فما أثّرتش في رصيد حد',
            $this->textOf(InvoiceLookup::class, ['number' => 'S-2026-00001']),
        );
    }

    public function test_an_empty_system_has_no_latest_invoice_to_show(): void
    {
        $this->assertSame(
            'لسه مفيش فواتير بيع في السيستم.',
            $this->textOf(InvoiceLookup::class),
        );
    }

    // ── الموردين والمستحق عليهم ───────────────────────────────────

    public function test_supplier_balance_reports_in_the_suppliers_own_currency(): void
    {
        $supplier = $this->supplier('Shenzhen Hua', 'USD');

        $this->purchase('P-2026-00001', now()->subDays(10), 1000, $supplier, 50);

        Payment::create([
            'type' => Payment::TYPE_DISBURSEMENT,
            'supplier_id' => $supplier->id,
            'amount' => 300,
            'currency' => 'USD',
            'exchange_rate' => 50,
            'method' => 'bank',
            'date' => now()->subDays(3)->toDateString(),
            'user_id' => $this->admin->id,
        ]);

        $output = $this->textOf(SupplierBalance::class, ['name' => 'Shenzhen']);

        $this->assertStringContainsString('إجمالي المشتريات: 1,000.00 $', $output);
        $this->assertStringContainsString('المدفوع له: 300.00 $', $output);
        $this->assertStringContainsString('المستحق عليه (إحنا عليه): 700.00 $', $output);
    }

    public function test_an_unknown_supplier_is_said_plainly(): void
    {
        $this->assertSame(
            'مفيش مورد اسمه يشبه «كريم».',
            $this->textOf(SupplierBalance::class, ['name' => 'كريم']),
        );
    }

    /** أرصدة بعملات مختلفة — الترتيب بالجنيه عشان المقارنة يبقى ليها معنى */
    public function test_top_payables_ranks_every_currency_on_one_scale(): void
    {
        $china = $this->supplier('Shenzhen Hua', 'USD');
        $turkey = $this->supplier('Anadolu Gida', 'TRY');

        // 1,000 دولار × 50 = 50,000 ج.م
        $this->purchase('P-2026-00001', now()->subDays(10), 1000, $china, 50);
        // 20,000 ليرة × 1.5 = 30,000 ج.م
        $this->purchase('P-2026-00002', now()->subDays(8), 20000, $turkey, 1.5);

        $output = $this->textOf(TopPayables::class);

        $this->assertStringContainsString('إجمالي المستحق لكل الموردين: 80,000.00 ج.م', $output);
        $this->assertStringContainsString('1,000.00 $', $output);
        $this->assertStringContainsString('20,000.00 ₺', $output);

        // الدولار أكبر بالجنيه، فهو الأول
        $this->assertLessThan(
            mb_strpos($output, 'Anadolu Gida'),
            mb_strpos($output, 'Shenzhen Hua'),
        );
    }

    public function test_nothing_owed_to_suppliers_is_said_plainly(): void
    {
        $this->supplier('Shenzhen Hua', 'USD');

        $this->assertSame(
            'مفيش مستحقات على الشركة لأي مورد — كله متسدّد.',
            $this->textOf(TopPayables::class),
        );
    }

    // ── ملخّص المشتريات ───────────────────────────────────────────

    public function test_the_purchases_summary_totals_every_currency_in_pounds(): void
    {
        $china = $this->supplier('Shenzhen Hua', 'USD');
        $turkey = $this->supplier('Anadolu Gida', 'TRY');

        $this->purchase('P-2026-00001', now()->subDays(10), 1000, $china, 50);
        $this->purchase('P-2026-00002', now()->subDays(8), 20000, $turkey, 1.5);

        $output = $this->textOf(PurchasesSummary::class);

        // 50,000 + 30,000
        $this->assertStringContainsString('الإجمالي: 80,000.00 ج.م', $output);
        $this->assertStringContainsString('عدد الفواتير: 2', $output);

        // والتقسيم بالعملة بيبان لما يبقى في أكتر من واحدة
        $this->assertStringContainsString('التقسيم بالعملة:', $output);
        $this->assertStringContainsString('20,000.00 ₺', $output);
    }

    /** عملة واحدة = الجدول هو هو، فالتقسيم بيتشال */
    public function test_a_single_currency_needs_no_breakdown(): void
    {
        $supplier = $this->supplier('مصنع المحلة', 'EGP');

        $this->purchase('P-2026-00001', now()->subDays(3), 5000, $supplier, 1);

        $output = $this->textOf(PurchasesSummary::class);

        $this->assertStringContainsString('الإجمالي: 5,000.00 ج.م', $output);
        $this->assertStringNotContainsString('التقسيم بالعملة:', $output);
    }

    public function test_a_period_without_purchases_is_said_plainly(): void
    {
        $output = $this->textOf(PurchasesSummary::class, [
            'from' => '2026-01-01',
            'to' => '2026-01-31',
        ]);

        $this->assertSame(
            'لسه مفيش فواتير شراء مؤكّدة من 2026-01-01 إلى 2026-01-31.',
            $output,
        );
    }

    // ── التوجيه: أسئلة العرض بتوصل لأدواتها ───────────────────────

    /**
     * @param  array<int, string>  $domains
     * @param  array<int, string>  $expected
     */
    #[DataProvider('demoQuestions')]
    public function test_a_demo_question_reaches_its_tools(
        string $question,
        array $domains,
        array $expected,
    ): void {
        $fake = Prism::fake([
            $this->routedTo(...$domains),
            TextResponseFake::make()->withText('تمام.'),
        ]);

        $this->actingAs($this->admin)
            ->postJson('/ai/chat', ['message' => $question])
            ->assertOk();

        $fake->assertRequest(function (array $requests) use ($expected): void {
            $names = array_map(fn ($tool) => $tool->name(), $requests[1]->tools());

            foreach ($expected as $tool) {
                $this->assertContains($tool, $names);
            }
        });
    }

    /**
     * @return array<string, array{string, array<int, string>, array<int, string>}>
     */
    public static function demoQuestions(): array
    {
        return [
            'آخر فاتورة بيع' => [
                'آخر فاتورة بيع',
                ['sales'],
                ['recent-invoices', 'invoice-lookup'],
            ],
            'تفاصيل فاتورة برقمها' => [
                'تفاصيل فاتورة S-2026-00001',
                ['sales'],
                ['invoice-lookup'],
            ],
            'المستحق للموردين' => [
                'إحنا علينا كام للموردين؟',
                ['purchasing'],
                // `party-info` بقت بدل `supplier-balance` في المحادثة —
                // بترجّع نفس الرصيد وزيادة التليفون وآخر فاتورة وآخر دفعة
                ['top-payables', 'party-info'],
            ],
            'مشتريات الشهر' => [
                'مشترياتنا الشهر ده كام؟',
                ['purchasing'],
                ['purchases-summary'],
            ],
        ];
    }

    /** «إحنا علينا كام؟» سؤال إداري برضه — والمدير بيسأله من الصورة الكبيرة */
    public function test_the_management_domain_reaches_the_payables_too(): void
    {
        $fake = Prism::fake([
            $this->routedTo('admin'),
            TextResponseFake::make()->withText('تمام.'),
        ]);

        $this->actingAs($this->admin)
            ->postJson('/ai/chat', ['message' => 'إحنا علينا كام للموردين؟'])
            ->assertOk();

        $fake->assertRequest(function (array $requests): void {
            $names = array_map(fn ($tool) => $tool->name(), $requests[1]->tools());

            $this->assertContains('top-payables', $names);
            $this->assertContains('purchases-summary', $names);
        });
    }

    /** المندوب مابيشوفش حسابات الموردين */
    public function test_a_sales_user_never_reaches_the_suppliers_money(): void
    {
        $fake = Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText('تمام.'),
        ]);

        $this->actingAs($this->salesUser())
            ->postJson('/ai/chat', ['message' => 'إحنا علينا كام للموردين؟'])
            ->assertOk();

        $fake->assertRequest(function (array $requests): void {
            $names = array_map(fn ($tool) => $tool->name(), $requests[1]->tools());

            $this->assertNotContains('top-payables', $names);
            $this->assertNotContains('supplier-balance', $names);
            $this->assertNotContains('purchases-summary', $names);
        });
    }

    // ── القاعدة في التعليمات، والأسئلة في اللوحة ──────────────────

    /** «مفيش بيانات» مش «مفيش أداة» — القاعدة بتتبعت مع كل سؤال */
    public function test_the_empty_result_rule_is_in_the_prompt(): void
    {
        $fake = Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText('تمام.'),
        ]);

        $this->actingAs($this->admin)
            ->postJson('/ai/chat', ['message' => 'آخر فاتورة بيع']);

        $fake->assertRequest(function (array $requests): void {
            $system = collect($requests[1]->systemPrompts())
                ->map(fn ($prompt) => $prompt->content)
                ->implode("\n");

            $this->assertStringContainsString('مفيش بيانات، مش مفيش أداة', $system);
            $this->assertStringContainsString('لسه مفيش فواتير بيع في السيستم', $system);

            // ومع القاعدة الجديدة التعليمات فضلت قصيرة — نفس السقف
            // اللي في `AskSystemTest`، وهناك مكتوب ليه اتحرّك
            $this->assertLessThan(2400, mb_strlen($system));
        });
    }

    public function test_the_new_questions_are_offered_in_the_panel(): void
    {
        $starters = app(AgentRegistry::class)->startersFor($this->admin, limit: 20);

        $this->assertContains('هاتلي آخر فاتورة بيع اتعملت', $starters);
        $this->assertContains('إحنا علينا كام للموردين؟', $starters);
        $this->assertContains('مشترياتنا الشهر ده كام؟', $starters);
    }

    /** المندوب مابيشوفش سؤال الموردين في اللوحة أصلاً */
    public function test_a_sales_user_is_never_offered_the_suppliers_question(): void
    {
        $starters = app(AgentRegistry::class)->startersFor($this->salesUser(), limit: 20);

        $this->assertNotContains('إحنا علينا كام للموردين؟', $starters);
    }

    // ── مساعدات ───────────────────────────────────────────────────

    /**
     * ناتج أداة كنص.
     *
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function textOf(string $tool, array $arguments = []): string
    {
        return trim((string) app($tool)->handle(new Request($arguments))->content());
    }

    private function supplier(string $name, string $currency): Supplier
    {
        return Supplier::create([
            'name' => $name,
            'currency' => $currency,
            'country' => $currency === 'USD' ? 'الصين' : 'تركيا',
            'opening_balance' => 0,
        ]);
    }

    /** فاتورة بيع مؤكّدة بسطر واحد */
    private function sale(string $number, mixed $date, float $total, ?Customer $customer = null): Invoice
    {
        $invoice = Invoice::create([
            'type' => Invoice::TYPE_SALE,
            'number' => $number,
            'customer_id' => ($customer ?? $this->customer)->id,
            'warehouse_id' => $this->warehouse->id,
            'user_id' => $this->admin->id,
            'date' => $date->toDateString(),
            'status' => Invoice::STATUS_CONFIRMED,
            'subtotal' => $total,
            'total' => $total,
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'product_id' => $this->product->id,
            'quantity' => 1,
            'unit_price' => $total,
            'total' => $total,
        ]);

        return $invoice;
    }

    /** فاتورة شراء مؤكّدة بعملة المورد */
    private function purchase(
        string $number,
        mixed $date,
        float $total,
        ?Supplier $supplier = null,
        float $rate = 1,
    ): Invoice {
        $supplier ??= $this->supplier('مصنع المحلة', 'EGP');

        $invoice = Invoice::create([
            'type' => Invoice::TYPE_PURCHASE,
            'number' => $number,
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'user_id' => $this->admin->id,
            'date' => $date->toDateString(),
            'status' => Invoice::STATUS_CONFIRMED,
            'currency' => $supplier->currency,
            'exchange_rate' => $rate,
            'subtotal' => $total,
            'total' => $total,
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'product_id' => $this->product->id,
            'quantity' => 1,
            'unit_price' => $total,
            'total' => $total,
        ]);

        return $invoice;
    }
}
