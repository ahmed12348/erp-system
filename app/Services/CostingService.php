<?php

namespace App\Services;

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
}
