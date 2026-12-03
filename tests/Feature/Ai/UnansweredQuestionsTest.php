<?php

namespace Tests\Feature\Ai;

use App\Jobs\AnswerWhatsAppMessage;
use App\Models\UnansweredQuestion;
use App\Models\User;
use App\Services\UnansweredQuestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Tests\Support\RoutesQuestions;
use Tests\TestCase;

/**
 * الأسئلة اللي المساعد ما قدرش يجاوب عليها.
 *
 * «مش متاح عندي» كانت بتروح في الهوا: المستخدم بيسمعها، والمدير
 * عمره ما يعرف إن حد سأل. دلوقتي الموديل بيعلّم رده بـ `[مش_متاح]`،
 * إحنا بنشيل العلامة قبل ما المستخدم يشوفها، والسؤال بيتسجّل.
 *
 * بيت القصيد في الملف ده حاجتين: **العلامة عمرها ما توصل للمستخدم**،
 * و**التسجيل عمره ما يوقّع الرد**.
 */
class UnansweredQuestionsTest extends TestCase
{
    use RefreshDatabase, RoutesQuestions;

    private const MARKER = UnansweredQuestionService::MARKER;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('prism.providers.gemini.api_key', 'test-key');
        config()->set('ai.enabled', true);
        config()->set('ai.provider', 'gemini');

