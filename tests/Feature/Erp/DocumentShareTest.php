<?php

namespace Tests\Feature\Erp;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\DocumentLink;
use App\Models\Invoice;
use App\Models\PreparationOrder;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DocumentShareService;
use App\Support\Bidi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * رسالة الواتساب والرابط القصير.
 *
 * أهم حتة هنا هي **علامات العزل**: من غيرها `S-2026-00001` بيتعرض
 * `2026-00001-S` في واتساب، والتاجر بينقل الرقم غلط وبيدوّر عليه
 * وبيقول إنه مش موجود.
 */
class DocumentShareTest extends TestCase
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
        $this->customer = Customer::create(['name' => 'محمد عبد الله']);

        $this->product = Product::create([
            'sku' => 'P-1', 'name' => 'صنف', 'unit' => 'قطعة',
            'purchase_price' => 50, 'sale_price' => 100, 'min_stock' => 0,
        ]);

        StockMovement::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => StockMovement::TYPE_IN,
            'quantity' => 1_000,
            'unit_cost' => 50,
            'date' => '2026-01-01',
        ]);

        CompanyProfile::current()->update(['name' => 'شركة النور']);
    }

    private function message(Invoice $invoice): string
    {
        return app(DocumentShareService::class)->message($invoice);
    }

    // ── اتجاه النص ───────────────────────────────────────────────

    /**
     * ده بيت القصيد: رقم الفاتورة متلفوف بعلامات عزل.
     *
     * من غيرها واتساب بيعرضه مقلوب.
     */
    public function test_the_invoice_number_is_isolated(): void
    {
        $invoice = $this->sale('2026-11-19', 6_000);

        $this->assertStringContainsString(
            Bidi::isolate($invoice->number),
            $this->message($invoice),
        );
    }

    public function test_the_date_is_isolated(): void
    {
        $invoice = $this->sale('2026-11-19', 6_000);

        $this->assertStringContainsString(
            Bidi::isolate('2026-11-19'),
            $this->message($invoice),
        );
    }

    /** المبلغ والعملة وحدة واحدة — وإلا بتبقى «ج.م 840,6» */
    public function test_the_amount_and_its_currency_travel_together(): void
    {
        $invoice = $this->sale('2026-11-19', 6_000);

        $this->assertStringContainsString(
            Bidi::money((float) $invoice->total, 'ج.م'),
            $this->message($invoice),
        );
    }

    /** علامتين قبل وواحدة بعد — متوازنين على طول النص */
    public function test_every_isolate_is_closed(): void
    {
        $message = $this->message($this->sale('2026-11-19', 6_000));

        $this->assertSame(
            substr_count($message, Bidi::ISOLATE),
            substr_count($message, Bidi::POP),
        );
    }

    public function test_isolation_marks_are_invisible_to_the_reader(): void
    {
        $plain = str_replace(
            [Bidi::ISOLATE, Bidi::POP, Bidi::LRM],
            '',
            $this->message($this->sale('2026-11-19', 6_000)),
        );

        // النص اللي بيتقرا مافيهوش رموز غريبة
        $this->assertStringContainsString('فاتورة رقم: S-2026-', $plain);
        $this->assertStringNotContainsString("\u{2068}", $plain);
    }

    // ── محتوى الرسالة ───────────────────────────────────────────

    public function test_the_message_has_the_company_the_number_and_the_total(): void
    {
        $invoice = $this->sale('2026-11-19', 6_000);
        $message = $this->message($invoice);

        $this->assertStringContainsString('*شركة النور*', $message);
        $this->assertStringContainsString('فاتورة رقم:', $message);
        $this->assertStringContainsString('التاريخ:', $message);
        $this->assertStringContainsString('قيمة الفاتورة:', $message);
        $this->assertStringContainsString('لتحميل الفاتورة:', $message);
    }

    public function test_the_due_total_is_bold(): void
    {
        $message = $this->message($this->sale('2026-11-19', 6_000));

        // النجمة بتبقى عريض في واتساب — والمستحق هو الرقم اللي بيتدوّر عليه
        $this->assertMatchesRegularExpression('/\*إجمالي المستحق: .+\*/u', $message);
    }

    public function test_the_previous_balance_is_in_the_message(): void
    {
        $first = $this->sale('2026-11-10', 1_000);
        $second = $this->sale('2026-11-19', 6_000);

        $message = $this->message($second);

        $this->assertStringContainsString('الرصيد السابق:', $message);
        $this->assertStringContainsString(
            Bidi::money((float) $first->total, 'ج.م'),
            $message,
        );
    }

    /** الرصيد لصالح التاجر بيتقال بالكلام — السالب المجرّد بيتقرا غلط */
    public function test_a_credit_balance_is_spelled_out(): void
    {
        $this->customer->update(['opening_balance' => -5_000]);

        $message = $this->message($this->sale('2026-11-19', 1_000));

        $this->assertStringContainsString('لصالح العميل', $message);
        $this->assertStringNotContainsString('-5,000', $message);
    }

    public function test_the_balance_lines_disappear_when_the_setting_is_off(): void
    {
        CompanyProfile::current()->update(['show_balance_on_invoice' => false]);

        $message = $this->message($this->sale('2026-11-19', 6_000));

        $this->assertStringNotContainsString('الرصيد السابق', $message);
        $this->assertStringNotContainsString('إجمالي المستحق', $message);
        // الفاتورة نفسها لسه في الرسالة
        $this->assertStringContainsString('قيمة الفاتورة:', $message);
    }

    /** طلب التحضير مفيهوش أسعار — ولا في الرسالة */
    public function test_a_preparation_order_message_has_no_prices(): void
    {
        $this->actingAs($this->user)->post('/preparation-orders', [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'quantity' => 3]],
        ])->assertRedirect();

        $order = PreparationOrder::latest('id')->firstOrFail();
        $message = app(DocumentShareService::class)->message($order);

        $this->assertStringContainsString('طلب تحضير رقم:', $message);
        $this->assertStringNotContainsString('قيمة', $message);
        $this->assertStringNotContainsString('ج.م', $message);
    }

    // ── الرابط القصير ───────────────────────────────────────────

    public function test_the_message_carries_a_short_link(): void
    {
        $message = $this->message($this->sale('2026-11-19', 6_000));

        $this->assertMatchesRegularExpression('#/i/[a-z0-9]{10}#', $message);
    }

    public function test_the_short_link_redirects_to_the_signed_pdf(): void
    {
        $invoice = $this->sale('2026-11-19', 6_000);
        $token = DocumentLink::for($invoice)->token;

        $response = $this->get("/i/{$token}");

        $response->assertRedirect();
        $this->assertStringContainsString('signature=', $response->headers->get('Location'));
        $this->assertStringContainsString("/invoices/{$invoice->id}/pdf", $response->headers->get('Location'));
    }

    /** واللي بيروح عليه بيفتح فعلاً من غير تسجيل دخول */
    public function test_following_the_short_link_reaches_the_pdf(): void
    {
        $invoice = $this->sale('2026-11-19', 6_000);
        $token = DocumentLink::for($invoice)->token;

        $this->followingRedirects()
            ->get("/i/{$token}")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_an_unknown_token_is_not_found(): void
    {
        $this->get('/i/abcdefghij')->assertNotFound();
    }

    /**
     * الرابط بيموت بعد أسبوع.
     *
     * والمنتهي بيدّي نفس رد التوكن الغلط — فمحدش يقدر يفرّق بين توكن
     * اتخترع وتوكن حقيقي خلص.
     */
    public function test_an_expired_link_is_refused(): void
    {
        $invoice = $this->sale('2026-11-19', 6_000);
        $link = DocumentLink::for($invoice);

        Carbon::setTestNow(now()->addDays(8));

        $this->get("/i/{$link->token}")->assertNotFound();

        Carbon::setTestNow();
    }

    /** نفس المستند بياخد نفس الرابط — مش صف جديد كل فتحة */
    public function test_the_same_document_reuses_its_link(): void
    {
        $invoice = $this->sale('2026-11-19', 6_000);

        $first = DocumentLink::for($invoice)->token;
        $second = DocumentLink::for($invoice)->token;

        $this->assertSame($first, $second);
        $this->assertSame(1, DocumentLink::count());
    }

    public function test_opening_the_link_is_counted(): void
    {
        $invoice = $this->sale('2026-11-19', 6_000);
        $link = DocumentLink::for($invoice);

        $this->get("/i/{$link->token}");

        $this->assertSame(1, $link->fresh()->hits);
        $this->assertNotNull($link->fresh()->last_seen_at);
    }

    /** التوكن عشوائي مش تسلسلي — وإلا أي حد يزوّد واحد ويشوف فاتورة غيره */
    public function test_tokens_are_not_guessable_from_each_other(): void
    {
        $first = DocumentLink::for($this->sale('2026-11-19', 1_000))->token;
        $second = DocumentLink::for($this->sale('2026-11-20', 1_000))->token;

        $this->assertNotSame($first, $second);
        $this->assertSame(10, strlen($first));
    }

    // ── مساعدات ──────────────────────────────────────────────────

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
}
