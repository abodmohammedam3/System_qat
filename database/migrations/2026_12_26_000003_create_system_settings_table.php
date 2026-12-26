<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * المرحلة 1 (الحماية المحاسبية): جدول إعدادات النظام العامة.
 * يحتوي على سياسة السماح بالسحب على المكشوف (allow_overdraft = false افتراضياً).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('key', 100)->unique();
                $table->text('value')->nullable();
                $table->string('type', 20)->default('string'); // boolean | integer | float | string | json
                $table->string('description', 255)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (!DB::table('settings')->where('key', 'allow_overdraft')->exists()) {
            DB::table('settings')->insert([
                'key'         => 'allow_overdraft',
                'value'       => '0',
                'type'        => 'boolean',
                'description' => 'السماح بالسحب على المكشوف من الصناديق والبنوك (مُعطّل افتراضياً لحماية الرصيد).',
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};