        RateLimiter::clear('ai-chat');
    }

    // ── التسجيل من الشات ──────────────────────────────────────────

    public function test_a_marked_answer_is_logged_with_who_asked_and_where(): void
    {
        Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText(
                self::MARKER.' مش متاح عندي بيانات المرتجعات.'
            ),
        ]);

        $admin = $this->admin();

        $this->actingAs($admin)
            ->postJson('/ai/chat', ['message' => 'المرتجعات عاملة إيه الشهر ده؟'])
            ->assertOk();

        $logged = UnansweredQuestion::sole();

        $this->assertSame($admin->id, $logged->user_id);
        $this->assertSame('المرتجعات عاملة إيه الشهر ده؟', $logged->question);
        $this->assertSame('sales', $logged->domains);
        $this->assertSame(UnansweredQuestion::CHANNEL_CHAT, $logged->channel);
        $this->assertNotNull($logged->created_at);
    }

    /** العلامة علامة داخلية — المستخدم ما يشوفهاش */
    public function test_the_marker_never_reaches_the_user(): void
    {
        Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText(
                self::MARKER.' مش متاح عندي بيانات المرتجعات.'
            ),
        ]);

        $this->actingAs($this->admin())
            ->postJson('/ai/chat', ['message' => 'المرتجعات؟'])
            ->assertOk()
            ->assertJsonPath('reply.content', 'مش متاح عندي بيانات المرتجعات.');
    }

    /** ولا تفضل في تاريخ المحادثة كمان */
    public function test_the_marker_is_not_kept_in_the_conversation(): void
    {
        Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText(self::MARKER.' مش متاح.'),
        ]);

        $user = $this->admin();

        $this->actingAs($user)->postJson('/ai/chat', ['message' => 'المرتجعات؟']);

        $this->actingAs($user)
            ->getJson('/ai/chat')
            ->assertOk()
            ->assertJsonPath('messages.1.content', 'مش متاح.');
    }

    /**
     * الموديل التزم بالتعليمة حرفيًا ووقف عند العلامة.
     *
     * من غير الحماية دي المستخدم كان هياخد رسالة فاضية.
     */
    public function test_a_marker_only_answer_still_says_something(): void
    {
        Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText(self::MARKER),
        ]);

        $this->actingAs($this->admin())
            ->postJson('/ai/chat', ['message' => 'المرتجعات؟'])
            ->assertOk()
            ->assertJsonPath('reply.content', 'مش متاح عندي الحاجة دي.');

        $this->assertSame(1, UnansweredQuestion::count());
    }

    public function test_an_answered_question_is_not_logged(): void
    {
        Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText('مبيعات الشهر 42,000 ج.م.'),
        ]);

        $this->actingAs($this->admin())
            ->postJson('/ai/chat', ['message' => 'مبيعات الشهر كام؟'])
            ->assertOk();

        $this->assertSame(0, UnansweredQuestion::count());
    }

    /**
     * «مفيش بيانات» مش «مفيش أداة».
     *
     * الفرق ده هو كل حكاية الشاشة: لو سجّلنا الفاضي كفجوة، القايمة
     * هتمتلي بأسئلة الأداة بتاعتها موجودة أصلاً.
     */
    public function test_an_empty_result_is_an_answer_not_a_gap(): void
    {
        Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText('لسه مفيش فواتير بيع في السيستم.'),
        ]);

        $this->actingAs($this->admin())
            ->postJson('/ai/chat', ['message' => 'آخر فاتورة بيع؟'])
            ->assertOk();

        $this->assertSame(0, UnansweredQuestion::count());
    }

    /** الموديل نسي العلامة — الجملة بتمسكه */
    public function test_a_forgotten_marker_is_caught_by_the_wording(): void
    {
        Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText('مش متاح عندي حاجة عن المصروفات.'),
        ]);

        $this->actingAs($this->admin())
            ->postJson('/ai/chat', ['message' => 'المصروفات كام؟'])
            ->assertOk();

        $this->assertSame(1, UnansweredQuestion::count());
    }

    /** واقتباس الجملة جوه رد سليم مش رفض */
    public function test_the_phrase_inside_a_real_answer_is_not_a_gap(): void
    {
        Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText(
                'مبيعات الشهر 42,000 ج.م. نسبة الربح مش متاح عندي رقمها دلوقتي.'
            ),
        ]);

        $this->actingAs($this->admin())
            ->postJson('/ai/chat', ['message' => 'مبيعات الشهر كام؟'])
            ->assertOk();

        $this->assertSame(0, UnansweredQuestion::count());
    }

    /** القاعدة والعلامة بيتبعتوا للموديل مع كل سؤال */
    public function test_the_marker_rule_is_in_the_prompt(): void
    {
        $fake = Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText('تمام.'),
        ]);

        $this->actingAs($this->admin())->postJson('/ai/chat', ['message' => 'سؤال']);

        $fake->assertRequest(function (array $requests): void {
            $system = collect($requests[1]->systemPrompts())
                ->map(fn ($prompt) => $prompt->content)
                ->implode("\n");

            $this->assertStringContainsString(self::MARKER, $system);
        });
    }

    // ── التسجيل من واتساب ─────────────────────────────────────────

    public function test_a_whatsapp_question_is_logged_with_its_channel(): void
    {
        config()->set('notifications.whatsapp.token', 'test-token');
        config()->set('notifications.whatsapp.phone_number_id', '123456');

        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        Prism::fake([
            $this->routedTo('sales'),
            TextResponseFake::make()->withText(self::MARKER.' مش متاح عندي كده.'),
        ]);

        $user = $this->admin();

        // الاعتماديات من الـ container زي ما الطابور بيعمل
        app()->call([new AnswerWhatsAppMessage($user->id, '201001234567', 'عايز تقرير الأرباح'), 'handle']);

        $logged = UnansweredQuestion::sole();

        $this->assertSame(UnansweredQuestion::CHANNEL_WHATSAPP, $logged->channel);
        $this->assertSame('عايز تقرير الأرباح', $logged->question);

        // والعلامة ماوصلتش للرسالة اللي اتبعتت
        Http::assertSent(fn ($request) => ! str_contains(
            json_encode($request->data(), JSON_UNESCAPED_UNICODE) ?: '',
            'مش_متاح',
        ));
    }

    // ── التجميع بالمتشابه ─────────────────────────────────────────

    /** صيغ مختلفة لنفس السؤال = سطر واحد وعدّاد */
    public function test_similar_questions_land_in_one_group(): void
    {
        $this->log('إيه تقرير الأرباح؟');
        $this->log('هاتلي تقرير الأرباح');
        $this->log('عايز تقرير الارباح');

        $groups = app(UnansweredQuestionService::class)->groups();

        $this->assertCount(1, $groups);
        $this->assertSame(3, $groups[0]['asked']);
        $this->assertCount(3, $groups[0]['variants']);
    }

    public function test_different_questions_stay_apart(): void
    {
        $this->log('إيه تقرير الأرباح؟');
        $this->log('إيه تقرير المصروفات؟');

        $this->assertCount(2, app(UnansweredQuestionService::class)->groups());
    }

    /** الأكتر تكرارًا فوق — ده كل اللي المدير بيبص عليه */
    public function test_the_most_asked_group_comes_first(): void
    {
        $this->log('إيه تقرير المصروفات؟');

        $this->log('إيه تقرير الأرباح؟');
        $this->log('هاتلي تقرير الأرباح');

        $groups = app(UnansweredQuestionService::class)->groups();

        $this->assertSame(2, $groups[0]['asked']);
        $this->assertStringContainsString('الأرباح', $groups[0]['question']);
    }

    public function test_a_group_counts_distinct_askers_not_just_questions(): void
    {
        $first = $this->admin();
        $second = $this->accountant();

        $this->log('إيه تقرير الأرباح؟', $first);
        $this->log('هاتلي تقرير الأرباح', $first);
        $this->log('تقرير الأرباح', $second);

        $groups = app(UnansweredQuestionService::class)->groups();

        $this->assertSame(3, $groups[0]['asked']);
        $this->assertSame(2, $groups[0]['askers']);
        $this->assertCount(2, $groups[0]['users']);
    }

    /**
     * التطبيع: الهمزة والتاء المربوطة و«ال» التعريف.
     *
     * الناس بتكتب الكلمة الواحدة بتلات طرق، ومن غير التطبيع العدّاد
     * اللي المفروض يقول «12 مرة» بيقول 12 مرة واحدة.
     */
    public function test_spelling_differences_do_not_split_a_group(): void
    {
        $service = app(UnansweredQuestionService::class);

        $this->assertSame(
            $service->fingerprint('إيه الأرباح؟'),
            $service->fingerprint('ايه ارباح'),
        );

        $this->assertSame(
            $service->fingerprint('تقرير المصروفات'),
            $service->fingerprint('تقرير مصروفات'),
        );
    }

    public function test_the_fingerprint_ignores_word_order(): void
    {
        $service = app(UnansweredQuestionService::class);

        $this->assertSame(
            $service->fingerprint('تقرير الأرباح الشهري'),
            $service->fingerprint('الشهري تقرير الأرباح'),
        );
    }

    // ── الشاشة ────────────────────────────────────────────────────

    public function test_the_admin_sees_the_page_with_its_groups(): void
    {
        $this->log('إيه تقرير الأرباح؟');
        $this->log('هاتلي تقرير الأرباح');

        $this->actingAs($this->admin())
            ->get('/settings/unanswered')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('settings/Unanswered')
                ->where('totals.questions', 2)
                ->where('totals.groups', 1)
                ->has('groups', 1)
                ->where('groups.0.asked', 2)
            );
    }

    public function test_the_page_can_be_searched(): void
    {
        $this->log('إيه تقرير الأرباح؟');
        $this->log('إيه تقرير المصروفات؟');

        $this->actingAs($this->admin())
            ->get('/settings/unanswered?search=المصروفات')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('groups', 1)
                ->where('groups.0.question', 'إيه تقرير المصروفات؟')
            );
    }

    // ── «تم التعامل معاه» ─────────────────────────────────────────

    /**
     * التعليم بيخبّي المجموعة من قايمة الانتظار.
     *
     * قايمة الانتظار اللي مافيهاش طريقة تشيل اللي خلص منها بتتحوّل
     * لحيطة بتتجاهل: الأداة بتتعمل، والسؤال بيفضل فوق، وبعد شهر محدش
     * بيفتح الصفحة.
     */
    public function test_marking_a_group_handled_hides_it_from_the_queue(): void
    {
        $this->log('إيه تقرير الأرباح؟');
        $this->log('هاتلي تقرير الأرباح');

        $fingerprint = UnansweredQuestion::query()->value('fingerprint');

        $this->actingAs($this->admin())
            ->post('/settings/unanswered/handled', ['fingerprint' => $fingerprint])
            ->assertRedirect();

        $this->actingAs($this->admin())
            ->get('/settings/unanswered')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('groups', 0)
                ->where('totals.groups', 0)
                ->where('totals.handled', 1)
            );
    }

    /** والسطور بتفضل في الجدول — التاريخ بيتقرا من التبويب التاني */
    public function test_a_handled_group_stays_in_the_history(): void
    {
        $this->log('إيه تقرير الأرباح؟');

        $admin = $this->admin();
        $fingerprint = UnansweredQuestion::query()->value('fingerprint');

        $this->actingAs($admin)
            ->post('/settings/unanswered/handled', ['fingerprint' => $fingerprint])
            ->assertRedirect();

        $this->assertSame(1, UnansweredQuestion::query()->count());

        $this->actingAs($admin)
            ->get('/settings/unanswered?handled=1')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('groups', 1)
                ->where('groups.0.handledBy', $admin->name)
                ->where('groups.0.handledAt', fn ($at): bool => $at !== null)
            );
    }

    /**
     * السؤال اللي يتسأل تاني بعد المعالجة بيرجع يبان لوحده.
     *
     * وده المقصود: الأداة اتعملت والناس لسه بتسأل يبقى فيه حاجة ناقصة.
     */
    public function test_asking_again_brings_the_group_back(): void
    {
        $this->log('إيه تقرير الأرباح؟');

        $fingerprint = UnansweredQuestion::query()->value('fingerprint');

        $this->actingAs($this->admin())
            ->post('/settings/unanswered/handled', ['fingerprint' => $fingerprint])
            ->assertRedirect();

        // اتسأل تاني
        $this->log('هاتلي تقرير الأرباح');

        $this->actingAs($this->admin())
            ->get('/settings/unanswered')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('groups', 1)
                // السطر الجديد بس — القديم لسه متعلّم
                ->where('groups.0.asked', 1)
            );
    }

    public function test_a_handled_group_can_be_sent_back_to_the_queue(): void
    {
        $this->log('إيه تقرير الأرباح؟');

        $admin = $this->admin();
        $fingerprint = UnansweredQuestion::query()->value('fingerprint');

        $this->actingAs($admin)
            ->post('/settings/unanswered/handled', ['fingerprint' => $fingerprint]);

        $this->actingAs($admin)
            ->post('/settings/unanswered/handled', [
                'fingerprint' => $fingerprint,
                'undo' => true,
            ])->assertRedirect();

        $this->assertNull(UnansweredQuestion::query()->value('handled_at'));
    }

    public function test_only_the_admin_can_mark_a_group_handled(): void
    {
        $this->log('إيه تقرير الأرباح؟');

        $fingerprint = UnansweredQuestion::query()->value('fingerprint');

        $this->actingAs($this->accountant())
            ->post('/settings/unanswered/handled', ['fingerprint' => $fingerprint])
            ->assertForbidden();

        $this->assertNull(UnansweredQuestion::query()->value('handled_at'));
    }

    // ── التقليم ───────────────────────────────────────────────────

    /**
     * السجل بيكتب سطر مع كل سؤال المساعد وقف قدامه، فهو بيكبر بسرعة
     * على نظام شغّال — والاستضافة المشتركة مساحتها محدودة.
     */
    public function test_the_prune_command_deletes_questions_older_than_a_year(): void
    {
        $this->log('سؤال قديم');
        $this->log('سؤال جديد');

        UnansweredQuestion::query()
            ->where('question', 'سؤال قديم')
            ->update(['created_at' => now()->subMonths(13)]);

        Artisan::call('erp:prune-unanswered');

        $this->assertSame(1, UnansweredQuestion::query()->count());
        $this->assertSame('سؤال جديد', UnansweredQuestion::query()->value('question'));
    }

    /** اللي اتعامل معاه بيتقلّم زي اللي ما اتعاملش — ده مش سجل قرارات */
    public function test_the_prune_takes_handled_questions_too(): void
    {
        $this->log('سؤال قديم');

        // `created_at` مش في `fillable` — الكتابة من البيلدر مباشرة
        UnansweredQuestion::query()->update([
            'created_at' => now()->subMonths(13),
            'handled_at' => now()->subMonths(12),
            'handled_by' => $this->admin()->id,
        ]);

        Artisan::call('erp:prune-unanswered');

        $this->assertSame(0, UnansweredQuestion::query()->count());
    }

    public function test_the_prune_keeps_everything_inside_the_window(): void
    {
        $this->log('سؤال');

        UnansweredQuestion::query()->update(['created_at' => now()->subMonths(11)]);

        Artisan::call('erp:prune-unanswered');

        $this->assertSame(1, UnansweredQuestion::query()->count());
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        $this->log('سؤال قديم');

        UnansweredQuestion::query()->update(['created_at' => now()->subMonths(13)]);

        Artisan::call('erp:prune-unanswered', ['--dry-run' => true]);

        $this->assertSame(1, UnansweredQuestion::query()->count());
    }

    /** الصفحة فيها أسئلة الناس بنصّها — المدير لوحده */
    public function test_an_accountant_cannot_open_the_page(): void
    {
        $this->actingAs($this->accountant())
            ->get('/settings/unanswered')
            ->assertForbidden();
    }

    public function test_a_sales_user_cannot_open_the_page(): void
    {
        $this->actingAs($this->salesUser())
            ->get('/settings/unanswered')
            ->assertForbidden();
    }

    public function test_a_guest_is_sent_to_login(): void
    {
        $this->get('/settings/unanswered')->assertRedirect('/login');
    }

    // ── مساعدات ───────────────────────────────────────────────────

    private function log(string $question, ?User $user = null): void
    {
        app(UnansweredQuestionService::class)->record(
            $user ?? $this->admin(),
            $question,
            'مش متاح عندي.',
            ['sales'],
        );
    }
}
