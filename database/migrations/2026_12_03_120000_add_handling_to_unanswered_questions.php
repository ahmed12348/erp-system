<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «تم التعامل معاه» على مجموعة أسئلة.
     *
     * الصفحة دي قايمة انتظار شغل: السطر اللي اتكرر 14 مرة هو الأداة
     * اللي المفروض تتعمل بعد كده. وقايمة الانتظار اللي مافيهاش طريقة
     * تشيل اللي خلص منها بتتحوّل لحيطة بتتجاهل: الأداة بتتعمل، والسؤال
     * بيفضل فوق في القايمة، وبعد شهر محدش بيفتح الصفحة.
     *
     * المجموعة بتتعلّم بالبصمة مش بالسطر: السؤال اللي اتسأل 14 مرة
     * بيتشال مرة واحدة. والسطور بتفضل في الجدول — الصفحة بتخبّيها
     * والفلتر بيرجّعها، فـ«ده اتعمل إمتى ومين عمله» سؤال ليه إجابة.
     *
     * والسؤال اللي يتسأل **تاني** بعد المعالجة بيرجع يبان لوحده: السطر
     * الجديد `handled_at` بتاعته فاضية، والصفحة بتفلتر على السطور
     * اللي لسه ما اتعاملش معاها. وده المقصود — الأداة اتعملت والناس
     * لسه بتسأل يبقى فيه حاجة ناقصة.
     */
    public function up(): void
    {
        Schema::table('unanswered_questions', function (Blueprint $table) {
            $table->timestamp('handled_at')->nullable()->after('reply');
            $table->foreignId('handled_by')->nullable()->after('handled_at')
                ->constrained('users')->nullOnDelete();

            // الصفحة بتفلتر على ده في كل فتحة
            $table->index('handled_at');
        });
    }

    public function down(): void
    {
        Schema::table('unanswered_questions', function (Blueprint $table) {
            $table->dropForeign(['handled_by']);
            $table->dropIndex(['handled_at']);
            $table->dropColumn(['handled_at', 'handled_by']);
        });
    }
};
