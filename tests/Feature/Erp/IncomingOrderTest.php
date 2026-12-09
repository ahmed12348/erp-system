<?php

namespace Tests\Feature\Erp;

use App\Models\Customer;
use App\Models\IncomingOrder;
use App\Models\PreparationOrder;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\Erp\IncomingOrderReceived;
use App\Services\IncomingOrderService;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * الطلبات الواردة — صندوق وارد لصور الطلبات اللي بتيجي من التجار.
 *
 * الورقة دي مابتحسبش حاجة: مفيش مخزون ولا رصيد ولا سعر. اللي بيتختبر
 * هنا هو **الحالة**: مين ماسك الورقة، وإمتى بتتقفل، وإزاي بتتحوّل
 * لطلب تحضير من غير ما تتكتب مرتين.
 */
class IncomingOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sales;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->admin = $this->admin();
        $this->sales = $this->salesUser();
        $this->customer = Customer::create([
            'name' => 'مؤسسة النور', 'price_tier' => 'sale', 'credit_limit' => 100_000,
        ]);
    }

    // ── الرفع ─────────────────────────────────────────────────────

    public function test_a_sales_user_can_upload_an_order_photo(): void
    {
        $this->actingAs($this->sales)
            ->post('/incoming-orders', [
                'customer_id' => $this->customer->id,
                'note' => 'عايزها قبل الضهر',
                'priority' => 'urgent',
                'images' => [UploadedFile::fake()->create('whatsapp.jpg', 40, 'image/jpeg')],
            ])
            ->assertRedirect();

        $order = IncomingOrder::sole();

        $this->assertSame(IncomingOrder::STATUS_NEW, $order->status);
        $this->assertSame(IncomingOrder::PRIORITY_URGENT, $order->priority);
        $this->assertSame($this->sales->id, $order->user_id);
        $this->assertSame(1, $order->attachments()->count());
    }

    /** الورقة بتوصل على واتساب من رقم محدش سجّله — فالتاجر اختياري */
    public function test_the_trader_is_optional(): void
    {
        $this->actingAs($this->sales)
            ->post('/incoming-orders', [
                'images' => [UploadedFile::fake()->create('order.jpg', 40, 'image/jpeg')],
            ])
            ->assertRedirect();

        $this->assertNull(IncomingOrder::sole()->customer_id);
    }

    public function test_more_than_one_image_goes_on_one_note(): void
    {
        $this->actingAs($this->sales)
            ->post('/incoming-orders', [
                'images' => [
                    UploadedFile::fake()->create('one.jpg', 40, 'image/jpeg'),
                    UploadedFile::fake()->create('two.jpg', 40, 'image/jpeg'),
                    UploadedFile::fake()->create('three.pdf', 100, 'application/pdf'),
                ],
            ])
            ->assertRedirect();

        $this->assertSame(3, IncomingOrder::sole()->attachments()->count());
    }

    /** ورقة من غير صورة مش ورقة */
    public function test_an_order_without_an_image_is_rejected(): void
    {
        $this->actingAs($this->sales)
            ->post('/incoming-orders', ['note' => 'من غير صورة'])
            ->assertSessionHasErrors('images');

        $this->assertSame(0, IncomingOrder::query()->count());
    }

    // ── التنبيه ───────────────────────────────────────────────────

    public function test_uploading_notifies_the_people_who_prepare_orders(): void
    {
        Notification::fake();

        $this->actingAs($this->sales)
            ->post('/incoming-orders', [
                'images' => [UploadedFile::fake()->create('order.jpg', 40, 'image/jpeg')],
            ]);

        Notification::assertSentTo($this->admin, IncomingOrderReceived::class);
    }

    /**
     * مين بيحضّر بيفرق من مكان لمكان، فالأدوار بتتظبّط من `.env`.
     *
     * بنقفل المدير ونفتح المندوب، والتنبيه بيمشي ورا الإعداد.
     */
    public function test_the_notified_roles_follow_the_setting(): void
    {
        Notification::fake();
        config()->set('notifications.types.incoming_order.roles', ['sales']);

        $other = $this->salesUser();

        $this->actingAs($this->sales)
            ->post('/incoming-orders', [
                'images' => [UploadedFile::fake()->create('order.jpg', 40, 'image/jpeg')],
            ]);

        Notification::assertSentTo($other, IncomingOrderReceived::class);
        Notification::assertNotSentTo($this->admin, IncomingOrderReceived::class);
    }

    // ── المسك ─────────────────────────────────────────────────────

    /**
     * فتح الورقة هو اللي بيمسكها — ده كل الهدف من «قيد التنفيذ».
     */
    public function test_opening_an_order_puts_your_name_on_it(): void
    {
        $order = $this->note();

        $this->actingAs($this->sales)
            ->get('/incoming-orders/'.$order->id)
            ->assertOk();

        $order->refresh();

        $this->assertSame(IncomingOrder::STATUS_IN_PROGRESS, $order->status);
        $this->assertSame($this->sales->id, $order->claimed_by);
        $this->assertNotNull($order->claimed_at);
    }

    /** اللي ماسكها مابتتسحبش منه لما حد تاني يفتح */
    public function test_a_second_viewer_does_not_take_the_order_over(): void
    {
        $order = $this->note();

        $this->actingAs($this->sales)->get('/incoming-orders/'.$order->id);
        $this->actingAs($this->admin)->get('/incoming-orders/'.$order->id);

        $this->assertSame($this->sales->id, $order->refresh()->claimed_by);
    }

    public function test_the_screen_shows_who_is_holding_the_order(): void
    {
        $order = $this->note();

        $this->actingAs($this->sales)->get('/incoming-orders/'.$order->id);

        $this->actingAs($this->admin)
            ->get('/incoming-orders/'.$order->id)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('incoming-orders/Show')
                ->where('order.claimedBy', $this->sales->name)
                ->where('order.statusLabel', 'قيد التنفيذ')
            );
    }

    // ── التحويل لطلب تحضير ────────────────────────────────────────

    /** الفورم بيتفتح والتاجر متملّي والصور جنبه */
    public function test_the_preparation_form_opens_prefilled_from_the_note(): void
    {
        $order = $this->note();

        $this->actingAs($this->admin)
            ->get('/preparation-orders/create?incoming_order='.$order->id)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('preparation-orders/Create')
                ->where('incoming.id', $order->id)
                ->where('incoming.customerId', $this->customer->id)
                ->count('incoming.images', 1)
            );
    }

    public function test_saving_the_preparation_order_closes_the_note(): void
    {
        $order = $this->note();
        $product = $this->stockedProduct();

        $this->actingAs($this->admin)
            ->post('/preparation-orders', [
                'customer_id' => $this->customer->id,
                'warehouse_id' => Warehouse::sole()->id,
                'date' => Carbon::today()->toDateString(),
                'incoming_order_id' => $order->id,
                'items' => [['product_id' => $product->id, 'quantity' => 4]],
            ])
            ->assertRedirect();

        $order->refresh();

        $this->assertSame(IncomingOrder::STATUS_DONE, $order->status);
        $this->assertSame(PreparationOrder::sole()->id, $order->preparation_order_id);
        $this->assertNotNull($order->done_at);
    }

    /**
     * ورقة اتقفلت مابتترجعش تتقفل تاني.
     *
     * لينك قديم في تاب مفتوح من ساعة مايعرفش إن حد تاني خلّصها،
     * والمفروض يعمل طلب عادي مش يربطه بورقة خلصانة.
     */
    public function test_a_closed_note_is_not_offered_again(): void
    {
        $order = $this->note();
        $order->forceFill(['status' => IncomingOrder::STATUS_DONE])->save();

        $this->actingAs($this->admin)
            ->get('/preparation-orders/create?incoming_order='.$order->id)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('incoming', null));
    }

    /**
     * رقم الورقة اللي جاي كمصفوفة بيتعامل معاه كأنه مش موجود.
     *
     * `?incoming_order[]=1&incoming_order[]=2` بتوصل مصفوفة، و`find()`
     * بمصفوفة بترجّع مجموعة مش سطر — فالفورم بيتفتح عادي من غير ورقة
     * بدل ما يقع.
     */
    public function test_a_list_of_ids_in_the_query_string_is_ignored(): void
    {
        $order = $this->note();

        $this->actingAs($this->admin)
            ->get('/preparation-orders/create?incoming_order[]='.$order->id.'&incoming_order[]=99')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('incoming', null));
    }

    public function test_a_plain_preparation_order_still_works(): void
    {
        $product = $this->stockedProduct();

        $this->actingAs($this->admin)
            ->post('/preparation-orders', [
                'customer_id' => $this->customer->id,
                'warehouse_id' => Warehouse::sole()->id,
                'date' => Carbon::today()->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => 2]],
            ])
            ->assertRedirect();

        $this->assertSame(1, PreparationOrder::query()->count());
    }

    // ── الإلغاء والقايمة ──────────────────────────────────────────

    public function test_an_order_can_be_cancelled(): void
    {
        $order = $this->note();

        $this->actingAs($this->admin)
            ->post('/incoming-orders/'.$order->id.'/cancel')
            ->assertRedirect();

        $this->assertSame(IncomingOrder::STATUS_CANCELLED, $order->refresh()->status);
    }

    /** المستعجل فوق — ده السبب الوحيد اللي خلّى الأولوية موجودة */
    public function test_urgent_orders_sort_to_the_top(): void
    {
        $this->note();
        $urgent = $this->note(priority: IncomingOrder::PRIORITY_URGENT);

        $rows = app(IncomingOrderService::class)->query()->get();

        $this->assertSame($urgent->id, $rows->first()?->id);
    }

    public function test_the_list_filters_by_status(): void
    {
        $this->note();
        $done = $this->note();
        $done->forceFill(['status' => IncomingOrder::STATUS_DONE])->save();

        $this->actingAs($this->admin)
            ->get('/incoming-orders?status=pending')
            ->assertInertia(fn (AssertableInertia $page) => $page->count('orders.data', 1));
    }

    // ── العدّاد والصلاحيات ────────────────────────────────────────

    /** بادچ القائمة الجانبية — الجديد بس، مش اللي حد ماسكه */
    public function test_the_sidebar_counts_only_untouched_orders(): void
    {
        $this->note();
        $held = $this->note();
        $held->forceFill(['status' => IncomingOrder::STATUS_IN_PROGRESS])->save();

        $this->actingAs($this->admin)
            ->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('incomingOrdersNew', 1));
    }

    public function test_a_user_without_the_ability_is_blocked(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->get('/incoming-orders')
            ->assertForbidden();
    }

    // ── سجل النشاط ────────────────────────────────────────────────

    public function test_the_activity_log_records_the_upload(): void
    {
        $order = $this->note();

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'incoming_order',
            'subject_type' => $order->getMorphClass(),
            'subject_id' => $order->id,
        ]);
    }

    // ── مساعدات ───────────────────────────────────────────────────

    private function note(string $priority = IncomingOrder::PRIORITY_NORMAL): IncomingOrder
    {
        return app(IncomingOrderService::class)->create(
            ['customer_id' => $this->customer->id, 'priority' => $priority],
            [UploadedFile::fake()->create('order.jpg', 40, 'image/jpeg')],
            $this->sales,
        );
    }

    /** صنف عليه رصيد — الطلب بيحجز، فلازم يكون فيه حاجة تتحجز */
    private function stockedProduct(): Product
    {
        $warehouse = Warehouse::firstOrCreate(['name' => 'المخزن الرئيسي']);

        $product = Product::create([
            'sku' => 'P-1', 'name' => 'ماسورة', 'unit' => 'متر',
            'purchase_price' => 10, 'average_cost' => 10, 'sale_price' => 25, 'min_stock' => 0,
        ]);

        $supplier = Supplier::create(['name' => 'مورد', 'currency' => 'EGP']);

        app(PurchaseService::class)->createPurchase([
            'supplier_id' => $supplier->id,
            'warehouse_id' => $warehouse->id,
            'date' => Carbon::today()->subDay()->toDateString(),
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'items' => [['product_id' => $product->id, 'quantity' => 50, 'unit_price' => 10]],
        ], $this->admin);

        return $product;
    }
}
