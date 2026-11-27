<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «إظهار رصيد التاجر في الفاتورة» — مفتوح افتراضيًا.
 *
 * الرصيد على الفاتورة هو اللي التاجر بيسأل عنه وهو ماسك الورقة، فهو
 * الافتراضي. بس فيه شركات بتبعت الفاتورة لجهات تانية (شحن، جمارك)
 * ومش عايزة مديونية التاجر تبان عليها، فالقفل لازم يكون متاح.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_profiles', function (Blueprint $table) {
            $table->boolean('show_balance_on_invoice')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('company_profiles', function (Blueprint $table) {
            $table->dropColumn('show_balance_on_invoice');
        });
    }
};
