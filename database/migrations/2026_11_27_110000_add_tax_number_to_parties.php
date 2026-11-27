<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الرقم الضريبي للتاجر والمورد.
 *
 * بيتطبع في صندوق بيانات الطرف على الفاتورة. التاجر المسجّل ضريبيًا
 * بيطلب رقمه على الورقة عشان يقدر يخصمها، والفاتورة اللي من غيره
 * بترجع تتعمل تاني.
 *
 * والمورد ليه عنوان كمان: كان عنده البلد بس، والبلد مش عنوان.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('tax_number', 50)->nullable();
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('tax_number', 50)->nullable();
            $table->string('address')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('tax_number');
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn(['tax_number', 'address']);
        });
    }
};
