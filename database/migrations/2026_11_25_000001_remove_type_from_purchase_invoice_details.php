<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * حذف عمود النوع (type_id) من تفاصيل فاتورة الشراء فقط
     * -----------------------------------------------------
     * - النوع لم يعد يُدخل في فاتورة الشراء، بل يُختار لاحقاً
     *   في شاشة التوزيع (distribution_details.type_id).
     * - عمود type_id في inventory_movement_details يبقى موجوداً
     *   لأن التوزيع سيملؤه عند إصدار حركة "توزيع".
     */
    public function up(): void
    {
        if (!Schema::hasTable('purchase_invoice_details')) {
            return;
        }

        // حذف كل الفهارس المبنية على عمود type_id قبل حذف العمود نفسه:
        // MySQL يسقط الفهارس تلقائياً مع العمود، لكن SQLite يرفض حذف عمود
        // ما زالت تفهرسه (مثل idx_pid_type_id من تهجير 2026_10_12_165636)
        $typeIdIndexes = collect(Schema::getIndexes('purchase_invoice_details'))
            ->filter(fn ($idx) => in_array('type_id', (array) ($idx['columns'] ?? []), true))
            ->pluck('name')
            ->values()
            ->all();

        Schema::table('purchase_invoice_details', function (Blueprint $table) use ($typeIdIndexes) {
            if (Schema::hasColumn('purchase_invoice_details', 'type_id')) {
                try {
                    $table->dropForeign(['type_id']);
                } catch (\Throwable $e) {
                    // المفتاح الأجنبي غير موجود أو غير مدعوم على SQLite — نتجاهل
                }
                foreach ($typeIdIndexes as $idxName) {
                    try {
                        $table->dropIndex($idxName);
                    } catch (\Throwable $e) {
                        // الفهرس غير موجود — نتجاهل
                    }
                }
            }
        });

        Schema::table('purchase_invoice_details', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_invoice_details', 'type_id')) {
                $table->dropColumn('type_id');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('purchase_invoice_details')) {
            return;
        }

        Schema::table('purchase_invoice_details', function (Blueprint $table) {
            if (!Schema::hasColumn('purchase_invoice_details', 'type_id')) {
                $table->unsignedBigInteger('type_id')->nullable()
                      ->comment('النوع من type (أُعيد في التراجع فقط)');
                $table->index('type_id');
                $table->foreign('type_id')
                      ->references('id')->on('type')
                      ->onDelete('restrict')
                      ->onUpdate('cascade');
            }
        });
    }
};
