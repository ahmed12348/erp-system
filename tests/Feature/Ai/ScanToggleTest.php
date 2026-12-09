<?php

namespace Tests\Feature\Ai;

use App\Models\Invoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AiService;
use App\Services\AppSettingService;
use App\Services\InvoiceDraftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * قفل «مسح فاتورة» و«مسح طلب».
 *
 * الميزة مقفولة افتراضيًا، والمدير بيفتحها من الشاشة. اللي بيتختبر
 * هنا تلات حاجات مع بعض: الزرار بيختفي، **والمسار بيتقفل** (الزرار
 * المخفي لوحده مش قفل)، والمسودات القديمة بتفضل شغّالة.
 *
 * و«اسأل السيستم» بره الحكاية دي خالص.
 */
class ScanToggleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->admin();

        // المساعد نفسه شغّال — إحنا بنختبر مفتاح المسح لوحده
        config()->set('ai.enabled', true);
        config()->set('prism.providers.gemini.api_key', 'test-key');
    }

    // ── الافتراضي ─────────────────────────────────────────────────

    public function test_scanning_is_off_until_someone_turns_it_on(): void
    {
        $this->assertFalse(app(AiService::class)->scanEnabled());
    }

    public function test_the_assistant_stays_on_while_scanning_is_off(): void
    {
        $this->assertTrue(app(AiService::class)->isEnabled());
        $this->assertFalse(app(AiService::class)->scanEnabled());
    }

    /** المساعد كله مقفول يقفل المسح بالتبعية — مفيش قراءة من غير موديل */
    public function test_closing_the_whole_assistant_closes_scanning_too(): void
    {
        app(AppSettingService::class)->put(AiService::SCAN_SETTING, true);
        config()->set('ai.enabled', false);

        $this->assertFalse(app(AiService::class)->scanEnabled());
    }

    // ── المسار ────────────────────────────────────────────────────

    public function test_the_scan_route_is_closed_while_the_setting_is_off(): void
    {
        $this->actingAs($this->admin)
            ->post('/ai/scan-invoice', [
                'type' => 'sale',
                'file' => UploadedFile::fake()->create('invoice.jpg', 40, 'image/jpeg'),
            ])
            ->assertNotFound();
    }

    public function test_the_preparation_scan_route_is_closed_too(): void
    {
        $this->actingAs($this->admin)
            ->post('/ai/scan-preparation-order', [
                'file' => UploadedFile::fake()->create('order.jpg', 40, 'image/jpeg'),
            ])
            ->assertNotFound();
    }

    /** مفتوح؟ المسار بيرجع يشتغل — مش 404 على كل حال */
    public function test_turning_it_on_opens_the_route(): void
    {
        app(AppSettingService::class)->put(AiService::SCAN_SETTING, true);

        $response = $this->actingAs($this->admin)
            ->post('/ai/scan-invoice', [
                'type' => 'sale',
                'file' => UploadedFile::fake()->create('invoice.jpg', 40, 'image/jpeg'),
            ]);

        $this->assertNotSame(404, $response->status());
    }

    // ── الزراير ───────────────────────────────────────────────────

    public function test_the_pages_hide_the_scan_button_while_it_is_off(): void
    {
        $this->actingAs($this->admin)
            ->get('/sales')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('aiScanEnabled', false));
    }

    public function test_the_pages_show_it_once_it_is_on(): void
    {
        app(AppSettingService::class)->put(AiService::SCAN_SETTING, true);

        $this->actingAs($this->admin)
            ->get('/sales')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('aiScanEnabled', true));
    }

    /** «اسأل السيستم» مفتاحه لوحده وبيفضل شغّال */
    public function test_the_chat_flag_is_untouched(): void
    {
        $this->actingAs($this->admin)
            ->get('/sales')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('aiScanEnabled', false)
                ->where('aiEnabled', true)
            );
    }

    // ── المسودات القديمة ──────────────────────────────────────────

    /**
     * اللي اتمسح قبل القفل بيفضل يتفتح.
     *
     * القفل بيمنع قراءة **جديدة**، مش بيخفي شغل اتعمل خلاص — المسودة
     * دي ورقة في انتظار المراجعة، ولو اختفت بيبقى شغل ضاع.
     */
    public function test_an_existing_draft_still_opens_while_scanning_is_off(): void
    {
        Warehouse::create(['name' => 'المخزن الرئيسي']);

        $draft = app(InvoiceDraftService::class)->createFromScan([
            'type' => Invoice::TYPE_SALE,
            'form' => [
                'date' => now()->toDateString(),
                'items' => [],
            ],
            'review' => ['party' => null, 'fields' => [], 'items' => []],
        ], $this->admin);

        $this->actingAs($this->admin)
            ->get('/sales/drafts/'.$draft->id)
            ->assertOk();
    }

    // ── الشاشة ────────────────────────────────────────────────────

    public function test_the_admin_can_turn_scanning_on_from_the_screen(): void
    {
        $this->actingAs($this->admin)
            ->put('/settings/ai', ['scan_enabled' => true])
            ->assertRedirect();

        $this->assertTrue(app(AiService::class)->scanEnabled());
    }

    public function test_the_screen_shows_the_current_state(): void
    {
        $this->actingAs($this->admin)
            ->get('/settings/ai')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('settings/Ai')
                ->where('scanEnabled', false)
                ->where('assistantEnabled', true)
            );
    }

    public function test_only_an_admin_reaches_the_screen(): void
    {
        $this->actingAs($this->accountant())
            ->get('/settings/ai')
            ->assertForbidden();
    }

    public function test_an_accountant_cannot_flip_the_switch(): void
    {
        $this->actingAs($this->accountant())
            ->put('/settings/ai', ['scan_enabled' => true])
            ->assertForbidden();

        $this->assertFalse(app(AiService::class)->scanEnabled());
    }

    /** الإعداد المحفوظ بيعلو على اللي في `.env` */
    public function test_the_saved_setting_beats_the_env_default(): void
    {
        config()->set('ai.scan_enabled', true);
        app(AppSettingService::class)->put(AiService::SCAN_SETTING, false);

        $this->assertFalse(app(AiService::class)->scanEnabled());
    }
}
