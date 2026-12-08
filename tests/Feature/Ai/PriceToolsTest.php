<?php

namespace Tests\Feature\Ai;

use App\Ai\Agents\PurchasingAgent;
use App\Ai\Agents\SalesAgent;
use App\Mcp\Tools\CheapestSupplier;
use App\Mcp\Tools\ProductPriceHistory;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Tests\TestCase;

/**
 * أدوات الأسعار في المحادثة.
 *
 * «أرخص مورد للماسورة مين؟» كان بيرجع «مفيش أداة» — المعلومة موجودة
 * في الفواتير، بس محدش كان بيقدر يسألها من غير ما يفتح التقرير بنفسه.
 *
 * الأداة بتحسب في PHP والاختبار بيتأكد من الحساب نفسه، مش من كلام
 * الموديل.
 */
class PriceToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouse;

    private Supplier $turkish;

    private Supplier $chinese;

    private Product $pipe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->admin();
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);

        $this->turkish = Supplier::create(['name' => 'مورد تركي', 'currency' => 'USD']);
        $this->chinese = Supplier::create(['name' => 'مورد صيني', 'currency' => 'USD']);

        $this->pipe = Product::create([
            'sku' => 'PIPE-1', 'name' => 'ماسورة بلاستيك', 'unit' => 'متر',
            'purchase_price' => 100, 'average_cost' => 100, 'sale_price' => 150, 'min_stock' => 0,
        ]);
    }

    // ── أرخص مورد ─────────────────────────────────────────────────

    /**
     * السؤال اللي الأداة دي اتعملت عشانه: «أرخص مورد للماسورة مين؟»
     *
     * التركي بـ 4 دولار ومعاه شحن، والصيني بـ 4.2 من غير — فالصيني
     * أرخص واصل بالجنيه رغم إن سعره المكتوب أعلى.
     */
    public function test_it_names_the_cheapest_supplier_by_landed_cost(): void
    {
        $this->purchase($this->turkish, 100, 4, shipping: 2_000);
        $this->purchase($this->chinese, 100, 4.2);

        $text = $this->textOf(CheapestSupplier::class, ['product' => 'ماسورة']);

        $this->assertStringContainsString('مورد صيني', $text);
        $this->assertStringContainsString('210.00', $text);
        // السعر الأصلي بعملته لازم يبان — الوكيل مش المفروض يحوّل بنفسه
        $this->assertStringContainsString('$', $text);
    }

    /** الأغلى بيبان كمان، وإلا مفيش مقارنة — في رقم واحد بس */
    public function test_it_lists_every_supplier_not_just_the_cheapest(): void
    {
        $this->purchase($this->turkish, 100, 4, shipping: 2_000);
        $this->purchase($this->chinese, 100, 4.2);

        $text = $this->textOf(CheapestSupplier::class, ['product' => 'ماسورة']);

        $this->assertStringContainsString('مورد تركي', $text);
        $this->assertStringContainsString('220.00', $text);
    }

    /** الرقم الناقص بيتقال إنه ناقص — مش بيتصدّر كأنه مقارنة كاملة */
    public function test_it_warns_when_a_landed_cost_is_estimated(): void
    {
        $invoice = $this->purchase($this->turkish, 100, 4, shipping: 2_000);
        $invoice->movements()->delete();

        $text = $this->textOf(CheapestSupplier::class, ['product' => 'ماسورة']);

        $this->assertStringContainsString('تقدير', $text);
    }

    public function test_it_says_so_in_arabic_when_the_product_was_never_bought(): void
    {
        $text = $this->textOf(CheapestSupplier::class, ['product' => 'حاجة مش موجودة']);

        $this->assertStringContainsString('مفيش', $text);
        $this->assertStringNotContainsString('Exception', $text);
    }

    // ── آخر الأسعار ───────────────────────────────────────────────

    public function test_the_price_history_tool_reports_the_last_price_per_party(): void
    {
        $walid = Customer::create([
            'name' => 'وليد عبد العظيم', 'price_tier' => 'sale', 'credit_limit' => 1_000_000,
        ]);

        $this->sale($walid, 10, 150);
        $this->purchase($this->turkish, 100, 4);

        $text = $this->textOf(ProductPriceHistory::class, ['product' => 'ماسورة']);

        $this->assertStringContainsString('وليد عبد العظيم', $text);
        $this->assertStringContainsString('150.00', $text);
        $this->assertStringContainsString('مورد تركي', $text);
    }

    public function test_the_price_history_tool_is_quiet_about_unknown_products(): void
    {
        $text = $this->textOf(ProductPriceHistory::class, ['product' => 'حاجة مش موجودة']);

        $this->assertStringContainsString('مفيش', $text);
    }

    // ── التسجيل ───────────────────────────────────────────────────

    /** أداة مش مسجّلة على وكيل = أداة المحادثة مش شايفاها */
    public function test_the_purchasing_agent_can_reach_both_tools(): void
    {
        $tools = app(PurchasingAgent::class)->toolClasses();

        $this->assertContains(CheapestSupplier::class, $tools);
        $this->assertContains(ProductPriceHistory::class, $tools);
    }

    /** البيع محتاج آخر الأسعار قبل ما يسعّر، بس مالوش دعوة بالموردين */
    public function test_the_sales_agent_reaches_the_price_history_only(): void
    {
        $tools = app(SalesAgent::class)->toolClasses();

        $this->assertContains(ProductPriceHistory::class, $tools);
        $this->assertNotContains(CheapestSupplier::class, $tools);
    }

    // ── مساعدات ───────────────────────────────────────────────────

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function textOf(string $tool, array $arguments = []): string
    {
        return trim((string) app($tool)->handle(new Request($arguments))->content());
    }

    private function purchase(
        Supplier $supplier,
        float $quantity,
        float $price,
        float $shipping = 0,
    ): Invoice {
        return app(PurchaseService::class)->createPurchase([
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => $supplier->currency,
            'exchange_rate' => 50,
            'shipping_cost' => $shipping,
            'items' => [
                ['product_id' => $this->pipe->id, 'quantity' => $quantity, 'unit_price' => $price],
            ],
        ], $this->admin);
    }

    private function sale(Customer $customer, float $quantity, float $price): Invoice
    {
        $total = $quantity * $price;

        $invoice = Invoice::create([
            'type' => Invoice::TYPE_SALE,
            'number' => 'S-2026-00001',
            'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouse->id,
            'user_id' => $this->admin->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'subtotal' => $total,
            'discount' => 0,
            'tax' => 0,
            'total' => $total,
            'paid' => 0,
            'status' => Invoice::STATUS_CONFIRMED,
        ]);

        $invoice->items()->create([
            'product_id' => $this->pipe->id,
            'quantity' => $quantity,
            'unit_price' => $price,
            'discount' => 0,
            'total' => $total,
        ]);

        return $invoice;
    }
}
