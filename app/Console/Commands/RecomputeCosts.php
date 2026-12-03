<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\Product;
use App\Services\CostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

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
 * **بيعيد تشغيل التاريخ بالترتيب** (تاريخ ثم رقم الحركة) وبيمزج كل
 * حركة بنفس معادلة `CostingService`:
 *
 *  - **الوارد** بتكلفته المكتوبة عليه — دي التكلفة الواصلة اللي
 *    فاتورة الشراء حسبتها شاملة الشحن والجمارك.
 *  - **المنصرف** بالمتوسط الجاري وقتها. التكلفة المكتوبة على حركات
 *    البيع القديمة كانت آخر سعر شراء، وهي بالظبط الرقم اللي بنصلّحه —
 *    فمانقراهاش.
 *  - **مرتجع الشراء** استثناء: بيطلّع البضاعة بتكلفة شرائها هي، عشان
 *    اللي فاضل يرجع لتكلفته الحقيقية مش يفضل على متوسط شحنة اترجّعت.
 *
 * `unit_cost` المكتوبة على الحركات القديمة ما بتتغيّرش: دي أرقام على
 * مستندات اتطبعت واتشافت. اللي بيتكتب هو `average_cost_after` —
 * المتوسط بعد كل حركة — و`products.average_cost` في الآخر.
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

        $products = Product::query()
            ->when($productId, fn ($query) => $query->whereKey($productId))
            ->orderBy('id')
            ->get(['id', 'name', 'average_cost']);

        if ($products->isEmpty()) {
            $this->info('مفيش أصناف تتحسب.');

            return self::SUCCESS;
        }

        $returnIds = $this->purchaseReturnIds();
        $fallbacks = Product::query()->pluck('purchase_price', 'id');
        $changed = 0;

        foreach ($products as $product) {
            $movements = DB::table('stock_movements')
                ->where('product_id', $product->id)
                ->orderBy('date')
                ->orderBy('id')
                ->get(['id', 'quantity', 'unit_cost', 'reference_type', 'reference_id'])
                // مصفوفات مش كائنات — الصفوف دي مالهاش شكل معروف للمحلّل
                ->map(fn (object $row): array => (array) $row);

            $balance = 0.0;
            $average = 0.0;
            $fallback = (float) ($fallbacks[$product->id] ?? 0);

            foreach ($movements as $movement) {
                $quantity = (float) $movement['quantity'];
                $cost = $this->costFor($movement, $average, $returnIds, $fallback);

                $average = $costing->blend($balance, $average, $quantity, $cost);
                $balance += $quantity;

                if (! $dry) {
                    DB::table('stock_movements')
                        ->where('id', $movement['id'])
                        ->update(['average_cost_after' => $average]);
                }
            }

            if (abs($average - (float) $product->average_cost) < 1e-9) {
                continue;
            }

            $changed++;

            if ($dry) {
                $this->line(sprintf(
                    '%s: %s ← %s',
                    $product->name,
                    number_format($average, 4),
                    number_format((float) $product->average_cost, 4),
                ));

                continue;
            }

            DB::table('products')
                ->where('id', $product->id)
                ->update(['average_cost' => $average]);
        }

        $this->info($dry
            ? $changed.' صنف متوسطه هيتغيّر (تجربة — مفيش حاجة اتكتبت).'
            : 'اتحسب متوسط التكلفة لـ '.$products->count().' صنف، واتغيّر في '.$changed.' منهم.');

        return self::SUCCESS;
    }

    /**
     * تكلفة الحركة دي وهي بتتعاد.
     *
     * @param  array<string, mixed>  $movement
     * @param  array<int, bool>  $returnIds
     * @param  float  $fallback  تكلفة الشراء المكتوبة على الصنف — آخر ملاذ
     */
    private function costFor(array $movement, float $average, array $returnIds, float $fallback): float
    {
        $quantity = (float) $movement['quantity'];
        $written = $movement['unit_cost'] === null ? null : (float) $movement['unit_cost'];

        /*
         * وارد: تكلفته الواصلة مكتوبة عليه.
         *
         * ولو مش مكتوبة (بيانات اتدخّلت بالإيد أو من استيراد قديم)،
         * بنرجع للمتوسط الجاري، وبعدين لتكلفة الشراء المكتوبة على
         * الصنف. من غير الملجأ الأخير ده، مخزن كامل بحركات من غير
         * تكلفة كان هيطلع تقييمه صفر — وكل بيعة فيه ربح 100%.
         */
        if ($quantity > 0) {
            return $written ?? ($average > 0 ? $average : $fallback);
        }

        // مرتجع شراء: بيطلّع البضاعة بتكلفة شرائها هي
        $isPurchaseReturn = $movement['reference_type'] === Invoice::class
            && isset($returnIds[(int) $movement['reference_id']]);

        return $isPurchaseReturn && $written !== null ? $written : $average;
    }

    /**
     * أرقام فواتير مرتجع الشراء — مفهرسة عشان الفحص يبقى بالمفتاح.
     *
     * @return array<int, bool>
     */
    private function purchaseReturnIds(): array
    {
        return Invoice::query()
            ->where('type', Invoice::TYPE_PURCHASE_RETURN)
            ->pluck('id')
            ->mapWithKeys(fn (int $id): array => [$id => true])
            ->all();
    }
}
