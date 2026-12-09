<?php

namespace Tests\Feature\Ai;

use App\Models\Customer;
use App\Models\PreparationOrder;
use App\Models\Product;
use App\Models\ProductAlias;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\PrismFake;
use Prism\Prism\Testing\StructuredResponseFake;
use Tests\TestCase;

/**
 * «مسح طلب» — من رفع الصورة لحد حجز الكميات.
 *
 * قراءة الصورة متزيّفة بالكامل: `Prism::fake()` بيرجّع الـ JSON اللي
 * كنا متوقعينه من الموديل، فاللي بيتختبر هنا هو المطابقة وبناء
 * المسودة والتأكيد — مش الموديل نفسه.
 *
 * **بيت القصيد في الملف ده إن المسودة مابتحجزش.** الطلب المفتوح
 * بيخصم من المتاح للبيع في النظام كله، فورقة اتمسحت غلط كانت هتقفل
 * بضاعة على تاجر محدش طلبها لحد ما حد ياخد باله.
 */
class ScanPreparationOrderTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $product;

    private Product $other;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('prism.providers.gemini.api_key', 'test-key');
        config()->set('ai.enabled', true);
        config()->set('ai.provider', 'gemini');
        // قراءة الصور مقفولة افتراضيًا — والملف ده كله بيختبرها
        config()->set('ai.scan_enabled', true);

        RateLimiter::clear('ai-scan');
        Storage::fake('local');

        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي']);

        $this->customer = Customer::create([
            'name' => 'محمد عبد الله',
            'phone' => '01012345678',
            'price_tier' => 'sale',
        ]);

        $this->product = Product::create([
            'sku' => 'HA-9001', 'name' => 'خلاط كهربائي', 'unit' => 'قطعة',
            'purchase_price' => 100, 'average_cost' => 100, 'sale_price' => 180, 'min_stock' => 0,
        ]);

        $this->other = Product::create([
            'sku' => 'HA-9002', 'name' => 'مكواة بخار', 'unit' => 'قطعة',
            'purchase_price' => 50, 'average_cost' => 50, 'sale_price' => 90, 'min_stock' => 0,
        ]);

        foreach ([$this->product, $this->other] as $product) {
            StockMovement::create([
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouse->id,
                'type' => StockMovement::TYPE_IN,
                'quantity' => 100,
                'unit_cost' => $product->purchase_price,
                'average_cost_after' => $product->purchase_price,
                'date' => now()->subMonth()->toDateString(),
            ]);
        }
    }

    // ── المسح ─────────────────────────────────────────────────────

    public function test_it_creates_a_draft_from_the_image(): void
    {
        $this->fakeReading();

        $this->scan()
            ->assertOk()
            ->assertJsonStructure(['draftId', 'redirect']);

        $draft = PreparationOrder::sole();

        $this->assertTrue($draft->isDraft());
        $this->assertSame($this->customer->id, $draft->customer_id);
        $this->assertNotNull($draft->scanned_at);
    }

    /** الأصناف بتتطابق بالاسم، والكميات بتتقرا من نص فيه وحدة */
    public function test_it_matches_the_products_and_reads_the_quantities(): void
    {
        $this->fakeReading();

        $this->scan()->assertOk();

        $items = PreparationOrder::sole()->scan_payload['form']['items'];

        $this->assertSame($this->product->id, $items[0]['product_id']);
        // «٣ ق» — أرقام هندية ووحدة مختصرة، زي الورق بالظبط
        $this->assertEquals(3, $items[0]['quantity']);
        $this->assertSame($this->other->id, $items[1]['product_id']);
        $this->assertEquals(2, $items[1]['quantity']);
    }

    /** الصنف اللي ما اتطابقش بيرجع من غير `product_id` ومتعلّم للمراجعة */
    public function test_an_unmatched_product_is_flagged_for_review(): void
    {
        $this->fakeReading(items: [
            ['code' => null, 'name' => 'حاجة مش موجودة', 'quantity' => '٥'],
        ]);

        $this->scan()->assertOk();

        $payload = PreparationOrder::sole()->scan_payload;

        $this->assertNull($payload['form']['items'][0]['product_id']);
        $this->assertSame('none', $payload['review']['items'][0]['confidence']);
        $this->assertSame('حاجة مش موجودة', $payload['review']['items'][0]['extracted']['name']);
    }

    /** الاسم البديل اللي النظام اتعلّمه قبل كده بيطابق على طول */
    public function test_a_learned_alias_matches_exactly(): void
    {
        ProductAlias::create([
            'product_id' => $this->product->id,
            'alias' => 'خلاط',
        ]);

        $this->fakeReading(items: [
            ['code' => null, 'name' => 'خلاط', 'quantity' => '٤'],
        ]);

        $this->scan()->assertOk();

        $review = PreparationOrder::sole()->scan_payload['review']['items'][0];

        $this->assertSame('exact', $review['confidence']);
        $this->assertSame('alias', $review['via']);
    }

    /**
     * اسم التاجر لما يتكرر في سطور الأصناف بيترجع لمكانه.
     *
     * على الدفتر المكتوب بخط اليد الاسم بيتكتب في أول سطر، والموديل
     * ساعات بيقرا السطور كلها كأصناف.
     */
    public function test_the_party_is_pulled_back_out_of_the_item_rows(): void
    {
        $this->fakeReading(
            party: 'مكواة بخار',
            items: [
                ['code' => null, 'name' => 'محمد عبد الله', 'quantity' => null],
                ['code' => null, 'name' => 'خلاط كهربائي', 'quantity' => '٣'],
                ['code' => null, 'name' => 'مكواة بخار', 'quantity' => '٢'],
            ],
        );

        $this->scan()->assertOk();

        $draft = PreparationOrder::sole();

        $this->assertSame($this->customer->id, $draft->customer_id);
        $this->assertCount(2, $draft->scan_payload['form']['items']);
    }

    /** الصورة بتتعلّق على المسودة عشان تفضل جنب الفورم */
    public function test_the_image_is_attached_to_the_draft(): void
    {
        $this->fakeReading();

        $this->scan()->assertOk();

        $this->assertCount(1, PreparationOrder::sole()->attachments);
    }

    // ── المسودة مابتحجزش ──────────────────────────────────────────

    /** **بيت القصيد**: المسودة بره حساب المتاح تمامًا */
    public function test_a_draft_reserves_nothing(): void
    {
        $inventory = app(InventoryService::class);

        $before = $inventory->availableFor($this->product->id, $this->warehouse->id);

        $this->fakeReading();
        $this->scan()->assertOk();

        $this->assertSame(
            $before,
            $inventory->availableFor($this->product->id, $this->warehouse->id),
        );
        $this->assertSame(0.0, $inventory->reservedFor($this->product->id));
    }

    /** ومافيش بنود اتكتبت — الصنف ممكن يكون لسه ما اتطابقش */
    public function test_a_draft_writes_no_item_rows(): void
    {
        $this->fakeReading();
        $this->scan()->assertOk();

        $this->assertSame(0, PreparationOrder::sole()->items()->count());
    }

    // ── المراجعة والتأكيد ─────────────────────────────────────────

    public function test_the_draft_page_shows_the_form_the_image_and_the_review(): void
    {
        $this->fakeReading();
        $this->scan()->assertOk();

        $draft = PreparationOrder::sole();

        $this->actingAs($this->admin())
            ->get("/preparation-orders/drafts/{$draft->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('preparation-orders/Draft')
                ->where('draft.form.customer_id', $this->customer->id)
                ->has('draft.review.items', 2)
                ->has('draft.image')
                // الكتالوج من غير أسعار — الورقة بتروح للمخزن
                ->missing('products.0.salePrice')
                ->missing('products.0.averageCost')
                ->etc()
            );
    }

    /** حفظ المسودة بيحفظ المراجعة ولسه مابيحجزش */
    public function test_saving_the_draft_keeps_it_a_draft(): void
    {
        $draft = $this->scannedDraft();

        $this->actingAs($this->admin())
            ->put("/preparation-orders/drafts/{$draft->id}", [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'date' => now()->toDateString(),
                'items' => [
                    ['product_id' => $this->product->id, 'quantity' => 7],
                ],
            ])->assertRedirect();

        $this->assertTrue($draft->fresh()->isDraft());
        $this->assertSame(0.0, app(InventoryService::class)->reservedFor($this->product->id));
    }

    /** «تأكيد الطلب» — دلوقتي بس بيتحجز */
    public function test_confirming_opens_the_order_and_reserves(): void
    {
        $draft = $this->scannedDraft();

        $this->actingAs($this->admin())
            ->post("/preparation-orders/drafts/{$draft->id}/confirm", [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'date' => now()->toDateString(),
                'items' => [
                    ['product_id' => $this->product->id, 'quantity' => 3],
                    ['product_id' => $this->other->id, 'quantity' => 2],
                ],
            ])->assertRedirect();

        $order = $draft->fresh();

        $this->assertSame(PreparationOrder::STATUS_OPEN, $order->status);
        $this->assertCount(2, $order->items);
        $this->assertSame(3.0, app(InventoryService::class)->reservedFor($this->product->id));
    }

    /** التأكيد بيعدّي على فحص المتاح زي أي طلب اتكتب بالإيد */
    public function test_confirming_checks_the_available_stock(): void
    {
        $draft = $this->scannedDraft();

        $this->actingAs($this->admin())
            ->post("/preparation-orders/drafts/{$draft->id}/confirm", [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'date' => now()->toDateString(),
                'items' => [
                    ['product_id' => $this->product->id, 'quantity' => 500],
                ],
            ])->assertSessionHasErrors('items.0.quantity');

        $this->assertTrue($draft->fresh()->isDraft());
    }

    /** التأكيد محتاج تاجر — المسودة بتعدّي من غيره */
    public function test_confirming_requires_a_customer(): void
    {
        $draft = $this->scannedDraft();

        $this->actingAs($this->admin())
            ->post("/preparation-orders/drafts/{$draft->id}/confirm", [
                'warehouse_id' => $this->warehouse->id,
                'date' => now()->toDateString(),
                'items' => [
                    ['product_id' => $this->product->id, 'quantity' => 3],
                ],
            ])->assertSessionHasErrors('customer_id');
    }

    /** التصحيح بيتعلّم كاسم بديل — المسح الجاي يعرفه لوحده */
    public function test_a_corrected_match_is_remembered_as_an_alias(): void
    {
        $this->fakeReading(items: [
            ['code' => null, 'name' => 'خلاط صيني', 'quantity' => '٣'],
        ]);

        $this->scan()->assertOk();

        $draft = PreparationOrder::sole();

        $this->actingAs($this->admin())
            ->put("/preparation-orders/drafts/{$draft->id}", [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'date' => now()->toDateString(),
                'items' => [
                    ['product_id' => $this->product->id, 'quantity' => 3],
                ],
            ])->assertRedirect();

        $this->assertDatabaseHas('product_aliases', [
            'product_id' => $this->product->id,
            'alias' => 'خلاط صيني',
        ]);
    }

    public function test_a_draft_can_be_discarded(): void
    {
        $draft = $this->scannedDraft();

        $this->actingAs($this->admin())
            ->delete("/preparation-orders/drafts/{$draft->id}")
            ->assertRedirect('/preparation-orders');

        $this->assertDatabaseMissing('preparation_orders', ['id' => $draft->id]);
    }

    /** الطلب المؤكّد مالوش شاشة مسودة */
    public function test_a_confirmed_order_has_no_draft_page(): void
    {
        $draft = $this->scannedDraft();

        $draft->update(['status' => PreparationOrder::STATUS_OPEN]);

        $this->actingAs($this->admin())
            ->get("/preparation-orders/drafts/{$draft->id}")
            ->assertNotFound();
    }

    // ── القايمة ───────────────────────────────────────────────────

    public function test_the_list_marks_the_draft(): void
    {
        $this->scannedDraft();

        $this->actingAs($this->admin())
            ->get('/preparation-orders')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('orders.data.0.isDraft', true)
                ->where('orders.data.0.statusLabel', 'مسودة')
                ->etc()
            );
    }

    /** وفيه فلتر على المسودات */
    public function test_the_list_can_filter_on_drafts(): void
    {
        $this->scannedDraft();

        $this->actingAs($this->admin())
            ->get('/preparation-orders?status=draft')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('orders.data', 1)
                ->etc()
            );
    }

    // ── الصلاحية ──────────────────────────────────────────────────

    /**
     * المندوب بيمسح طلبات زي ما بيفتحها بالإيد.
     *
     * المسح طريقة تانية لنفس الحاجة مش باب جانبي — ومفيش أسعار على
     * الورقة أصلاً، فمفيش حاجة حسّاسة بتتكشف.
     */
    public function test_a_sales_user_can_scan_an_order(): void
    {
        $this->fakeReading();

        $this->actingAs($this->salesUser())
            ->postJson('/ai/scan-preparation-order', ['file' => $this->image()])
            ->assertOk();
    }

    public function test_a_guest_cannot_scan(): void
    {
        $this->postJson('/ai/scan-preparation-order', ['file' => $this->image()])
            ->assertUnauthorized();
    }

    // ── مساعدات ───────────────────────────────────────────────────

    /** مسودة جاهزة من مسح ناجح */
    private function scannedDraft(): PreparationOrder
    {
        $this->fakeReading();
        $this->scan()->assertOk();

        return PreparationOrder::sole();
    }

    /**
     * قراءة متزيّفة من الموديل.
     *
     * الكميات بأرقام هندية ووحدة مختصرة — زي ما بتترجع من الورق
     * المكتوب بخط اليد بالظبط.
     *
     * @param  list<array<string, mixed>>|null  $items
     */
    private function fakeReading(?string $party = null, ?array $items = null): PrismFake
    {
        return Prism::fake([
            StructuredResponseFake::make()->withStructured([
                'party_name' => $party ?? 'محمد عبد الله',
                'party_phone' => null,
                'date' => now()->toDateString(),
                'notes' => 'التسليم بكرة الصبح',
                'items' => $items ?? [
                    ['code' => null, 'name' => 'خلاط كهربائي', 'quantity' => '٣ ق'],
                    ['code' => null, 'name' => 'مكواة بخار', 'quantity' => '٢'],
                ],
            ]),
        ]);
    }

    private function scan(?UploadedFile $file = null): TestResponse
    {
        return $this->actingAs($this->admin())->postJson('/ai/scan-preparation-order', [
            'file' => $file ?? $this->image(),
        ]);
    }

    private function image(string $name = 'order.jpg'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 40, 'image/jpeg');
    }
}
