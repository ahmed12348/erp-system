<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * الأسئلة اللي المساعد ما قدرش يجاوب عليها.
     *
     * المساعد بيقول «مش متاح عندي» ويعدّي، والسؤال بيضيع. الجدول ده
     * بيمسكه: مين سأل، وإمتى، وعلى أنهي مجال اتوجّه — عشان قرار «نعمل
     * أنهي أداة بعد كده» يتبني على اللي الناس بتسأله فعلاً مش على
     * التخمين.
     *
     * `fingerprint` هي صيغة السؤال بعد التطبيع — بتتحسب وقت الحفظ
     * عشان التجميع يبقى فهرس مش مقارنة كل سطر بكل سطر.
     */
    public function up(): void
    {
        Schema::create('unanswered_questions', function (Blueprint $table) {
            $table->id();

            /*
             * المستخدم ممكن يتمسح والسؤال يفضل — اللي يهم هنا الفجوة
             * مش مين وقع فيها.
             */
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('channel')->default('chat');
            $table->text('question');
            $table->string('fingerprint')->index();

            /** المجالات اللي السؤال اتوجّه عليها، مفصولة بفاصلة */
            $table->string('domains')->nullable();

            /** رد المساعد — بيقول ليه ما جاوبش */
            $table->text('reply')->nullable();

            $table->timestamps();

            // أكتر سؤال اتكرر الأول، والأحدث قبل الأقدم
            $table->index(['fingerprint', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unanswered_questions');
    }
};
