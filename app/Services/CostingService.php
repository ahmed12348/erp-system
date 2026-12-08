<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * متوسط التكلفة المرجّح — المكان الوحيد اللي بيحسبه.
 *
 * قبل كده كل حركة مخزون كانت بتتكتب بإيد الخدمة اللي عاملاها، والتكلفة
 * كانت `products.purchase_price` يعني **آخر** تكلفة شراء. شحنة واحدة
 * غالية كانت بتقلب تقييم كل البضاعة اللي على الرف: تشتري 100 بـ 10
 * وبعدها 100 بـ 15، والـ 200 كلهم بيتقيّموا بـ 15 — وتقرير الربح
 * بيقول إنك بعت بالخسارة بضاعة كسبت فيها.
 *
 * دلوقتي كل حركة بتعدّي من هنا، والمعادلة واحدة لكل الاتجاهات:
 *
 *     المتوسط الجديد = (الرصيد × المتوسط) + (كمية الحركة × تكلفتها)
 *                      ─────────────────────────────────────────────
 *                                الرصيد + كمية الحركة
 *
 * المعادلة دي بتمشي صح في الاتجاهين من غير أي حالة خاصة:
 *
 *  - **وارد بتكلفة** (شراء، إذن إضافة): بيتمزج ويحرّك المتوسط.
 *    100 بـ 10 بعدين 100 بـ 15 → 12.5.
 *  - **منصرف بالمتوسط** (بيع، إذن خصم، فرق جرد): البسط بينقص
 *    (كمية × المتوسط) والمقام بينقص نفس الكمية، فالمتوسط **مابيتغيّرش**
 *    — وده المطلوب بالظبط.
 *  - **مرتجع شراء بتكلفة شرائه**: بيشيل قيمته الحقيقية من البسط.
 *    اشتريت 100 بـ 10 و100 بـ 15 (المتوسط 12.5) ورجّعت الـ 100 بتوع
 *    الـ 15 → الباقي بيرجع 10، مش بيفضل 12.5.
 *  - **مرتجع بيع بالتكلفة اللي خرج بيها**: بيرجّع نفس القيمة اللي
 *    اتشالت وقت البيع، فالمتوسط بيرجع زي ما كان.
 *
 * عشان كده اللي بينادي مش بيحسب حاجة — بيقول التكلفة اللي الحركة دي
 * بتتحرّك بيها، والمعادلة بتتصرّف.
 *
 * **الدقة**: المتوسط بيتخزّن بأربع خانات عشرية لأنه بيتحسب على نفسه
 * كل مرة، والتقريب لقرشين في كل عملية بيزحزح الرقم مع الوقت.
 * `unit_cost` على الحركة فضل قرشين — ده رقم فلوس على مستند.
 */
class CostingService
{
    /**
     * بيسجّل حركة مخزون وبيحدّث متوسط تكلفة الصنف.
     *
     * `unit_cost` الفاضية معناها «بالمتوسط الحالي» — وده حال كل
     * المنصرف: البضاعة بتخرج بتكلفتها المحسوبة مش بسعر آخر شحنة.
     *
     * الحركة بتتكتب ومعاها `average_cost_after`، فأي سطر في كشف الصنف
     * بيقول المتوسط كان كام بعده — من غير كده التاريخ مش قابل للمراجعة.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function record(array $attributes): StockMovement
    {
        $productId = (int) $attributes['product_id'];
        $quantity = round((float) $attributes['quantity'], 3);

        /*
         * قفل الصنف: فاتورتين على نفس الصنف في نفس اللحظة كانوا
         * هيقروا نفس المتوسط ويكتبوا فوق بعض، والمزج الأول بيضيع.
         */
        $product = Product::query()->lockForUpdate()->findOrFail($productId);

        // الرصيد **قبل** الحركة دي، في كل المخازن
        $balance = $this->balanceOf($productId);
        $average = (float) $product->average_cost;

        $unitCost = $attributes['unit_cost'] ?? null;
        $unitCost = $unitCost === null ? $average : round((float) $unitCost, 4);

        $after = $this->blend($balance, $average, $quantity, $unitCost);

        $movement = StockMovement::create([
            ...$attributes,
            'quantity' => $quantity,
            'unit_cost' => round($unitCost, 2),
            'average_cost_after' => $after,
        ]);

        if (abs($after - $average) > 1e-9) {
            $product->forceFill(['average_cost' => $after])->save();
        }

