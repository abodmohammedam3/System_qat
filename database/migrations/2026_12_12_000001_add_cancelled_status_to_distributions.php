<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * حالة "ملغى" للحجز (شاشة التوزيع).
 * ---------------------------------------------------------
 * النموذج المعتمد: التوزيع حجز مخزون فقط. الإلغاء يحرّر الكمية
 * المحجوزة دون حذف الصفوف ودون حركة عكسية أو قيد محاسبي.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "ALTER TABLE `distributions` MODIFY `status` "
            . "ENUM('draft','invoiced','cancelled') NOT NULL DEFAULT 'draft'"
        );
    }

    public function down(): void
    {
        // لا يمكن الرجوع إن كانت هناك صفوف بحالة cancelled
        DB::table('distributions')->where('status', 'cancelled')->update(['status' => 'draft']);

        DB::statement(
            "ALTER TABLE `distributions` MODIFY `status` "
            . "ENUM('draft','invoiced') NOT NULL DEFAULT 'draft'"
        );
    }
};
