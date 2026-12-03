<?php

namespace App\Services;

use App\Models\UnansweredQuestion;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * الأسئلة اللي المساعد ما قدرش يجاوب عليها.
 *
 * المكان الوحيد اللي بيعرف إزاي نعرف إن رد كان «مش متاح»، وإزاي
 * نجمّع سؤالين متشابهين في سطر واحد.
 *
 * **إزاي بنعرف؟** الموديل نفسه بيعلّم ردّه: التعليمات بتقول له لو
 * مفيش أداة تجاوب على السؤال يبدأ الرد بـ `[مش_متاح]`. بنشيل
 * العلامة قبل ما المستخدم يشوف الرد ونسجّل السؤال.
 *
 * ليه كده مش نداء تاني يصنّف الرد؟ لأن الطلب كله تحت ميزانية وقت
 * أقصر من حد تنفيذ PHP على الاستضافة — نداء زيادة على كل سؤال تمنه
 * أغلى من الفايدة. والعلامة مجانية: توكنز معدودة في نفس الرد.
 *
 * ولأن الموديل بينسى، في شبكة أمان: جمل معدودة لو الرد بدأ بيها
 * بنعتبره مش متاح برضه.
 */
class UnansweredQuestionService
{
    /** العلامة اللي الموديل بيبدأ بيها رده لما مايلاقيش أداة */
    public const MARKER = '[مش_متاح]';

    /**
     * شبكة الأمان لما الموديل ينسى العلامة.
     *
     * مقصودة ضيّقة جدًا، والرد لازم **يبتدي** بواحدة منها.
     *
     * «مش متاح عندي» بتتقال كمان على رقم ناقص جوه رد سليم — «مبيعات
     * الشهر 42,000 ج.م، ونسبة الربح مش متاح عندي رقمها». الرد ده
     * جاوب، فلو مسكناه كفجوة كانت القايمة هتمتلي بأسئلة اتجاوبت.
     * اللي بيفرّق هو المكان: الرفض بيبتدي بالجملة، والاستدراك بييجي
     * ورا الإجابة.
     */
    private const FALLBACK_PHRASES = [
        'مش متاح عندي',
        'مفيش أداة',
        'مفيش عندي أداة',
    ];

    /**
     * الرد لما الموديل يبعت العلامة ومايكتبش ورا منها حاجة.
     *
     * بيحصل: الموديل بيلتزم بالتعليمة حرفيًا ويقف. من غير السطر ده
     * المستخدم كان هياخد رسالة فاضية.
     */
    private const EMPTY_ANSWER = 'مش متاح عندي الحاجة دي.';

    /**
     * كلمات مابتفرّقش بين سؤال وسؤال.
     *
     * أدوات الاستفهام والحروف — «إيه» و«كام» و«في» موجودين في نص
     * أسئلة النظام، فوجودهم في البصمة بيخلّي كل حاجة تشبه كل حاجة.
     *
     * @var array<int, string>
     */
    private const STOPWORDS = [
        'ايه', 'انهي', 'انهو', 'مين', 'فين', 'امتي', 'ازاي', 'ليه', 'كام', 'كم',
        'هات', 'هاتلي', 'وريني', 'قولي', 'اعرف', 'عايز', 'عاوز', 'محتاج', 'ممكن',
        'لو', 'سمحت', 'من', 'في', 'علي', 'عن', 'مع', 'الي', 'دي', 'ده', 'دا',
        'اللي', 'يا', 'هو', 'هي', 'انا', 'احنا', 'انت', 'كده', 'بقي', 'بس',
        'هل', 'عندنا', 'عندي', 'عندك', 'النظام', 'السيستم', 'ال', 'و', 'ب', 'ل',
        'ولا', 'او', 'يعني', 'طب',
    ];

    /**
     * بيشيل العلامة من الرد ويقول كانت موجودة ولا لأ.
     *
     * الرد بيرجع نضيف في كل الحالات — المستخدم عمره ما يشوف العلامة.
     *
     * @return array{0: string, 1: bool}
     */
    public function strip(string $answer): array
    {
        $marked = str_contains($answer, self::MARKER);
        $clean = trim(str_replace(self::MARKER, '', $answer));

        if ($clean === '') {
            $clean = self::EMPTY_ANSWER;
        }

        return [$clean, $marked || $this->soundsUnanswered($clean)];
    }

