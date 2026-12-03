<?php

namespace Tests\Feature\Erp;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\Erp\BelowCostSale;
use App\Services\BelowCostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * البيع تحت التكلفة — تحذير مش منع.
 *
 * بيحصل عن قصد (تصفية راكد، صنف قرب ينتهي، وعد لتاجر قديم) وبيحصل
 * بالغلط (سعر قديم فضل في الدماغ بعد شحنة غالية). الفرق إن الأولى حد
 * قرّرها — فالفورم بيسأل قبل الحفظ، والنظام بيسجّل وبينبّه بعده.
 *
 * المقارنة بـ **متوسط التكلفة المرجّح** مش بآخر سعر شراء: شحنة واحدة
 * غالية كانت هتخلّي نص الفواتير تطلع تحت التكلفة والبضاعة اللي اتباعت
 * معظمها من شحنة أرخص.
 */
class BelowCostSaleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouse;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->admin();
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);
        $this->customer = Customer::create([
            'name' => 'تاجر',
            'price_tier' => 'sale',
            'credit_limit' => 1_000_000,
        ]);
    }

    // ── الكشف ─────────────────────────────────────────────────────

    public function test_a_sale_under_the_average_cost_is_flagged(): void
    {
        $product = $this->product(cost: 100);

        $this->sell($product, 10, 80);

        $flagged = Activity::query()->where('event', 'below_cost')->sole();

        $this->assertEquals(200, $flagged->properties['loss']);
        $this->assertSame('صنف', $flagged->properties['items'][0]['name']);
        $this->assertEquals(80, $flagged->properties['items'][0]['price']);
        $this->assertEquals(100, $flagged->properties['items'][0]['cost']);
    }

    public function test_a_sale_above_the_average_cost_is_not_flagged(): void
    {
        $this->sell($this->product(cost: 100), 10, 150);

        $this->assertSame(0, Activity::query()->where('event', 'below_cost')->count());
    }

    /** السعر بالظبط = التكلفة مش خسارة */
    public function test_selling_exactly_at_cost_is_not_flagged(): void
    {
        $this->sell($this->product(cost: 100), 10, 100);

        $this->assertSame(0, Activity::query()->where('event', 'below_cost')->count());
    }

    /**
     * الخصم على البند بيتحسب.
     *
     * البند اللي سعره فوق التكلفة وخصمه بينزّله تحتها لسه بيع بالخسارة
     * — والتحذير اللي بيبص على السعر المكتوب بس بيعدّيه.
     */
    public function test_a_line_discount_can_push_a_sale_under_cost(): void
    {
        $product = $this->product(cost: 100);

        // 10 × 110 = 1,100، خصم 200 → الصافي 90 للوحدة
        $this->sell($product, 10, 110, discount: 200);

        $flagged = Activity::query()->where('event', 'below_cost')->sole();

        $this->assertEquals(90, $flagged->properties['items'][0]['price']);
        $this->assertEquals(100, $flagged->properties['loss']);
    }

    /** الصنف اللي لسه ماوصلتش له تكلفة مابيتحذّرش عليه */
    public function test_a_product_without_a_cost_is_never_flagged(): void
    {
        $this->sell($this->product(cost: 0), 10, 5);

        $this->assertSame(0, Activity::query()->where('event', 'below_cost')->count());
    }

    /** المتوسط هو المرجع — مش آخر سعر شراء */
    public function test_the_warning_follows_the_average_not_the_last_shipment(): void
    {
        // فاضي خالص — المتوسط هيتبني من الشحنتين بس
        $product = $this->product(cost: 0, stock: 0);

        // 100 بـ 10 وبعدها 100 بـ 20 → المتوسط 15 وآخر شحنة 20
        $this->receive($product, 100, 10);
        $this->receive($product, 100, 20);

        $this->assertSame(15.0, (float) $product->fresh()->average_cost);

        // 18 تحت آخر شحنة (20) لكن فوق المتوسط (15) — مش خسارة
        $this->sell($product, 10, 18);

        $this->assertSame(0, Activity::query()->where('event', 'below_cost')->count());
    }

    /** أكتر من بند تحت التكلفة بيتجمّعوا في سطر سجل واحد */
    public function test_several_below_cost_lines_are_recorded_together(): void
    {
        $cheap = $this->product(cost: 100, name: 'صنف أول');
        $other = $this->product(cost: 50, name: 'صنف تاني');

        $this->actingAs($this->admin)->post('/sales', [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'items' => [
                ['product_id' => $cheap->id, 'quantity' => 10, 'unit_price' => 90],
                ['product_id' => $other->id, 'quantity' => 4, 'unit_price' => 40],
            ],
        ])->assertRedirect();

        $flagged = Activity::query()->where('event', 'below_cost')->sole();

        // (100−90)×10 + (50−40)×4 = 140
        $this->assertEquals(140, $flagged->properties['loss']);
        $this->assertCount(2, $flagged->properties['items']);
    }

    // ── التنبيه ───────────────────────────────────────────────────

    public function test_the_manager_is_notified_with_the_loss(): void
    {
        Notification::fake();

        $this->sell($this->product(cost: 100), 10, 80);

        Notification::assertSentTo(
            $this->admin,
            BelowCostSale::class,
            function (BelowCostSale $notification): bool {
                $this->assertSame(200.0, $notification->loss);
                $this->assertSame('صنف', $notification->lines[0]['name']);

                $payload = $notification->toArray($this->admin);

                $this->assertSame('below_cost', $payload['type']);
                $this->assertStringContainsString('200.00 ج.م', $payload['body']);
                $this->assertStringContainsString('/sales/', $payload['url']);

                return true;
            },
        );
    }

    public function test_no_alert_goes_out_on_a_normal_sale(): void
    {
        Notification::fake();

        $this->sell($this->product(cost: 100), 10, 150);

        Notification::assertNothingSent();
    }

    /** المندوب مش في مستقبلي التنبيه — هو اللي بيبيع */
    public function test_a_sales_user_does_not_receive_the_alert(): void
    {
        Notification::fake();

        $rep = $this->salesUser();

        $this->sell($this->product(cost: 100), 10, 80);

        Notification::assertNotSentTo($rep, BelowCostSale::class);
    }

    // ── الفورم ────────────────────────────────────────────────────

    /** الكتالوج بيحمل المتوسط — الفورم بيحذّر بيه قبل الحفظ */
    public function test_the_sale_form_carries_the_average_cost(): void
    {
        $this->product(cost: 100);

        $this->actingAs($this->admin)
            ->get('/sales/create')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('products.0.averageCost', 100)
                ->has('products.0.wholesalePrice')
            );
    }

    /** وشاشة المخزن مابتشوفش التكلفة — الورقة دي بتروح لعامل المخزن */
    public function test_the_preparation_form_never_sees_the_cost(): void
    {
        $this->product(cost: 100);

        $this->actingAs($this->admin)
            ->get('/preparation-orders/create')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('products.0.averageCost')
                ->missing('products.0.salePrice')
            );
    }

    // ── الخدمة لوحدها ─────────────────────────────────────────────

    public function test_the_service_computes_the_loss_per_line(): void
    {
        $product = $this->product(cost: 100);

        $lines = app(BelowCostService::class)->linesBelowCost([
            ['product' => $product, 'quantity' => 5.0, 'total' => 400.0],
        ]);

        $this->assertCount(1, $lines);
        $this->assertSame(80.0, $lines[0]['price']);
        $this->assertSame(100.0, $lines[0]['cost']);
        $this->assertSame(100.0, $lines[0]['loss']);
    }

    // ── مساعدات ───────────────────────────────────────────────────

    /**
     * صنف برصيد ومتوسط تكلفة جاهزين.
     *
     * `$stock = 0` بيسيب الصنف فاضي خالص — للاختبار اللي عايز يبني
     * المتوسط من فواتير شراء حقيقية بدل ما يحطه بإيده.
     */
    private function product(float $cost, string $name = 'صنف', float $stock = 500): Product
    {
        $product = Product::create([
            'sku' => 'T-'.fake()->unique()->numerify('#####'),
            'name' => $name,
            'unit' => 'قطعة',
            'purchase_price' => $cost,
            'average_cost' => $cost,
            'sale_price' => max($cost * 1.5, 1),
            'wholesale_price' => max($cost * 1.2, 1),
            'min_stock' => 0,
        ]);

        if ($stock > 0) {
            StockMovement::create([
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouse->id,
                'type' => StockMovement::TYPE_IN,
                'quantity' => $stock,
                'unit_cost' => $cost,
                'average_cost_after' => $cost,
                'date' => Carbon::today()->subMonth()->toDateString(),
            ]);
        }

        return $product;
    }

    /** فاتورة شراء حقيقية — عشان المتوسط يتمزج زي الشغل الحقيقي */
    private function receive(Product $product, float $quantity, float $price): void
    {
        $supplier = Supplier::firstOrCreate(
            ['name' => 'مورد'],
            ['currency' => 'EGP'],
        );

        $this->actingAs($this->admin)->post('/purchases', [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'items' => [
                ['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => $price],
            ],
        ])->assertRedirect();
    }

    private function sell(Product $product, float $quantity, float $price, float $discount = 0): Invoice
    {
        $this->actingAs($this->admin)->post('/sales', [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'items' => [[
                'product_id' => $product->id,
                'quantity' => $quantity,
                'unit_price' => $price,
                'discount' => $discount,
            ]],
        ])->assertRedirect();

        return Invoice::where('type', Invoice::TYPE_SALE)->latest('id')->firstOrFail();
    }
}
