<?php

namespace Tests\Feature\Erp;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * «آخر سعر» على سطر الفاتورة.
 *
 * السؤال اللي بيتسأل قبل كل سطر: «بعتله ده بكام المرة اللي فاتت؟».
 * من غير إجابة، اللي بيكتب الفاتورة بيفتح كشف التاجر في تاب تاني
 * ويدوّر بالعين، أو بيخمّن — والتخمين بيعمل سعرين مختلفين لنفس
 * التاجر على نفس الصنف في أسبوع واحد.
 */
class PriceHintTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouse;

    private Customer $customer;

    private Customer $other;

    private Supplier $supplier;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->admin();
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);

        $this->customer = Customer::create([
            'name' => 'تاجر أول', 'price_tier' => 'sale', 'credit_limit' => 1_000_000,
        ]);
        $this->other = Customer::create([
            'name' => 'تاجر تاني', 'price_tier' => 'sale', 'credit_limit' => 1_000_000,
        ]);
        $this->supplier = Supplier::create(['name' => 'مورد أول', 'currency' => 'EGP']);

        $this->product = Product::create([
            'sku' => 'P-1', 'name' => 'صنف', 'unit' => 'قطعة',
            'purchase_price' => 10, 'average_cost' => 10, 'sale_price' => 25, 'min_stock' => 0,
        ]);

        StockMovement::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => StockMovement::TYPE_IN,
            'quantity' => 1_000,
            'unit_cost' => 10,
            'average_cost_after' => 10,
            'date' => Carbon::today()->subMonths(2)->toDateString(),
        ]);
    }

    // ── البيع ─────────────────────────────────────────────────────

    public function test_it_returns_the_last_price_for_this_trader(): void
    {
        $this->sell($this->customer, 5, 20);

        $this->hints(['type' => 'sale', 'customer_id' => $this->customer->id])
            ->assertOk()
            ->assertJsonPath('forParty.price', 20)
            ->assertJsonPath('forParty.currency', 'EGP');
    }

    /** التاجر اللي عمره ما اشترى الصنف ده — `null` صريحة */
    public function test_a_trader_who_never_bought_it_gets_nothing(): void
    {
        $this->sell($this->customer, 5, 20);

        $this->hints(['type' => 'sale', 'customer_id' => $this->other->id])
            ->assertOk()
            ->assertJsonPath('forParty', null)
            // بس آخر سعر لأي حد لسه موجود — شبكة الأمان
            ->assertJsonPath('anyone.price', 20);
    }

    /** آخر فاتورة هي المرجع، مش أول واحدة */
    public function test_the_latest_invoice_wins(): void
    {
        $this->sell($this->customer, 5, 20, Carbon::today()->subDays(10));
        $this->sell($this->customer, 5, 23, Carbon::today()->subDays(2));

        $this->hints(['type' => 'sale', 'customer_id' => $this->customer->id])
            ->assertOk()
            ->assertJsonPath('forParty.price', 23);
    }

    /** «لأي حد» بيشوف فواتير التجار التانيين */
    public function test_the_anyone_price_looks_across_all_traders(): void
    {
        $this->sell($this->customer, 5, 20, Carbon::today()->subDays(5));
        $this->sell($this->other, 5, 30, Carbon::today()->subDay());

        $this->hints(['type' => 'sale', 'customer_id' => $this->customer->id])
            ->assertOk()
            ->assertJsonPath('forParty.price', 20)
            ->assertJsonPath('anyone.price', 30);
    }

    /**
     * الخصم على البند بيدخل الحساب.
     *
     * السعر المكتوب من غير الخصم بيكذب على اللي بيقارن — التاجر
     * بيفتكر اللي دفعه، مش اللي كان مكتوب قبل الخصم.
     */
    public function test_the_hint_is_the_net_price_after_the_line_discount(): void
    {
        // 10 × 25 = 250، خصم 50 → الصافي 20 للوحدة
        $this->sell($this->customer, 10, 25, discount: 50);

        $this->hints(['type' => 'sale', 'customer_id' => $this->customer->id])
            ->assertOk()
            ->assertJsonPath('forParty.price', 20);
    }

    /** المسودة مش بيعة حصلت */
    public function test_a_draft_invoice_is_not_a_price_history(): void
    {
        Invoice::create([
            'type' => Invoice::TYPE_SALE,
            'number' => 'S-DRAFT-1',
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'user_id' => $this->admin->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'status' => Invoice::STATUS_DRAFT,
        ])->items()->create([
            'product_id' => $this->product->id,
            'quantity' => 1,
            'unit_price' => 999,
            'discount' => 0,
            'total' => 999,
        ]);

        $this->hints(['type' => 'sale', 'customer_id' => $this->customer->id])
            ->assertOk()
            ->assertJsonPath('forParty', null)
            ->assertJsonPath('anyone', null);
    }

    // ── الشراء ────────────────────────────────────────────────────

    public function test_it_returns_the_last_purchase_price_from_this_supplier(): void
    {
        $this->buy($this->supplier, 50, 12);

        $this->hints(['type' => 'purchase', 'supplier_id' => $this->supplier->id])
            ->assertOk()
            ->assertJsonPath('forParty.price', 12);
    }

    /**
     * سعر الشراء بيرجع بعملة الفاتورة — ومعاه المقابل بالجنيه.
     *
     * خانة السعر في فورم الشراء بعملة المورد، فالرقم اللي بيتحط فيها
     * لازم يكون بنفس العملة. الجنيه جنبه للمقارنة بس.
     */
    public function test_a_foreign_purchase_keeps_its_own_currency(): void
    {
        $supplier = Supplier::create(['name' => 'مورد صيني', 'currency' => 'USD']);

        $this->actingAs($this->admin)->post('/purchases', [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'USD',
            'exchange_rate' => 50,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 3],
            ],
        ])->assertRedirect();

        $this->hints(['type' => 'purchase', 'supplier_id' => $supplier->id])
            ->assertOk()
            ->assertJsonPath('forParty.price', 3)
            ->assertJsonPath('forParty.currency', 'USD')
            ->assertJsonPath('forParty.priceEgp', 150);
    }

    public function test_a_supplier_we_never_bought_from_gets_nothing(): void
    {
        $other = Supplier::create(['name' => 'مورد تاني', 'currency' => 'EGP']);

        $this->buy($this->supplier, 50, 12);

        $this->hints(['type' => 'purchase', 'supplier_id' => $other->id])
            ->assertOk()
            ->assertJsonPath('forParty', null)
            ->assertJsonPath('anyone.price', 12);
    }

    // ── المسار نفسه ───────────────────────────────────────────────

    /** من غير طرف بيرجّع «لأي حد» بس */
    public function test_without_a_party_only_the_anyone_price_comes_back(): void
    {
        $this->sell($this->customer, 5, 20);

        $this->hints(['type' => 'sale'])
            ->assertOk()
            ->assertJsonPath('forParty', null)
            ->assertJsonPath('anyone.price', 20);
    }

    public function test_the_type_is_required_and_checked(): void
    {
        $this->actingAs($this->admin)
            ->getJson("/products/{$this->product->id}/price-hints?type=nonsense")
            ->assertJsonValidationErrors('type');
    }

    public function test_a_guest_cannot_read_price_history(): void
    {
        $this->getJson("/products/{$this->product->id}/price-hints?type=sale")
            ->assertUnauthorized();
    }

    // ── مساعدات ───────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $query
     */
    private function hints(array $query): TestResponse
    {
        return $this->actingAs($this->admin)->getJson(
            "/products/{$this->product->id}/price-hints?".http_build_query($query)
        );
    }

    private function sell(
        Customer $customer,
        float $quantity,
        float $price,
        ?Carbon $date = null,
        float $discount = 0,
    ): void {
        $this->actingAs($this->admin)->post('/sales', [
            'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => ($date ?? Carbon::today())->toDateString(),
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => $quantity,
                'unit_price' => $price,
                'discount' => $discount,
            ]],
        ])->assertRedirect();
    }

    private function buy(Supplier $supplier, float $quantity, float $price): void
    {
        $this->actingAs($this->admin)->post('/purchases', [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => Carbon::today()->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => $quantity, 'unit_price' => $price],
            ],
        ])->assertRedirect();
    }
}
