<?php

namespace Tests\Feature\Erp;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CostingService;
use App\Services\InventoryService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * متوسط التكلفة المرجّح.
 *
 * القاعدة اللي كل حاجة هنا بتتأكد منها: التكلفة اللي النظام بيحسب بيها
 * الربح والتقييم هي **تكلفة البضاعة اللي على الرف**، مش سعر آخر شحنة.
 * تشتري 100 بـ 10 وبعدها 100 بـ 15، الـ 200 بتوعك بيتقيّموا بـ 12.5.
 */
class AverageCostTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $warehouse;

    private Supplier $supplier;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->admin();
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);
        $this->supplier = Supplier::create(['name' => 'مورد', 'currency' => 'EGP']);
        $this->customer = Customer::create([
            'name' => 'تاجر',
            'price_tier' => 'sale',
            'credit_limit' => 1_000_000,
        ]);
    }

    // ── المعادلة نفسها ────────────────────────────────────────────

    /** الحالة اللي الميزة كلها اتعملت عشانها */
    public function test_a_hundred_at_ten_then_a_hundred_at_fifteen_averages_to_twelve_point_five(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->buy($product, 100, 15);

        $this->assertSame(12.5, (float) $product->fresh()->average_cost);

        // وآخر تكلفة شراء فضلت 15 — الرقمين بيجاوبوا على سؤالين مختلفين
        $this->assertSame(15.0, (float) $product->fresh()->purchase_price);
    }

    /** الشحنة الأولى بتحط المتوسط، مش بتمزج مع صفر */
    public function test_the_first_purchase_sets_the_average(): void
    {
        $product = $this->product();

        $this->buy($product, 40, 7.5);

        $this->assertSame(7.5, (float) $product->fresh()->average_cost);
    }

    /** البيع بيخرج بالمتوسط، فمابيحركهوش */
    public function test_selling_does_not_move_the_average(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->buy($product, 100, 15);
        $this->sell($product, 150, 30);

        $this->assertSame(12.5, (float) $product->fresh()->average_cost);
    }

    /** حركة البيع بتتكتب بالمتوسط — ده اللي تقرير الربح بيقرا منه */
    public function test_a_sale_movement_carries_the_average_as_its_cost(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->buy($product, 100, 15);

        $invoice = $this->sell($product, 10, 30);

        $movement = StockMovement::where('reference_id', $invoice->id)
            ->where('product_id', $product->id)
            ->firstOrFail();

        $this->assertSame(12.5, (float) $movement->unit_cost);
        $this->assertSame(12.5, (float) $movement->average_cost_after);
    }

    /** الشراء التالت بيتمزج على اللي فاضل بعد البيع مش على اللي اتشرى كله */
    public function test_the_average_blends_against_the_remaining_balance(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);   // 100 @ 10 → المتوسط 10
        $this->sell($product, 50, 30);   // فاضل 50 @ 10
        $this->buy($product, 50, 20);    // (50×10 + 50×20) / 100 = 15

        $this->assertSame(15.0, (float) $product->fresh()->average_cost);
    }

    // ── التكلفة الواصلة ───────────────────────────────────────────

    /**
     * المتوسط بيتمزج بالتكلفة **الواصلة** — سعر البند × سعر الصرف +
     * نصيبه من الشحن والجمارك والتخليص.
     */
    public function test_the_average_uses_the_landed_cost_not_the_invoice_price(): void
    {
        $product = $this->product();

        /*
         * 100 قطعة × 10 دولار × سعر صرف 50 = 50,000 جنيه بضاعة،
         * ومصاريف 10,000 جنيه على بند واحد.
         * التكلفة الواصلة للوحدة = 500 + 100 = 600.
         */
        $this->actingAs($this->user)->post('/purchases', [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'USD',
            'exchange_rate' => 50,
            'shipping_cost' => 6_000,
            'customs_cost' => 3_000,
            'clearance_cost' => 1_000,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 100, 'unit_price' => 10],
            ],
        ])->assertRedirect();

        $this->assertSame(600.0, (float) $product->fresh()->average_cost);
        $this->assertSame(600.0, (float) $product->fresh()->purchase_price);
    }

    /** شحنتين بتكلفتين واصلتين مختلفتين بيتمزجوا بالواصل مش بسعر الفاتورة */
    public function test_two_landed_shipments_blend_on_their_landed_costs(): void
    {
        $product = $this->product();

        // 100 @ 600 واصل
        $this->buyLanded($product, 100, 10, rate: 50, expenses: 10_000);
        // 100 @ (10×50) + (20,000/100) = 700 واصل → المتوسط 650
        $this->buyLanded($product, 100, 10, rate: 50, expenses: 20_000);

        $this->assertSame(650.0, (float) $product->fresh()->average_cost);
    }

    // ── المرتجعات ─────────────────────────────────────────────────

    /**
     * مرتجع الشراء بيطلّع البضاعة بتكلفة شرائها هي، فاللي فاضل بيرجع
     * لتكلفته الحقيقية.
     */
    public function test_a_purchase_return_takes_the_shipment_cost_back_out(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $expensive = $this->buy($product, 100, 15);

        $this->assertSame(12.5, (float) $product->fresh()->average_cost);

        $this->actingAs($this->user)->post("/invoices/{$expensive->id}/return", [
            'date' => Carbon::today()->toDateString(),
            'return_reason' => 'damaged',
            'items' => [['product_id' => $product->id, 'quantity' => 100]],
        ])->assertRedirect();

        // الـ 100 الغالية راحت — فاضل 100 بـ 10
        $this->assertSame(10.0, (float) $product->fresh()->average_cost);
        $this->assertSame(100.0, app(InventoryService::class)->stockFor($product->id));
    }

    /** مرتجع البيع بيرجّع البضاعة بالتكلفة اللي خرجت بيها، فالمتوسط بيرجع زي ما كان */
    public function test_a_sale_return_restores_the_average(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->buy($product, 100, 15);

        $sale = $this->sell($product, 100, 40);
        $this->assertSame(12.5, (float) $product->fresh()->average_cost);

        $this->actingAs($this->user)->post("/invoices/{$sale->id}/return", [
            'date' => Carbon::today()->toDateString(),
            'return_reason' => 'damaged',
            'items' => [['product_id' => $product->id, 'quantity' => 100]],
        ])->assertRedirect();

        $this->assertSame(12.5, (float) $product->fresh()->average_cost);
        $this->assertSame(200.0, app(InventoryService::class)->stockFor($product->id));
    }

    // ── أذون المخزن ───────────────────────────────────────────────

    /** إذن الإضافة بتكلفة بيتمزج زي أي وارد */
    public function test_an_addition_adjustment_blends_into_the_average(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->approvedAdjustment($product, 'addition', 100, 20);

        $this->assertSame(15.0, (float) $product->fresh()->average_cost);
    }

    /** إذن الخصم بيطلّع بالمتوسط، فمابيحركهوش */
    public function test_a_deduction_adjustment_leaves_the_average_alone(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->buy($product, 100, 15);
        $this->approvedAdjustment($product, 'deduction', 50);

        $this->assertSame(12.5, (float) $product->fresh()->average_cost);
    }

    // ── المتوسط في التقييم والربح ─────────────────────────────────

    /** تقييم المخزون بالمتوسط مش بآخر شحنة */
    public function test_inventory_is_valued_at_the_average(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->buy($product, 100, 15);

        // بآخر سعر شراء كانت هتبقى 3,000 — وده الرقم الغلط اللي اتصلّح
        $this->assertSame(2_500.0, app(InventoryService::class)->inventoryValue());
    }

    /** الربح بيتحسب بالمتوسط */
    public function test_profit_uses_the_average_cost(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->buy($product, 100, 15);
        $this->sell($product, 100, 20);

        $row = app(ReportService::class)
            ->salesByProduct(
                Carbon::today()->subMonth()->toDateString(),
                Carbon::today()->toDateString(),
            )
            ->firstOrFail();

        // بيع 2,000 ناقص تكلفة 1,250 = 750
        $this->assertSame(2_000.0, (float) $row->revenue);
        $this->assertSame(750.0, $row->profit);
    }

    // ── الشاشة ────────────────────────────────────────────────────

    /** شاشة الصنف بتعرض المتوسط وآخر تكلفة وتاريخ التكلفة */
    public function test_the_product_page_shows_both_costs_and_a_cost_history(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->buy($product, 100, 15);

        $this->actingAs($this->user)
            ->get("/inventory/{$product->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('product.averageCost', 12.5)
                ->where('product.lastCost', 15)
                ->where('product.value', 2_500)
                // سطرين: الشحنة اللي حطت 10، واللي رفعته لـ 12.5
                ->has('costHistory', 2)
                ->where('costHistory.0.after', 12.5)
                ->where('costHistory.0.before', 10)
            );
    }

    // ── أمر إعادة الحساب ──────────────────────────────────────────

    /**
     * الأصناف القديمة — اللي حركاتها اتكتبت قبل العمود — بيتحسب
     * متوسطها من تاريخها مش بيتحط صفر.
     */
    public function test_the_recompute_command_rebuilds_the_average_from_history(): void
    {
        $product = $this->product();

        // حركات خام زي اللي كانت بتتكتب قبل `CostingService`
        $this->rawMovement($product, 100, 10, '-10 days');
        $this->rawMovement($product, 100, 15, '-9 days');
        $this->rawMovement($product, -50, 15, '-8 days');

        $product->forceFill(['average_cost' => 0])->save();

        Artisan::call('erp:recompute-costs');

        $this->assertSame(12.5, (float) $product->fresh()->average_cost);
    }

    /** المنصرف القديم بيتعاد بالمتوسط الجاري، مش بالتكلفة الغلط المكتوبة عليه */
    public function test_the_recompute_ignores_the_stale_cost_written_on_old_issues(): void
    {
        $product = $this->product();

        $this->rawMovement($product, 100, 10, '-10 days');
        $this->rawMovement($product, 100, 15, '-9 days');
        // حركة بيع قديمة مكتوب عليها آخر سعر شراء (15) — وده الغلط
        $this->rawMovement($product, -100, 15, '-8 days');
        $this->rawMovement($product, 100, 20, '-7 days');

        Artisan::call('erp:recompute-costs');

        /*
         * لو قرينا الـ 15 المكتوبة على البيع كان المتوسط هيطلع 17.5.
         * الصح: 200 @ 12.5، يخرج 100 بالمتوسط → 100 @ 12.5،
         * يدخل 100 @ 20 → (1,250 + 2,000) / 200 = 16.25.
         */
        $this->assertSame(16.25, (float) $product->fresh()->average_cost);
    }

    /** حركات من غير تكلفة بترجع لتكلفة الشراء المكتوبة على الصنف */
    public function test_costless_movements_fall_back_to_the_product_purchase_price(): void
    {
        $product = $this->product(cost: 35);

        $this->rawMovement($product, 80, null, '-5 days');

        Artisan::call('erp:recompute-costs');

        $this->assertSame(35.0, (float) $product->fresh()->average_cost);
    }

    /** `--dry-run` بيعدّ من غير ما يكتب */
    public function test_a_dry_run_writes_nothing(): void
    {
        $product = $this->product();

        $this->rawMovement($product, 100, 10, '-2 days');
        $product->forceFill(['average_cost' => 0])->save();

        Artisan::call('erp:recompute-costs', ['--dry-run' => true]);

        $this->assertSame(0.0, (float) $product->fresh()->average_cost);
    }

    // ── الحالات الحدّية ───────────────────────────────────────────

    /** المخزن لما يخلص المتوسط بيفضل على آخر قيمة معروفة */
    public function test_the_average_survives_an_empty_warehouse(): void
    {
        $product = $this->product();

        $this->buy($product, 100, 10);
        $this->sell($product, 100, 30);

        $this->assertSame(0.0, app(InventoryService::class)->stockFor($product->id));
        $this->assertSame(10.0, (float) $product->fresh()->average_cost);
    }

    /** المعادلة نفسها، من غير قاعدة بيانات */
    public function test_the_blend_formula_in_isolation(): void
    {
        $costing = app(CostingService::class);

        $this->assertSame(12.5, $costing->blend(100, 10, 100, 15));
        // منصرف بالمتوسط — مابيتغيّرش
        $this->assertSame(12.5, $costing->blend(200, 12.5, -50, 12.5));
        // الرصيد خلص — آخر قيمة معروفة بتفضل
        $this->assertSame(12.5, $costing->blend(50, 12.5, -50, 12.5));
        // أول وارد على رصيد فاضي
        $this->assertSame(9.0, $costing->blend(0, 0, 10, 9));
    }

    // ── مساعدات ───────────────────────────────────────────────────

    private function product(string $name = 'صنف', float $cost = 0): Product
    {
        return Product::create([
            'sku' => 'T-'.fake()->unique()->numerify('#####'),
            'name' => $name,
            'unit' => 'قطعة',
            'purchase_price' => $cost,
            'sale_price' => 100,
            'min_stock' => 0,
        ]);
    }

    /** فاتورة شراء بالجنيه من غير مصاريف — التكلفة الواصلة = السعر */
    private function buy(Product $product, float $quantity, float $price): Invoice
    {
        $this->actingAs($this->user)->post('/purchases', [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'items' => [
                ['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => $price],
            ],
        ])->assertRedirect();

        return Invoice::where('type', Invoice::TYPE_PURCHASE)->latest('id')->firstOrFail();
    }

    private function buyLanded(Product $product, float $quantity, float $price, float $rate, float $expenses): Invoice
    {
        $this->actingAs($this->user)->post('/purchases', [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'USD',
            'exchange_rate' => $rate,
            'shipping_cost' => $expenses,
            'items' => [
                ['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => $price],
            ],
        ])->assertRedirect();

        return Invoice::where('type', Invoice::TYPE_PURCHASE)->latest('id')->firstOrFail();
    }

    private function sell(Product $product, float $quantity, float $price): Invoice
    {
        $this->actingAs($this->user)->post('/sales', [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'items' => [
                ['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => $price],
            ],
        ])->assertRedirect();

        return Invoice::where('type', Invoice::TYPE_SALE)->latest('id')->firstOrFail();
    }

    /** إذن إضافة أو خصم معتمد */
    private function approvedAdjustment(Product $product, string $type, float $quantity, ?float $cost = null): void
    {
        $this->actingAs($this->user)->post('/stock-adjustments', [
            'type' => $type,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'reason' => 'count',
            'items' => [array_filter([
                'product_id' => $product->id,
                'quantity' => $quantity,
                'unit_cost' => $cost,
            ], fn ($value) => $value !== null)],
        ])->assertRedirect();

        $adjustment = StockAdjustment::latest('id')->firstOrFail();

        $this->actingAs($this->user)
            ->post("/stock-adjustments/{$adjustment->id}/approve")
            ->assertRedirect();
    }

    /** حركة خام — زي اللي كانت بتتكتب قبل ما `CostingService` يبقى موجود */
    private function rawMovement(Product $product, float $quantity, ?float $cost, string $when): void
    {
        StockMovement::create([
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => $quantity > 0 ? StockMovement::TYPE_IN : StockMovement::TYPE_OUT,
            'quantity' => $quantity,
            'unit_cost' => $cost,
            'date' => Carbon::today()->modify($when)->toDateString(),
        ]);
    }
}
