<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * سجل عمليات المزامنة (دفع/سحب) بين النسخة المحلية والسحابية.
     */
    public function up(): void
    {
        Schema::create('sync_logs', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 10)->comment('push/pull');
            $table->string('instance', 100)->default('local')->comment('اسم النسخة المصدر للسجل');
            $table->string('peer', 255)->nullable()->comment('الطرف المقابل (رابط الاستضافة مثلاً)');
            $table->string('status', 20)->default('running')->comment('running/completed/failed');
            $table->unsignedBigInteger('file_bytes')->default(0);
            $table->string('checksum', 64)->nullable()->comment('sha256 لملف المزامنة');
            $table->unsignedBigInteger('total_rows')->default(0);
            $table->json('table_counts')->nullable()->comment('عدد صفوف كل جدول');
            $table->json('verified_diff')->nullable()->comment('فروق العدّ بعد التحقق');
            $table->text('message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_logs');
    }
};
