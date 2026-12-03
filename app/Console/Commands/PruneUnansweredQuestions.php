<?php

namespace App\Console\Commands;

use App\Models\UnansweredQuestion;
use Illuminate\Console\Command;

/**
 * بيقلّم سجل الأسئلة اللي ما اتجاوبتش.
 *
 * السجل ده بيكتب سطر مع كل سؤال المساعد وقف قدامه، فهو بيكبر بسرعة
 * على نظام شغّال — والاستضافة المشتركة مساحتها محدودة. بنحتفظ بسنة
 * زي سجل النشاط بالظبط: سؤال اتسأل من سنة ومحدش عمل له حاجة مش
 * هيتعمل له حاجة دلوقتي.
 *
 * **اللي اتعامل معاه بيتقلّم زي اللي ما اتعاملش.** ده مش سجل قرارات —
 * قرار «نعمل الأداة دي» بيتحوّل لكود، والكود هو السجل. السطور هنا
 * مجرد عدّاد طلب.
 *
 * بيمسح على دفعات عشان ما يقفلش الجدول على استضافة ضعيفة.
 */
class PruneUnansweredQuestions extends Command
{
    protected $signature = 'erp:prune-unanswered
        {--months= : عدد الشهور اللي بتتحفظ (الافتراضي 12)}
        {--dry-run : بيعدّ بس من غير ما يمسح}';

    protected $description = 'بيمسح أسئلة المساعد الأقدم من المدة المحددة';

    public function handle(): int
    {
        $months = (int) ($this->option('months') ?: UnansweredQuestion::RETENTION_MONTHS);

        if ($months < 1) {
            $this->error('عدد الشهور لازم يكون 1 على الأقل.');

            return self::FAILURE;
        }

        $cutoff = now()->subMonths($months);
        $count = UnansweredQuestion::query()->where('created_at', '<', $cutoff)->count();

        if ($count === 0) {
            $this->info('مفيش حاجة تتمسح — السجل كله أحدث من '.$months.' شهر.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info($count.' سؤال أقدم من '.$cutoff->toDateString().' (تجربة — مفيش حاجة اتمسحت).');

            return self::SUCCESS;
        }

        // على دفعات عشان ما نقفلش الجدول
        $deleted = 0;

        do {
            $chunk = UnansweredQuestion::query()
                ->where('created_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            $deleted += $chunk;
        } while ($chunk > 0);

        $this->info('اتمسح '.$deleted.' سؤال أقدم من '.$cutoff->toDateString().'.');

        return self::SUCCESS;
    }
}
