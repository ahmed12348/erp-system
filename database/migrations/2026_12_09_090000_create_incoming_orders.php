<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incoming_orders', function (Blueprint $table) {
            $table->id();
            /*
             * التاجر **اختياري**. الورقة بتوصل على واتساب من رقم محدش
             * سجّله، والمندوب اللي بيرفعها ساعات مايعرفش هي من مين —
             * وإجباره يختار تاجر غلط أوحش من إنه يسيبها فاضية.
             */
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            // اللي رفع الورقة
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->text('note')->nullable();
            // عادي / مستعجل
            $table->string('priority')->default('normal');
            // جديد / قيد التنفيذ / تم / ملغي
            $table->string('status')->default('new');
            /*
             * مين ماسك الورقة دلوقتي وامتى مسكها.
             *
             * ده كل الهدف من حالة «قيد التنفيذ»: اتنين بيفتحوا نفس
             * القايمة الصبح، ومن غير اسم ظاهر على الورقة الاتنين
             * بيكتبوا نفس الطلب.
             */
            $table->foreignId('claimed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            /*
             * طلب التحضير اللي اتعمل منها. `nullOnDelete` عشان حذف
             * الطلب مايحذفش الورقة — الورقة مستند وصل من التاجر.
             */
            $table->foreignId('preparation_order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('done_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            /*
             * عدّاد «الجديد» في القائمة الجانبية بيتحسب مع كل صفحة
             * بتتفتح في النظام كله، والقايمة نفسها بتترتب بالأحدث —
             * فالفهرس ده بيخدم الاتنين.
             */
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incoming_orders');
    }
};
