<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * روابط قصيرة للمستندات — `/i/{token}`.
 *
 * الرابط الموقّع بتاع لارافيل طوله ٢٠٠ حرف تقريبًا، وده بياخد نص
 * رسالة الواتساب وبيتقطّع في بعض العملاء. الرابط ده عشر حروف.
 *
 * التوكن عشوائي مش تسلسلي عن قصد: رقم تسلسلي معناه إن أي حد معاه
 * رابط يقدر يزوّد واحد ويشوف فاتورة تاجر تاني.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_links', function (Blueprint $table) {
            $table->id();
            $table->string('token', 32)->unique();
            $table->morphs('document');
            $table->timestamp('expires_at');
            // بيتعدّ عشان نعرف الرابط اتفتح ولا لأ — «بعتهالك» بتبقى إجابة أوضح
            $table->unsignedInteger('hits')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_links');
    }
};
