<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\CostingService;
use Illuminate\Console\Command;

/**
 * بيعيد حساب متوسط تكلفة كل صنف من تاريخ حركاته.
 *
 * الأصناف الموجودة قبل عمود `average_cost` ليها تاريخ حركة كامل،
 * فالمتوسط بيتحسب منه مش بيتحط صفر — وإلا كل تقرير ربح هيقول إن كل
 * حاجة اتباعت بتكلفة صفر لحد أول شحنة جديدة.
 *
 * الأمر بيتنادى مرة من الـ migration، وبيفضل موجود عشان ينفع يتعاد لو
 * حد عدّل حركة من قاعدة البيانات مباشرة.
 *
 * **الحساب نفسه في `CostingService::replay()`** — مش هنا. تعديل
 * فاتورة مؤكّدة بينادي نفس الدالة على الأصناف اللي اتمسّت، فلو
 * المنطق اتكتب في الأمر كان هيتكرّر في الخدمة ويفرقوا مع أول تعديل.
 */
class RecomputeCosts extends Command
{
    protected $signature = 'erp:recompute-costs
        {--product= : رقم صنف واحد بدل كل الأصناف}
        {--dry-run : بيحسب ويعرض من غير ما يكتب}';

    protected $description = 'بيعيد حساب متوسط التكلفة المرجّح لكل صنف من حركات المخزون';

    public function handle(CostingService $costing): int
    {
        $productId = $this->option('product');
        $dry = (bool) $this->option('dry-run');

        $ids = $productId === null ? null : [(int) $productId];
        $total = Product::query()
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids ?? []))
            ->count();

        if ($total === 0) {
            $this->info('مفيش أصناف تتحسب.');

            return self::SUCCESS;
        }

        $changed = $costing->replay($ids, $dry);

        if ($dry) {
            foreach ($changed as $row) {
                $this->line(sprintf(
                    '%s: %s ← %s',
                    $row['name'],
                    number_format($row['to'], 4),
                    number_format($row['from'], 4),
                ));
            }
        }

        $this->info($dry
            ? count($changed).' صنف متوسطه هيتغيّر (تجربة — مفيش حاجة اتكتبت).'
            : 'اتحسب متوسط التكلفة لـ '.$total.' صنف، واتغيّر في '.count($changed).' منهم.');

        return self::SUCCESS;
    }
}