    /**
     * بيسجّل سؤال ما اتجاوبش.
     *
     * التسجيل عمره ما يوقّع رد المستخدم: هو خد إجابته خلاص، وفشل
     * الكتابة هنا مايستاهلش يحوّل الرد لصفحة عطل.
     *
     * @param  array<int, string>  $domains
     */
    public function record(
        ?User $user,
        string $question,
        string $answer,
        array $domains,
        string $channel = UnansweredQuestion::CHANNEL_CHAT,
    ): ?UnansweredQuestion {
        $question = trim($question);

        if ($question === '') {
            return null;
        }

        try {
            return UnansweredQuestion::create([
                'user_id' => $user?->id,
                'channel' => $channel,
                'question' => $question,
                'fingerprint' => $this->fingerprint($question),
                'domains' => $domains === [] ? null : implode(',', $domains),
                'reply' => $answer,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * الأسئلة متجمّعة بالمتشابه، الأكتر تكرارًا الأول.
     *
     * نداءين بس مهما كان عدد المجموعات: واحد بيعدّ ويرتّب، وواحد
     * بيجيب سطور المجموعات اللي طلعت. التفاصيل (الصيغ المختلفة،
     * المجالات، القنوات) بتتجمّع في PHP — أرخص من نداء لكل مجموعة.
     *
     * `$handled` بيقلب القايمة على «اللي اتعامل معاه» — تاريخ مش
     * قايمة انتظار. الافتراضي اللي لسه مستني، لأن ده اللي الصفحة
     * موجودة عشانه.
     *
     * @return array<int, array<string, mixed>>
     */
    public function groups(?string $search = null, int $limit = 50, bool $handled = false): array
    {
        $totals = UnansweredQuestion::query()
            ->when($handled, fn ($query) => $query->handled(), fn ($query) => $query->pending())
            ->when(filled($search), fn ($query) => $query->where(
                'question', 'like', '%'.trim((string) $search).'%'
            ))
            ->select('fingerprint')
            ->selectRaw('count(*) as asked')
            ->selectRaw('count(distinct user_id) as askers')
            ->selectRaw('max(created_at) as last_at')
            ->groupBy('fingerprint')
            ->orderByDesc('asked')
            ->orderByDesc(DB::raw('max(created_at)'))
            ->limit($limit)
            // صفوف عدّ مش موديلات — مفيش `asked` ولا `askers` على الموديل
            ->toBase()
            ->get();

        if ($totals->isEmpty()) {
            return [];
        }

        $rows = UnansweredQuestion::query()
            ->with(['user:id,name', 'handler:id,name'])
            ->when($handled, fn ($query) => $query->handled(), fn ($query) => $query->pending())
            ->whereIn('fingerprint', $totals->pluck('fingerprint'))
            ->latest('created_at')
            ->latest('id')
            ->get()
            ->groupBy('fingerprint');

        return $totals->map(function (object $total) use ($rows): ?array {
            /** @var EloquentCollection<int, UnansweredQuestion>|null $group */
            $group = $rows->get($total->fingerprint);

            $latest = $group?->first();
            $oldest = $group?->last();

            // المجموعة اتمسحت بين النداءين — نادر، بس مش مستحيل
            if ($group === null || $latest === null || $oldest === null) {
                return null;
            }

            return [
                'fingerprint' => $total->fingerprint,
                // أحدث صيغة اتسألت — أقرب حاجة للطريقة اللي بيسألوا بيها دلوقتي
                'question' => $latest->question,
                'asked' => (int) $total->asked,
                'askers' => (int) $total->askers,
                'lastAt' => $latest->created_at?->toDateTimeString(),
                'firstAt' => $oldest->created_at?->toDateTimeString(),
                'domains' => $this->domainsOf($group),
                'channels' => $group->pluck('channel')
                    ->unique()
                    ->map(fn (string $channel): string => UnansweredQuestion::CHANNEL_LABELS[$channel] ?? $channel)
                    ->values()
                    ->all(),
                'users' => $group->pluck('user.name')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all(),
                // الصيغ المختلفة — بتوري المدير الناس بتسأل إزاي
                'variants' => $group->pluck('question')
                    ->unique()
                    ->take(5)
                    ->values()
                    ->all(),
                'lastReply' => $latest->reply,
                // اتعامل معاه إمتى ومين — بيبان في تبويب «اتعامل معاها»
                'handledAt' => $latest->handled_at?->toDateTimeString(),
                'handledBy' => $latest->handler?->name,
            ];
        })->filter()->values()->all();
    }

    /**
     * بيعلّم مجموعة «تم التعامل معاه».
     *
     * بالبصمة مش بالسطر: السؤال اللي اتسأل 14 مرة بيتشال مرة واحدة.
     * والسطور بتفضل في الجدول — بتتخبّى من القايمة بس، فـ«ده اتعمل
     * إمتى ومين عمله» سؤال ليه إجابة.
     *
     * والسؤال اللي يتسأل **تاني** بعد كده بيرجع يبان لوحده: السطر
     * الجديد `handled_at` بتاعته فاضية. وده المقصود — الأداة اتعملت
     * والناس لسه بتسأل يبقى فيه حاجة ناقصة.
     *
     * بيرجع عدد السطور اللي اتعلّمت.
     */
    public function markHandled(string $fingerprint, User $user): int
    {
        return UnansweredQuestion::query()
            ->where('fingerprint', $fingerprint)
            ->pending()
            ->update([
                'handled_at' => now(),
                'handled_by' => $user->id,
            ]);
    }

    /** بيرجّع المجموعة لقايمة الانتظار */
    public function markPending(string $fingerprint): int
    {
        return UnansweredQuestion::query()
            ->where('fingerprint', $fingerprint)
            ->handled()
            ->update([
                'handled_at' => null,
                'handled_by' => null,
            ]);
    }

    /**
     * إجمالي الأسئلة والمجموعات — السطر اللي فوق الجدول.
     *
     * `handled` منفصل عشان التبويب يعرض عدّاده من غير ما يتحمّل.
     *
     * @return array{questions: int, groups: int, handled: int}
     */
    public function totals(): array
    {
        return [
            'questions' => UnansweredQuestion::query()->pending()->count(),
            'groups' => UnansweredQuestion::query()->pending()->distinct()->count('fingerprint'),
            'handled' => UnansweredQuestion::query()->handled()->distinct()->count('fingerprint'),
        ];
    }

    /**
     * بصمة السؤال — الصيغة اللي سؤالين متشابهين بيتقابلوا عندها.
     *
     * الكلمات الدالة بس، متطبّعة ومترتّبة أبجديًا: «آخر فاتورة بيع»
     * و«هاتلي أحدث فاتورة بيع» بيطلعوا نفس البصمة، و«مبيعات امبارح»
     * لأ.
     *
     * المقارنة بالبصمة مش بالتشابه النصي عشان التجميع يفضل استعلام
     * `group by` على عمود مفهرس — مقارنة كل سؤال بكل سؤال بتبقى
     * بطيئة أول ما السجل يكبر.
     */
    public function fingerprint(string $question): string
    {
        $normalized = $this->normalize($question);

        $words = array_values(array_unique(array_filter(
            explode(' ', $normalized),
            fn (string $word): bool => $word !== ''
                && mb_strlen($word) > 1
                && ! in_array($word, self::STOPWORDS, true),
        )));

        // سؤال كله كلمات شائعة — نرجع على النص المتطبّع نفسه
        if ($words === []) {
            return mb_substr($normalized, 0, 255);
        }

        sort($words);

        return mb_substr(implode(' ', $words), 0, 255);
    }

    /**
     * تطبيع النص العربي.
     *
     * الناس بتكتب «إيه» و«ايه»، و«المرتجعات» و«مرتجعات». من غير
     * التطبيع ده كل صيغة بتبقى مجموعة لوحدها، والعدّاد اللي المفروض
     * يقول «السؤال ده اتسأل 12 مرة» بيقول 12 مرة واحدة.
     */
    private function normalize(string $text): string
    {
        // التشكيل والتطويل
        $text = (string) preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);

        // الحروف اللي بتتكتب بأكتر من شكل
        $text = strtr($text, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
            'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه',
        ]);

        // الترقيم والرموز
        $text = (string) preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));

        // «ال» التعريف — «الفواتير» و«فواتير» نفس الكلمة
        return implode(' ', array_map(
            fn (string $word): string => mb_strlen($word) > 3 && str_starts_with($word, 'ال')
                ? mb_substr($word, 2)
                : $word,
            explode(' ', $text),
        ));
    }

    /** الموديل نسي العلامة؟ الجمل دي في أول الرد بتمسك الرفض برضه */
    private function soundsUnanswered(string $answer): bool
    {
        $opening = $this->normalize($answer);

        foreach (self::FALLBACK_PHRASES as $phrase) {
            if (str_starts_with($opening, $this->normalize($phrase))) {
                return true;
            }
        }

        return false;
    }

    /**
     * المجالات اللي أسئلة المجموعة اتوجّهت عليها، من غير تكرار.
     *
     * @param  EloquentCollection<int, UnansweredQuestion>  $group
     * @return array<int, string>
     */
    private function domainsOf(EloquentCollection $group): array
    {
        return $group->pluck('domains')
            ->filter()
            ->flatMap(fn (string $domains): array => explode(',', $domains))
            ->map(fn (string $domain): string => trim($domain))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
