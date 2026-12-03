<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * متوسط التكلفة المرجّح للصنف.
     *
     * قبل كده كان `purchase_price` بيشيل آخر تكلفة شراء، وكل تقرير ربح
     * وتقييم مخزون بيتحسب بيها. يعني شحنة واحدة غالية كانت بتقلب تكلفة
     * كل البضاعة اللي على الرف — تشتري 100 بـ 10 وبعدها 100 بـ 15،
     * والـ 200 كلهم بيتقيّموا بـ 15.
     *
     * دلوقتي فيه عمودين:
     *  - `purchase_price` فضل آخر تكلفة شراء (بيبان في شاشة الصنف).
     *  - `average_cost` هو المتوسط المرجّح، وهو اللي بيتحسب بيه الربح
     *    والتقييم وتحذير البيع تحت التكلفة.
     *
     * و`average_cost_after` على كل حركة مخزون بتخلّي التاريخ قابل
     * للمراجعة: أي سطر في كشف الصنف بيقول المتوسط كان كام بعده.
     *
     * الدقة 4 خانات مش 2 عن قصد: المتوسط بيتحسب على نفسه كل مرة،
     * والتقريب لقرشين في كل عملية بيزحزح الرقم مع الوقت.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('average_cost', 15, 4)->default(0)->after('purchase_price');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('average_cost_after', 15, 4)->nullable()->after('unit_cost');
        });

        /*
         * الأصناف الموجودة ليها تاريخ حركة كامل، فالمتوسط بيتحسب منه
         * مش بيتحط صفر — وإلا كل تقرير ربح هيقول إن كل حاجة اتباعت
         * بتكلفة صفر لحد أول شحنة جديدة.
         */
        Artisan::call('erp:recompute-costs');
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('average_cost');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropColumn('average_cost_after');
        });
    }
};
