<?php

namespace Tests\Feature\Erp;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * رصيد التاجر على الفاتورة.
 *
 *     الرصيد السابق + قيمة الفاتورة − المدفوع = إجمالي المستحق
 *
 * أهم خاصية فيه إنه **بيتحسب من الدفتر وقت الفاتورة دي**، مش من رصيد
 * التاجر الحالي. يعني إعادة طباعة فاتورة قديمة بتطلع بنفس أرقامها حتى
 * لو التاجر دفع بعدها عشر دفعات — والفاتورة المطبوعة بتعيش سنين في
 * دوسيه التاجر، فلازم تفضل صح.
 */
class AccountSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Customer $customer;

    private Warehouse $warehouse;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->admin();
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);
        $this->customer = Customer::create(['name' => 'محمد عبد الله', 'opening_balance' => 0]);

        $this->product = Product::create([
            'sku' => 'P-1', 'name' => 'صنف', 'unit' => 'قطعة',
            'purchase_price' => 50, 'sale_price' => 100, 'min_stock' => 0,
        ]);

        StockMovement::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => StockMovement::TYPE_IN,
            'quantity' => 10_000,
            'unit_cost' => 50,
            'date' => '2026-01-01',
        ]);
    }

    private function summary(Invoice $invoice): ?array
    {
        return app(AccountSummaryService::class)->forInvoice($invoice->fresh());
    }

    // ── الحساب ───────────────────────────────────────────────────

    /*
     * فاتورة البيع عليها ضريبة ١٤٪، فإجماليها أعلى من صافي بنودها.
     * الاختبارات بتقارن بإجماليات الفواتير نفسها مش بأرقام مكتوبة
     * بالإيد — ولو نسبة الضريبة اتغيّرت بكرة، اللي بيتقاس هنا (منطق
     * الرصيد) يفضل متقاس زي ما هو.
     */

    public function test_the_first_invoice_starts_from_zero(): void
    {
        $invoice = $this->sale('2026-02-01', 1_000);
        $total = (float) $invoice->total;

        $summary = $this->summary($invoice);

        $this->assertSame(0.0, $summary['previous']);
        $this->assertSame($total, $summary['value']);
        $this->assertSame(0.0, $summary['paid']);
        $this->assertSame($total, $summary['due']);
    }

    public function test_the_opening_balance_counts_as_previous(): void
    {
        $this->customer->update(['opening_balance' => 2_500]);

        $invoice = $this->sale('2026-02-01', 1_000);
        $summary = $this->summary($invoice);

        $this->assertSame(2_500.0, $summary['previous']);
        $this->assertSame(2_500.0 + (float) $invoice->total, $summary['due']);
    }

    public function test_an_earlier_invoice_becomes_the_previous_balance(): void
    {
        $first = $this->sale('2026-02-01', 1_000);
        $second = $this->sale('2026-02-05', 400);

        $summary = $this->summary($second);

        $this->assertSame((float) $first->total, $summary['previous']);
        $this->assertSame(
            (float) $first->total + (float) $second->total,
            $summary['due'],
        );
    }

    public function test_an_earlier_payment_reduces_the_previous_balance(): void
    {
        $first = $this->sale('2026-02-01', 1_000);
        $this->receipt('2026-02-03', 600);

        $second = $this->sale('2026-02-05', 400);
        $summary = $this->summary($second);

        $this->assertSame((float) $first->total - 600.0, $summary['previous']);
        $this->assertSame(
            (float) $first->total - 600.0 + (float) $second->total,
            $summary['due'],
        );
    }

    /** الدفعة المربوطة بالفاتورة بتظهر في سطرها، مش في الرصيد السابق */
    public function test_a_payment_on_this_invoice_shows_as_paid_not_previous(): void
    {
        $invoice = $this->sale('2026-02-01', 1_000);
        $this->receipt('2026-02-01', 300, $invoice);

        $summary = $this->summary($invoice);

        $this->assertSame(0.0, $summary['previous']);
        $this->assertSame(300.0, $summary['paid']);
        $this->assertSame((float) $invoice->total - 300.0, $summary['due']);
    }

    /** المرتجع بيقلّل المستحق */
    public function test_an_earlier_return_reduces_the_previous_balance(): void
    {
        $original = $this->sale('2026-02-01', 1_000);
        $return = $this->returnFor($original, '2026-02-02', 0.25);

        $expected = (float) $original->total - (float) $return->total;
        $second = $this->sale('2026-02-05', 400);

        $this->assertSame($expected, $this->summary($second)['previous']);
    }

    /** على المرتجع نفسه: القيمة بتتخصم مش بتتزاد */
    public function test_the_return_document_subtracts_its_own_value(): void
    {
        $original = $this->sale('2026-02-01', 1_000);
        $return = $this->returnFor($original, '2026-02-02', 0.25);

        $summary = $this->summary($return);

        $this->assertTrue($summary['isReturn']);
        $this->assertSame((float) $original->total, $summary['previous']);
        $this->assertSame((float) $return->total, $summary['value']);
        $this->assertSame(
            (float) $original->total - (float) $return->total,
            $summary['due'],
        );
    }

    /** رصيد سالب = التاجر دافع زيادة */
    public function test_an_overpayment_leaves_a_negative_balance(): void
    {
        $first = $this->sale('2026-02-01', 1_000);
        $this->receipt('2026-02-02', (float) $first->total + 500);

        $summary = $this->summary($this->sale('2026-02-05', 100));

        $this->assertSame(-500.0, $summary['previous']);
    }

    /** فاتورتين في نفس اليوم: الترتيب بالمعرّف، فالرصيد ثابت */
    public function test_two_invoices_on_the_same_day_are_ordered_by_id(): void
    {
        $first = $this->sale('2026-02-01', 1_000);
        $second = $this->sale('2026-02-01', 400);

        $this->assertSame(0.0, $this->summary($first)['previous']);
        $this->assertSame((float) $first->total, $this->summary($second)['previous']);
    }

    /** المسودّة لسه مش حركة — مابتدخلش الرصيد */
    public function test_a_draft_invoice_is_not_counted(): void
    {
        Invoice::create([
            'type' => Invoice::TYPE_SALE,
            'number' => 'DRAFT-1',
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'user_id' => $this->user->id,
            'date' => '2026-02-01',
            'status' => Invoice::STATUS_DRAFT,
            'currency' => 'EGP', 'exchange_rate' => 1,
            'subtotal' => 5_000, 'total' => 5_000, 'paid' => 0,
        ]);

        $this->assertSame(0.0, $this->summary($this->sale('2026-02-05', 400))['previous']);
    }

    // ── الثبات عند إعادة الطباعة ─────────────────────────────────

    /**
     * **ده بيت القصيد.** فاتورة قديمة بتتطبع تاني بعد دفعات جديدة،
     * ولازم تطلع بنفس الأرقام.
     *
     * لو الحساب كان بياخد رصيد التاجر الحالي، الورقة اللي في دوسيه
     * التاجر كانت هتختلف عن اللي في دوسيهنا — ومحدش فيهم يعرف أنهي
     * واحدة صح.
     */
    public function test_an_old_invoice_reprints_with_the_same_numbers(): void
    {
        $first = $this->sale('2026-02-01', 1_000);
        $old = $this->sale('2026-02-05', 400);

        $before = $this->summary($old);

        // الدنيا مشيت بعدها: دفعات وفواتير ومرتجع
        $this->receipt('2026-03-01', 900);
        $later = $this->sale('2026-03-10', 2_000);
        $this->returnFor($later, '2026-03-12', 0.5);
        $this->receipt('2026-04-01', 1_000);

        $after = $this->summary($old);

        $this->assertSame($before, $after);
        $this->assertSame((float) $first->total, $after['previous']);
        $this->assertSame(
            (float) $first->total + (float) $old->total,
            $after['due'],
        );
    }

    /** ونفس الحكاية على الـ PDF — مش بس في الخدمة */
    public function test_the_reprinted_pdf_carries_the_same_balance(): void
    {
        $first = $this->sale('2026-02-01', 1_000);
        $old = $this->sale('2026-02-05', 400);

        $this->receipt('2026-03-01', 5_000);

        $this->actingAs($this->user)
            ->get("/sales/{$old->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                // الـ JSON بيرجّع 1140 مش 1140.0 — المقارنة بالقيمة مش بالنوع
                ->where(
                    'summary.previous',
                    fn ($value): bool => (float) $value === (float) $first->total,
                )
                ->where(
                    'summary.due',
                    fn ($value): bool => (float) $value === (float) $first->total + (float) $old->total,
                )
            );
    }

    // ── المورد ───────────────────────────────────────────────────

    public function test_a_supplier_balance_is_in_the_invoice_currency(): void
    {
        $supplier = Supplier::create(['name' => 'مورد', 'currency' => 'USD']);

        $first = $this->purchase($supplier, '2026-02-01', 100);
        $second = $this->purchase($supplier, '2026-02-10', 60);

        $summary = $this->summary($second);

        $this->assertSame('USD', $summary['currency']);
        $this->assertSame(100.0, $summary['previous']);
        $this->assertSame(160.0, $summary['due']);
    }

    // ── الإعداد ──────────────────────────────────────────────────

    public function test_the_summary_disappears_when_the_setting_is_off(): void
    {
        CompanyProfile::current()->update(['show_balance_on_invoice' => false]);

        $invoice = $this->sale('2026-02-01', 1_000);

        $this->assertNull($this->summary($invoice));

        $this->actingAs($this->user)
            ->get("/sales/{$invoice->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('summary', null));
    }

    public function test_the_setting_is_on_by_default(): void
    {
        $this->assertTrue(app(AccountSummaryService::class)->enabled());
    }

    public function test_an_admin_can_turn_it_off(): void
    {
        $profile = CompanyProfile::current();

        $this->actingAs($this->user)
            ->post('/settings/company', [
                'name' => $profile->name,
                'show_balance_on_invoice' => false,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertFalse(CompanyProfile::current()->showsBalance());
    }

    // ── مساعدات ──────────────────────────────────────────────────

    /**
     * فاتورة بيع بصافي بنود = $net. الإجمالي بيطلع أعلى بالضريبة،
     * فالاختبارات بتقارن بإجماليات حقيقية مش بأرقام مكتوبة بالإيد.
     */
    private function sale(string $date, float $net): Invoice
    {
        $this->actingAs($this->user)->post('/sales', [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => $date,
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => 1,
                'unit_price' => $net,
                'discount' => 0,
            ]],
        ])->assertRedirect();

        return Invoice::query()->sales()->latest('id')->firstOrFail();
    }

    private function purchase(Supplier $supplier, string $date, float $total): Invoice
    {
        $this->actingAs($this->user)->post('/purchases', [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => $date,
            'currency' => 'USD',
            'exchange_rate' => 49,
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => 1,
                'unit_price' => $total,
            ]],
        ])->assertRedirect();

        return Invoice::query()->purchases()->latest('id')->firstOrFail();
    }

    private function returnFor(Invoice $original, string $date, float $quantity): Invoice
    {
        $line = $original->items->first();

        $this->actingAs($this->user)->post("/invoices/{$original->id}/return", [
            'date' => $date,
            'return_reason' => 'damaged',
            'items' => [[
                'product_id' => $line->product_id,
                'quantity' => $quantity,
            ]],
        ])->assertRedirect();

        return Invoice::query()
            ->where('type', Invoice::TYPE_SALE_RETURN)
            ->latest('id')
            ->firstOrFail();
    }

    private function receipt(string $date, float $amount, ?Invoice $invoice = null): Payment
    {
        return Payment::create([
            'type' => Payment::TYPE_RECEIPT,
            'customer_id' => $this->customer->id,
            'invoice_id' => $invoice?->id,
            'amount' => $amount,
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'method' => 'cash',
            'date' => Carbon::parse($date)->toDateString(),
            'user_id' => $this->user->id,
        ]);
    }
}
