<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إعدادات على مستوى النظام كله بيظبّطها المدير من الشاشة.
     *
     * مش `config/` ومش `.env`: دول بيتغيّروا بـ deploy، والمدير محتاج
     * يقفل حاجة وهو قاعد. و`.env` بيفضل هو **الافتراضي** — السطر هنا
     * بيتكتب أول ما حد يلمس المفتاح من الشاشة، وقبل كده النظام بيمشي
     * على اللي في `.env`.
     *
     * قيمة JSON مش نص عشان المفتاح الجاي (رقم، قايمة) ما يحتاجش
     * migration جديدة.
     */
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
    }
};
