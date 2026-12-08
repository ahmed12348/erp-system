<?php

namespace Tests\Feature\Erp;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExportBuilder;
use App\Services\PriceReportService;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * تقريرَي الأسعار: «آخر الأسعار» و«مقارنة أسعار الموردين».
 *
 * السؤال اللي بيتسأل قبل كل طلبية: «الماسورة دي بناخدها بكام، ومن
 * مين أرخص؟». الإجابة موجودة في الفواتير، بس متفرّقة على عشرات
 * المستندات — والتقريرين دول بيجمّعوها في سطر واحد لكل صنف.
 *
 * المقارنة بتتعمل على **التكلفة الواصلة بالجنيه** مش على السعر
 * المكتوب: مورد بـ 4 دولار وشحنه غالي ممكن يطلع أغلى من مورد بـ 4.5
 * جنبك — والسعر المكتوب لوحده بيقول العكس.
 */
class PriceReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouse;

    private Customer $walid;

    private Customer $other;

    private Supplier $turkish;

    private Supplier $chinese;

    private Product $pipe;

    private Product $elbow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->admin();
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);

        $this->walid = Customer::create([
            'name' => 'وليد عبد العظيم', 'price_tier' => 'sale', 'credit_limit' => 1_000_000,
        ]);
        $this->other = Customer::create([
            'name' => 'تاجر تاني', 'price_tier' => 'sale', 'credit_limit' => 1_000_000,
        ]);

        $this->turkish = Supplier::create(['name' => 'مورد تركي', 'currency' => 'USD']);
        $this->chinese = Supplier::create(['name' => 'مورد صيني', 'currency' => 'USD']);

        $this->pipe = Product::create([
            'sku' => 'PIPE-1', 'name' => 'ماسورة بلاستيك', 'unit' => 'متر',
            'purchase_price' => 100, 'average_cost' => 100, 'sale_price' => 150, 'min_stock' => 0,
        ]);
        $this->elbow = Product::create([
            'sku' => 'ELB-1', 'name' => 'كوع نحاس', 'unit' => 'قطعة',
            'purchase_price' => 40, 'average_cost' => 40, 'sale_price' => 70, 'min_stock' => 0,
        ]);
    }

    // ── آخر الأسعار ───────────────────────────────────────────────

    /**
     * آخر سعر بيع لكل تاجر على حدة.
     *
     * التاجر بيفتكر آخر سعر أخده، والفاتورة اللي بسعر أعلى من غير سبب
     * بترجع مشكلة — فالتقرير بيدّي السعر لكل تاجر، مش سعر واحد للصنف.
     */
    public function test_it_reports_the_last_sale_price_for_each_trader(): void
    {
        $this->sale('S-2026-00001', Carbon::today()->subDays(10), $this->walid, $this->pipe, 10, 140);
        $this->sale('S-2026-00002', Carbon::today()->subDays(2), $this->walid, $this->pipe, 10, 150);
        $this->sale('S-2026-00003', Carbon::today()->subDays(5), $this->other, $this->pipe, 10, 145);

        $parties = $this->partiesOf($this->pipeRow(), 'sale');

        $this->assertCount(2, $parties);

        $walid = $this->partyNamed($parties, 'وليد عبد العظيم');
        $this->assertSame(150.0, $walid['price']);
        $this->assertSame('S-2026-00002', $walid['number']);

        $this->assertSame(145.0, $this->partyNamed($parties, 'تاجر تاني')['price']);
    }

    /** المسودة مش بيعة حصلت — السعر اللي فيها مابيتحسبش */
    public function test_a_draft_invoice_never_sets_the_last_price(): void
    {
        $this->sale('S-2026-00001', Carbon::today()->subDays(5), $this->walid, $this->pipe, 10, 150);
        $this->sale(
            'S-2026-00002', Carbon::today(), $this->walid, $this->pipe, 10, 999,
            status: Invoice::STATUS_DRAFT,
        );

        $parties = $this->partiesOf($this->pipeRow(), 'sale');

        $this->assertSame(150.0, $this->partyNamed($parties, 'وليد عبد العظيم')['price']);
    }

    /**
     * السعر الصافي بعد خصم البند — ده الرقم اللي اتعامل بيه فعلاً.
     *
     * السعر المكتوب من غير الخصم بيكذب على اللي بيقارن: 150 بخصم 100
     * على 10 أمتار يعني 140 للمتر، والتاجر مستني 140 مش 150.
     */
    public function test_the_price_is_net_of_the_line_discount(): void
    {
        $this->sale(
            'S-2026-00001', Carbon::today(), $this->walid, $this->pipe, 10, 150,
            discount: 100,
        );

        $parties = $this->partiesOf($this->pipeRow(), 'sale');

        $this->assertSame(140.0, $this->partyNamed($parties, 'وليد عبد العظيم')['price']);
    }

    /** الشراء والبيع على نفس الصنف بيتعرضوا تحته مع بعض */
    public function test_it_reports_the_last_purchase_price_for_each_supplier(): void
    {
        $this->purchase($this->turkish, Carbon::today()->subDays(3), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4],
        ], rate: 50);

        $row = $this->pipeRow();
        $purchases = $this->partiesOf($row, 'purchase');

        $this->assertCount(1, $purchases);
        $this->assertSame('مورد تركي', $purchases[0]['party']);
        $this->assertSame(4.0, $purchases[0]['price']);
        $this->assertSame('USD', $purchases[0]['currency']);
        $this->assertSame(200.0, $purchases[0]['priceEgp']);
    }

    /** الصنف اللي ماتباعش وماتشتراش عمره ما بيظهر — سطر فاضي مش معلومة */
    public function test_a_product_with_no_history_is_left_out(): void
    {
        $this->sale('S-2026-00001', Carbon::today(), $this->walid, $this->pipe, 10, 150);

        $skus = array_column($this->lastPrices()['rows'], 'sku');

        $this->assertSame(['PIPE-1'], $skus);
    }

    public function test_the_search_narrows_by_product_name_or_sku(): void
    {
        $this->sale('S-2026-00001', Carbon::today(), $this->walid, $this->pipe, 10, 150);
        $this->sale('S-2026-00002', Carbon::today(), $this->walid, $this->elbow, 10, 70);

        $this->assertSame(['ELB-1'], array_column($this->lastPrices('كوع')['rows'], 'sku'));
        $this->assertSame(['PIPE-1'], array_column($this->lastPrices('PIPE')['rows'], 'sku'));
    }

    /** فلتر التاجر بيشيل سطور باقي الأطراف، ومعاها الأصناف اللي فضيت */
    public function test_the_trader_filter_keeps_only_that_traders_lines(): void
    {
        $this->sale('S-2026-00001', Carbon::today(), $this->walid, $this->pipe, 10, 150);
        $this->sale('S-2026-00002', Carbon::today(), $this->other, $this->elbow, 10, 70);

        $report = $this->lastPrices(customerId: $this->walid->id);

        $this->assertSame(['PIPE-1'], array_column($report['rows'], 'sku'));
        $this->assertCount(1, $report['rows'][0]['parties']);
    }

    public function test_the_supplier_filter_keeps_only_that_suppliers_lines(): void
    {
        $this->sale('S-2026-00001', Carbon::today(), $this->walid, $this->pipe, 10, 150);
        $this->purchase($this->turkish, Carbon::today(), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4],
        ], rate: 50);

        $report = $this->lastPrices(supplierId: $this->turkish->id);
        $parties = $report['rows'][0]['parties'];

        // البيع بره: الفلتر على مورد، فسطور البيع مالهاش علاقة
        $this->assertCount(1, $parties);
        $this->assertSame('purchase', $parties[0]['type']);
    }

    // ── مقارنة أسعار الموردين ─────────────────────────────────────

    /**
     * الأرخص بالتكلفة الواصلة، مش بالسعر المكتوب.
     *
     * التركي بـ 4 دولار ومعاه شحن 2,000 جنيه على 100 متر => 200 + 20 =
     * 220. الصيني بـ 4.2 دولار من غير مصاريف => 210. السعر المكتوب
     * بيقول التركي أرخص، والتكلفة الواصلة بتقول الصيني — والتانية هي
     * اللي بتتدفع.
     */
    public function test_the_cheapest_supplier_is_decided_by_landed_cost(): void
    {
        $this->purchase($this->turkish, Carbon::today()->subDays(5), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4],
        ], rate: 50, shipping: 2_000);

        $this->purchase($this->chinese, Carbon::today()->subDays(3), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4.2],
        ], rate: 50);

        $suppliers = $this->comparisonRow()['suppliers'];

        // الأرخص بيتصدّر القايمة
        $this->assertSame('مورد صيني', $suppliers[0]['name']);
        $this->assertTrue($suppliers[0]['cheapest']);
        $this->assertSame(210.0, $suppliers[0]['landed']);

        $this->assertSame('مورد تركي', $suppliers[1]['name']);
        $this->assertFalse($suppliers[1]['cheapest']);
        $this->assertSame(220.0, $suppliers[1]['landed']);
    }

    /** السعر الأصلي وسعر الصرف بيفضلوا على السطر جنب الواصل بالجنيه */
    public function test_each_supplier_row_keeps_the_original_currency_and_rate(): void
    {
        $this->purchase($this->turkish, Carbon::today(), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4],
        ], rate: 50);

        $supplier = $this->comparisonRow()['suppliers'][0];

        $this->assertSame(4.0, $supplier['lastPrice']);
        $this->assertSame('USD', $supplier['currency']);
        $this->assertSame(50.0, $supplier['rate']);
    }

    /**
     * المتوسط مرجّح بالكمية، مش متوسط حسابي للفواتير.
     *
     * شحنة 10 متر بـ 300 وشحنة 100 متر بـ 200: المتوسط الحسابي 250،
     * والمرجّح 209.09 — والتاني هو اللي بيوصف الفلوس اللي اتدفعت
     * فعلاً. فاتورة صغيرة غالية ماتقلبش وصف المورد كله.
     */
    public function test_the_average_is_weighted_by_quantity(): void
    {
        $this->purchase($this->turkish, Carbon::today()->subDays(30), [
            ['product_id' => $this->pipe->id, 'quantity' => 10, 'unit_price' => 6],
        ], rate: 50);

        $this->purchase($this->turkish, Carbon::today()->subDays(2), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4],
        ], rate: 50);

        $supplier = $this->comparisonRow()['suppliers'][0];

        // (10×300 + 100×200) ÷ 110
        $this->assertSame(209.09, $supplier['averageLanded']);
        // وآخر سعر فضل آخر سعر — المتوسط مابيحلّش محله
        $this->assertSame(200.0, $supplier['landed']);
    }

    /** تاريخ المورد على الصنف — الأحدث الأول، عشان السطر يتفتح ويبان */
    public function test_each_supplier_carries_its_purchase_history_newest_first(): void
    {
        $this->purchase($this->turkish, Carbon::today()->subDays(30), [
            ['product_id' => $this->pipe->id, 'quantity' => 10, 'unit_price' => 3.95],
        ], rate: 48);

        $this->purchase($this->turkish, Carbon::today()->subDays(2), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4],
        ], rate: 50);

        $history = $this->comparisonRow()['suppliers'][0]['purchases'];

        $this->assertCount(2, $history);
        $this->assertSame(4.0, $history[0]['price']);
        $this->assertSame(50.0, $history[0]['rate']);
        $this->assertSame(200.0, $history[0]['landed']);
        $this->assertSame(3.95, $history[1]['price']);
        $this->assertSame(189.6, $history[1]['landed']);
    }

    /**
     * الشراء اللي مالوش حركة مخزون بيتعلّم «تقديري».
     *
     * بضاعة اتسجّلت قبل ما خانات المصاريف تبقى موجودة، أو اتظبطت من
     * برّه فاتورة شراء، مالهاش تكلفة واصلة متسجّلة — فبنحسبها بالسعر ×
     * سعر الصرف. الرقم ده ناقص المصاريف، فمينفعش يتصدّر «الأرخص» من
     * غير ما حد ياخد باله.
     */
    public function test_a_purchase_with_no_recorded_landed_cost_is_flagged_as_estimated(): void
    {
        $invoice = $this->purchase($this->turkish, Carbon::today(), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4],
        ], rate: 50, shipping: 2_000);

        // بضاعة من قبل التكلفة الواصلة: الفاتورة موجودة والحركة لأ
        $invoice->movements()->delete();

        $supplier = $this->comparisonRow()['suppliers'][0];

        $this->assertTrue($supplier['estimated']);
        // 4 × 50 — من غير نصيب الشحن، لأنه مش متسجّل
        $this->assertSame(200.0, $supplier['landed']);
    }

    public function test_a_complete_landed_cost_is_not_flagged(): void
    {
        $this->purchase($this->turkish, Carbon::today(), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4],
        ], rate: 50, shipping: 2_000);

        $this->assertFalse($this->comparisonRow()['suppliers'][0]['estimated']);
    }

    /** المبيعات مالهاش مكان في مقارنة الموردين */
    public function test_the_comparison_ignores_sales(): void
    {
        $this->sale('S-2026-00001', Carbon::today(), $this->walid, $this->pipe, 10, 150);

        $this->assertSame([], $this->comparison()['rows']);
    }

    // ── الشاشة والتحميل ───────────────────────────────────────────

    public function test_both_reports_render_on_screen_with_their_party_filters(): void
    {
        $this->sale('S-2026-00001', Carbon::today(), $this->walid, $this->pipe, 10, 150);

        $this->actingAs($this->admin)
            ->get('/reports?report=last_prices&supplierId='.$this->turkish->id)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                // التقرير المجهول بيقع على «period» — فالتأكيد على الاسم
                // هو اللي بيثبت إن التقرير الجديد اتسجّل فعلاً
                ->where('report', 'last_prices')
                ->where('filters.supplierId', $this->turkish->id)
                // قوايم الأطراف بتوصل للشاشة عشان المنتقي يتملى
                ->has('parties.suppliers', 2)
                ->has('parties.customers', 2)
            );

        $this->actingAs($this->admin)
            ->get('/reports?report=supplier_prices&search=ماسورة')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report', 'supplier_prices')
                ->where('filters.search', 'ماسورة')
            );
    }

    /**
     * التحميل بصفوف حقيقية — مش بتقرير فاضي.
     *
     * التقرير الفاضي بيعدّي على أي غلط في بناء السطر: ده بالظبط اللي
     * خلّى تقرير الأصناف يرجّع 500 على السيرفر وهو عدّي في الاختبارات.
     */
    public function test_both_reports_download_with_real_rows(): void
    {
        $this->sale('S-2026-00001', Carbon::today(), $this->walid, $this->pipe, 10, 150);
        $this->purchase($this->turkish, Carbon::today(), [
            ['product_id' => $this->pipe->id, 'quantity' => 100, 'unit_price' => 4],
        ], rate: 50, shipping: 2_000);

        foreach (['last_prices', 'supplier_prices'] as $report) {
            $pdf = $this->actingAs($this->admin)
                ->get("/exports/report?report={$report}")
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf')
                ->getContent();

            $this->assertStringStartsWith('%PDF-', $pdf, "تقرير {$report} ما اترسمش PDF");
            $this->assertGreaterThan(3_000, strlen($pdf), "PDF تقرير {$report} فاضي");

            $this->actingAs($this->admin)
                ->get("/exports/report?report={$report}&format=excel")
                ->assertOk();
        }
    }

    /** ورقة الطباعة بتقول إنها مفلترة بصنف، وإلا اللي بيستلمها يحسبها الكل */
    public function test_the_print_sheet_renders_for_both_reports(): void
    {
        foreach (['last_prices', 'supplier_prices'] as $report) {
            $this->actingAs($this->admin)
                ->get("/reports/print?report={$report}&search=ماسورة")
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('print/Report')
                    ->where('report', $report)
                );
        }
    }

    /** التقريرين لقطة لحظية — «آخر سعر» في فترة حاجة تانية خالص */
    public function test_both_reports_are_snapshots_with_no_period(): void
    {
        $this->assertContains('last_prices', ExportBuilder::SNAPSHOT_REPORTS);
        $this->assertContains('supplier_prices', ExportBuilder::SNAPSHOT_REPORTS);
    }

    // ── مساعدات ───────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function lastPrices(
        ?string $search = null,
        ?int $customerId = null,
        ?int $supplierId = null,
    ): array {
        return app(PriceReportService::class)->lastPrices($search, $customerId, $supplierId);
    }

    /**
     * @return array<string, mixed>
     */
    private function comparison(?string $search = null, ?int $supplierId = null): array
    {
        return app(PriceReportService::class)->supplierComparison($search, $supplierId);
    }

    /**
     * @return array<string, mixed>
     */
    private function pipeRow(): array
    {
        return $this->rowFor($this->lastPrices(), 'PIPE-1');
    }

    /**
     * @return array<string, mixed>
     */
    private function comparisonRow(): array
    {
        return $this->rowFor($this->comparison(), 'PIPE-1');
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function rowFor(array $report, string $sku): array
    {
        foreach ($report['rows'] as $row) {
            if ($row['sku'] === $sku) {
                return $row;
            }
        }

        $this->fail("مفيش سطر للصنف {$sku} في التقرير");
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function partiesOf(array $row, string $type): array
    {
        return array_values(array_filter(
            $row['parties'],
            fn (array $party): bool => $party['type'] === $type,
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $parties
     * @return array<string, mixed>
     */
    private function partyNamed(array $parties, string $name): array
    {
        foreach ($parties as $party) {
            if ($party['party'] === $name) {
                return $party;
            }
        }

        $this->fail("مفيش سطر للطرف {$name}");
    }

    private function sale(
        string $number,
        Carbon $date,
        Customer $customer,
        Product $product,
        float $quantity,
        float $price,
        float $discount = 0,
        string $status = Invoice::STATUS_CONFIRMED,
    ): Invoice {
        $total = round($quantity * $price - $discount, 2);

        $invoice = Invoice::create([
            'type' => Invoice::TYPE_SALE,
            'number' => $number,
            'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouse->id,
            'user_id' => $this->admin->id,
            'date' => $date->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'subtotal' => $total,
            'discount' => 0,
            'tax' => 0,
            'total' => $total,
            'paid' => 0,
            'status' => $status,
        ]);

        $invoice->items()->create([
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $price,
            'discount' => $discount,
            'total' => $total,
        ]);

        return $invoice;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function purchase(
        Supplier $supplier,
        Carbon $date,
        array $items,
        float $rate = 50,
        float $shipping = 0,
    ): Invoice {
        return app(PurchaseService::class)->createPurchase([
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => $date->toDateString(),
            'currency' => $supplier->currency,
            'exchange_rate' => $rate,
            'shipping_cost' => $shipping,
            'items' => $items,
        ], $this->admin);
    }
}
