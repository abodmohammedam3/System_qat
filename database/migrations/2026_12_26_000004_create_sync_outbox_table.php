<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * المرحلة 6 (جسر البيانات): جدول sync_outbox لتتبع السجلات المحذوفة
 * للمزامنة التفاضلية بين النسخة المحلية والسحابية.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sync_outbox')) {
            Schema::create('sync_outbox', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('table_name', 100);
                $table->string('record_pk', 100);
                $table->string('operation', 20)->default('delete'); // delete | upsert
                $table->json('payload')->nullable();
                $table->string('instance_label', 50)->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['table_name', 'synced_at'], 'idx_so_table_synced');
                $table->index(['synced_at', 'id'], 'idx_so_pending');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_outbox');
    }
};

