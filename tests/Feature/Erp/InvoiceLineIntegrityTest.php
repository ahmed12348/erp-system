<?php

namespace Tests\Feature\Erp;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * كل بند فاتورة لازم يحقّق: كمية × سعر − خصم = الإجمالي.
 *
 * البند اللي مابيحقّقهاش بيكذب على اللي بيقرا الورقة — بيشوف «٣ × ٣٣»
 * والإجمالي ٥٣٦، فبيحسبها بإيده وبيلاقيها غلط وبيتصل يشتكي.
 *
 * السبب كان التجميع: نفس الصنف في سطرين بسعرين كان بيتجمّع في سطر
 * واحد بإجمالي السطرين **وسعر أول سطر**.
 */
class InvoiceLineIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->admin();
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);
    }

    // ── ثبات البنود ──────────────────────────────────────────────

    /**
     * ده بيت القصيد: سطرين بسعرين بيفضلوا سطرين متسقين.
     *
     * الحالة اللي كسرت S-2026-00007 بالظبط: ١ × ٣٣ و٢ × ٢٥١٫٥، وكانوا
     * بيطلعوا سطر واحد «٣ × ٣٣ = ٥٣٦».
     */
    public function test_two_prices_for_one_product_stay_two_consistent_lines(): void
    {
        $product = $this->product('AM-01', 'أحمد مجرول', stock: 50);

        $this->actingAs($this->user)->post('/sales', $this->payload([
            ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 33, 'discount' => 0],
            ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 251.5, 'discount' => 0],
        ]))->assertRedirect();

        $invoice = Invoice::query()->sales()->sole();

        $this->assertCount(2, $invoice->items);
        $this->assertEveryLineIsConsistent($invoice);

        // الإجمالي زي ما هو — التقسيم مابيغيّرش فلوس
        $this->assertSame(536.0, (float) $invoice->subtotal);

        $prices = $invoice->items->pluck('unit_price')->map(fn ($p): float => (float) $p)->sort()->values();
        $this->assertEqualsWithDelta([33.0, 251.5], $prices->all(), 0.001);
    }

    /** نفس الصنف بنفس السعر لسه بيتجمّع — سطرين متطابقين مالهمش لازمة */
    public function test_the_same_price_still_merges_into_one_line(): void
    {
        $product = $this->product('P-1', 'صنف', stock: 50);

        $this->actingAs($this->user)->post('/sales', $this->payload([
            ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 100, 'discount' => 0],
            ['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 100, 'discount' => 0],
        ]))->assertRedirect();

        $invoice = Invoice::query()->sales()->sole();

        $this->assertCount(1, $invoice->items);
        $this->assertSame(5.0, (float) $invoice->items->first()->quantity);
        $this->assertEveryLineIsConsistent($invoice);
    }

    /** الخصم على البند داخل في المعادلة */
    public function test_a_line_discount_keeps_the_line_consistent(): void
    {
        $product = $this->product('P-2', 'صنف', stock: 50);

        $this->actingAs($this->user)->post('/sales', $this->payload([
            ['product_id' => $product->id, 'quantity' => 4, 'unit_price' => 50, 'discount' => 30],
        ]))->assertRedirect();

        $invoice = Invoice::query()->sales()->sole();

        $this->assertSame(170.0, (float) $invoice->items->first()->total);
        $this->assertEveryLineIsConsistent($invoice);
    }

    /** الشرا كان فيه نفس العطل بالظبط */
    public function test_purchase_lines_are_consistent_too(): void
    {
        $product = $this->product('P-3', 'صنف', stock: 0);
        $supplier = Supplier::create(['name' => 'مورد', 'currency' => 'USD']);

        $this->actingAs($this->user)->post('/purchases', [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => now()->toDateString(),
            'currency' => 'USD',
            'exchange_rate' => 49,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 10],
                ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 17.5],
            ],
        ])->assertRedirect();

        $invoice = Invoice::query()->purchases()->sole();

        $this->assertCount(2, $invoice->items);
        $this->assertEveryLineIsConsistent($invoice);
        $this->assertSame(45.0, (float) $invoice->subtotal);
    }

    /**
     * الرصيد بيتفحص على مجموع الصنف — مش على كل سطر لوحده.
     *
     * دي الحتة اللي التقسيم كان ممكن يكسرها: سطرين كل واحد جوه المتاح
     * ومجموعهم أكبر منه.
     */
    public function test_split_lines_are_checked_against_the_combined_quantity(): void
    {
        $product = $this->product('P-4', 'صنف', stock: 10);

        $this->actingAs($this->user)->post('/sales', $this->payload([
            ['product_id' => $product->id, 'quantity' => 6, 'unit_price' => 100, 'discount' => 0],
            ['product_id' => $product->id, 'quantity' => 6, 'unit_price' => 120, 'discount' => 0],
        ]))->assertSessionHasErrors();

        $this->assertDatabaseCount('invoices', 0);
    }

    // ── الأمر ────────────────────────────────────────────────────

    public function test_the_command_passes_on_a_clean_database(): void
    {
        $product = $this->product('P-5', 'صنف', stock: 20);

        $this->actingAs($this->user)->post('/sales', $this->payload([
            ['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 33, 'discount' => 0],
        ]));

        $this->artisan('erp:check-invoice-lines')
            ->expectsOutputToContain('كل البنود متسقة')
            ->assertSuccessful();
    }

    /** الأمر بيلاقي البند المكسور ويرجّع فشل عشان الكرون يشوفه */
    public function test_the_command_reports_a_broken_line(): void
    {
        $item = $this->brokenLine();

        $this->artisan('erp:check-invoice-lines')
            ->assertFailed();

        // مافيش حاجة اتغيّرت من غير --fix
        $this->assertSame(33.0, (float) $item->fresh()->unit_price);
    }

    /**
     * الإصلاح بيغيّر **السعر** مش الإجمالي.
     *
     * الإجمالي هو اللي الفلوس اتحسبت عليه — إجمالي الفاتورة ورصيد
     * التاجر والخزنة. لو غيّرناه، الفاتورة هتتعارض مع كشف الحساب.
     */
    public function test_the_fix_corrects_the_price_and_leaves_the_total(): void
    {
        $item = $this->brokenLine();
        $invoiceTotal = (float) $item->invoice->total;

        $this->artisan('erp:check-invoice-lines --fix')->assertSuccessful();

        $item->refresh();

        // 536 ÷ 3 = 178.67
        $this->assertSame(178.67, (float) $item->unit_price);
        $this->assertSame(536.0, (float) $item->total);
        $this->assertSame($invoiceTotal, (float) $item->invoice->fresh()->total);
    }

    public function test_the_fix_leaves_already_consistent_lines_alone(): void
    {
        $product = $this->product('P-6', 'صنف', stock: 20);

        $this->actingAs($this->user)->post('/sales', $this->payload([
            ['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 33, 'discount' => 0],
        ]));

        $before = InvoiceItem::sole()->unit_price;

        $this->artisan('erp:check-invoice-lines --fix')->assertSuccessful();

        $this->assertSame($before, InvoiceItem::sole()->unit_price);
    }

    /** التقريب: 0.333 × 3 مش 1 بالظبط، وده مش عطل */
    public function test_a_rounding_difference_of_one_piastre_is_not_a_break(): void
    {
        $item = new InvoiceItem([
            'quantity' => 0.333, 'unit_price' => 3, 'discount' => 0, 'total' => 1,
        ]);

        $this->assertTrue($item->isConsistent());
    }

    // ── مساعدات ──────────────────────────────────────────────────

    private function assertEveryLineIsConsistent(Invoice $invoice): void
    {
        foreach ($invoice->items as $item) {
            $this->assertTrue(
                $item->isConsistent(),
                sprintf(
                    'البند %s: %s × %s − %s = %s، والمسجّل %s',
                    $item->product?->sku ?? $item->id,
                    $item->quantity,
                    $item->unit_price,
                    $item->discount,
                    $item->expectedTotal(),
                    $item->total,
                ),
            );
        }
    }

    /** بند مكسور زي اللي كان بيتولّد قبل الإصلاح */
    private function brokenLine(): InvoiceItem
    {
        $product = $this->product('AM-01', 'أحمد مجرول', stock: 20);

        $this->actingAs($this->user)->post('/sales', $this->payload([
            ['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 33, 'discount' => 0],
        ]));

        $item = InvoiceItem::sole();

        // بنكسره بإيدنا — الخدمة بقت بتمنع ده
        $item->forceFill(['total' => 536])->save();

        return $item->fresh();
    }

    private function product(string $sku, string $name, float $stock): Product
    {
        $product = Product::create([
            'sku' => $sku, 'name' => $name, 'unit' => 'قطعة',
            'purchase_price' => 20, 'sale_price' => 33, 'min_stock' => 0,
        ]);

        if ($stock > 0) {
            StockMovement::create([
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouse->id,
                'type' => StockMovement::TYPE_IN,
                'quantity' => $stock,
                'unit_cost' => 20,
                'date' => now()->toDateString(),
            ]);
        }

        return $product;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function payload(array $items): array
    {
        return [
            'customer_id' => Customer::create(['name' => 'تاجر'])->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => now()->toDateString(),
            'items' => $items,
        ];
    }
}
