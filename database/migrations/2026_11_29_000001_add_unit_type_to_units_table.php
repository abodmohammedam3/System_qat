<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة نوع الوحدة (unit_type) لجدول الوحدات
     * -----------------------------------------------------
     * القيم المسموحة:
     *  - weight       : وحدة وزن — معامل التحويل (conversion_factor) يعادل
     *                   عدد الجرامات في الوحدة الواحدة (كيلو=1000، جرام=1).
     *  - counting     : وحدة عدّ — الوزن الفعلي يُدخل عند التوزيع
     *                   (unit_weight بالجرام لكل حبة/قطعة).
     *  - unclassified : غير مصنفة — لا تشارك في أي تحويل بين الوحدات
     *                   (يُرفض التحويل من/إليها برسالة "راجع المدير").
     *
     * التعبئة الأولية (Backfill) تُصنّف الأسماء القياسية المعروفة فقط؛
     * أي اسم آخر يبقى unclassified — لا يوجد تخمين تلقائي.
     */
    public function up(): void
    {
        if (!Schema::hasTable('units') || Schema::hasColumn('units', 'unit_type')) {
            return;
        }

        Schema::table('units', function (Blueprint $table) {
            $table->string('unit_type', 20)->default('unclassified')
                  ->comment('weight | counting | unclassified');
        });

        // الأسماء القياسية المعروفة فقط (نفس قوائم التهجيرات السابقة)
        $weightNames = [
            'كيلو', 'كيلوجرام', 'كيلو جرام', 'كيلوغرام', 'kg', 'KG', 'Kg',
            'جرام', 'غرام', 'g', 'G', 'جم',
        ];
        $countingNames = ['الحبة', 'حبة', 'حبه', 'حب', 'قطعة', 'قطعه'];

        try {
            DB::table('units')->whereIn('UnitName', $weightNames)
                ->update(['unit_type' => 'weight']);
            DB::table('units')->whereIn('UnitName', $countingNames)
                ->update(['unit_type' => 'counting']);

            // ضبط معامل التحويل لوحدات الوزن القياسية (مطابق لتعبئة
            // التهجير 2026_11_25_000003 — يحمي من قيم ناقصة أُدخلت لاحقًا)
            DB::table('units')->whereIn('UnitName', ['كيلو', 'كيلوجرام', 'كيلو جرام', 'كيلوغرام', 'kg', 'KG', 'Kg'])
                ->where(function ($q) {
                    $q->whereNull('conversion_factor')->orWhere('conversion_factor', '<=', 0);
                })
                ->update(['conversion_factor' => 1000]);
            DB::table('units')->whereIn('UnitName', ['جرام', 'غرام', 'g', 'G', 'جم'])
                ->where(function ($q) {
                    $q->whereNull('conversion_factor')->orWhere('conversion_factor', '<=', 0);
                })
                ->update(['conversion_factor' => 1]);
        } catch (\Throwable $e) {
            // تعبئة اختيارية — لا نكسر التهجير عند فشلها
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('units') && Schema::hasColumn('units', 'unit_type')) {
            Schema::table('units', function (Blueprint $table) {
                $table->dropColumn('unit_type');
            });
        }
    }
};