        return $movement;
    }

    /**
     * المعادلة نفسها — من غير أي قراءة ولا كتابة.
     *
     * منفصلة عشان أمر إعادة الحساب يعيد تشغيل التاريخ كله بيها من غير
     * ما يكرّر المنطق، وعشان الاختبار يقفل على الرقم مباشرة.
     */
    public function blend(float $balance, float $average, float $quantity, float $unitCost): float
    {
        $after = $balance + $quantity;

        /*
         * الرصيد خلص (أو طلع بالسالب لو حد عدّل الحركات من برّه
         * النظام): مفيش بضاعة نقسّم قيمتها عليها، فالمتوسط بيفضل على
         * آخر قيمة معروفة. تصفيره هنا كان هيخلّي أول بيعة بعد ما
         * المخزن يخلص ويتعبّى تطلع «ربح 100%».
         */
        if ($after <= 1e-9) {
            return round($average > 0 ? $average : max($unitCost, 0), 4);
        }

        $value = ($balance * $average) + ($quantity * $unitCost);

        // قيمة سالبة معناها تاريخ حركات مش متسق — التكلفة ماتنفعش بالسالب
        if ($value <= 0) {
            return round(max($unitCost, 0), 4);
        }

        return round($value / $after, 4);
    }

    /** رصيد الصنف في كل المخازن — المتوسط واحد للصنف مش لكل مخزن */
    public function balanceOf(int $productId): float
    {
        return (float) DB::table('stock_movements')
            ->where('product_id', $productId)
            ->sum('quantity');
    }

    /**
     * بيعيد تشغيل تاريخ حركات الأصناف ويحسب المتوسط من الأول.
     *
     * **ليه ده موجود**: المعادلة تراكمية — كل متوسط مبني على اللي
     * قبله. فأي حركة بتتشال أو بتتغيّر من نص التاريخ بتخلّي كل
     * المتوسطات اللي بعدها غلط، والمزج للأمام مابيصلّحش ده: الرقم
     * الغلط بيفضل متحوّش في البسط.
     *
     * بيتنادى من مكانين:
     *
     *  - `erp:recompute-costs` — لإصلاح بيانات قديمة أو حركات اتعدّلت
     *    من برّه النظام.
     *  - **تعديل أو إلغاء فاتورة مؤكّدة** — جوه نفس المعاملة، على
     *    الأصناف اللي اتمسّت بس. من غيره فاتورة اتعدّلت بعد شحنة
     *    جديدة بتسيب متوسط غلط للأبد.
     *
     * `unit_cost` المكتوبة على الحركات ما بتتغيّرش: دي أرقام على
     * مستندات اتطبعت واتشافت. اللي بيتكتب هو `average_cost_after`
     * و`products.average_cost`.
     *
     * @param  array<int, int>|null  $productIds  null = كل الأصناف
     * @return array<int, array{name: string, from: float, to: float}> اللي متوسطه اتغيّر
     */
    public function replay(?array $productIds = null, bool $dry = false): array
    {
        $products = Product::query()
            ->when($productIds !== null, fn ($query) => $query->whereIn('id', $productIds ?? []))
            ->orderBy('id')
            ->get(['id', 'name', 'average_cost', 'purchase_price']);

        if ($products->isEmpty()) {
            return [];
        }

        $returnIds = $this->purchaseReturnIds();
        $changed = [];

        foreach ($products as $product) {
            $average = $this->replayProduct($product, $returnIds, $dry);
            $before = (float) $product->average_cost;

            if (abs($average - $before) < 1e-9) {
                continue;
            }

            $changed[$product->id] = [
                'name' => $product->name,
                'from' => $before,
                'to' => $average,
            ];

            if (! $dry) {
                DB::table('products')
                    ->where('id', $product->id)
                    ->update(['average_cost' => $average]);
            }
        }

        return $changed;
    }

    /**
     * تاريخ صنف واحد — بالترتيب (تاريخ ثم رقم الحركة).
     *
     * @param  array<int, bool>  $returnIds
     */
    private function replayProduct(Product $product, array $returnIds, bool $dry): float
    {
        $movements = DB::table('stock_movements')
            ->where('product_id', $product->id)
            ->orderBy('date')
            ->orderBy('id')
            ->get(['id', 'quantity', 'unit_cost', 'reference_type', 'reference_id'])
            // مصفوفات مش كائنات — الصفوف دي مالهاش شكل معروف للمحلّل
            ->map(fn (object $row): array => (array) $row);

        $balance = 0.0;
        $average = 0.0;
        $fallback = (float) $product->purchase_price;

        foreach ($movements as $movement) {
            $quantity = (float) $movement['quantity'];
            $average = $this->blend(
                $balance,
                $average,
                $quantity,
                $this->replayCost($movement, $average, $returnIds, $fallback),
            );
            $balance += $quantity;

            if (! $dry) {
                DB::table('stock_movements')
                    ->where('id', $movement['id'])
                    ->update(['average_cost_after' => $average]);
            }
        }

        return $average;
    }

    /**
     * تكلفة الحركة دي وهي بتتعاد.
     *
     * @param  array<string, mixed>  $movement
     * @param  array<int, bool>  $returnIds
     * @param  float  $fallback  تكلفة الشراء المكتوبة على الصنف — آخر ملاذ
     */
    private function replayCost(array $movement, float $average, array $returnIds, float $fallback): float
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

        /*
         * المنصرف بالمتوسط الجاري وقتها. التكلفة المكتوبة على حركات
         * البيع القديمة كانت آخر سعر شراء، وهي بالظبط الرقم اللي
         * بنصلّحه — فمانقراهاش.
         *
         * ومرتجع الشراء استثناء: بيطلّع البضاعة بتكلفة شرائها هي،
         * عشان اللي فاضل يرجع لتكلفته الحقيقية مش يفضل على متوسط
         * شحنة اترجّعت.
         */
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
            ->mapWithKeys(fn ($id): array => [(int) $id => true])
            ->all();
    }
}
