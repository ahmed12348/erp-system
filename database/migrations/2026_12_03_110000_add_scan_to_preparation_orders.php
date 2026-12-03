<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * طلب التحضير الممسوح من صورة.
     *
     * العميل بياخد الطلب على ورقة بخط اليد أو على الواتساب، وبيقعد
     * يكتبه في النظام سطر سطر. المسح بيقرا الصورة ويعمل **مسودة**:
     * الأصناف متطابقة، والمشكوك فيه معلّم، والصورة جنب الفورم.
     *
     * **المسودة مابتحجزش.** `PreparationOrder::RESERVING` فيها
     * `open` و`prepared` بس، فالمسودة بره حساب المتاح تمامًا — زي
     * الفاتورة المسودة اللي بره كل رصيد. الحجز بيحصل عند «تأكيد
     * الطلب»، وساعتها بس بيتفحص المتاح.
     *
     * `scan_payload` بيشيل القراءة الخام ونتيجة المطابقة عشان
     * الواجهة تلوّن المشكوك فيه أصفر — نفس العمود اللي على الفواتير
     * بالظبط.
     */
    public function up(): void
    {
        Schema::table('preparation_orders', function (Blueprint $table) {
            $table->json('scan_payload')->nullable()->after('notes');
            $table->timestamp('scanned_at')->nullable()->after('scan_payload');
        });
    }

    public function down(): void
    {
        Schema::table('preparation_orders', function (Blueprint $table) {
            $table->dropColumn(['scan_payload', 'scanned_at']);
        });
    }
};
