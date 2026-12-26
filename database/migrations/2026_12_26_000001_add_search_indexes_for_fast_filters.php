<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * المرحلة 4 (الأداء): فهارس ناقصة لتسريع فلاتر البحث على الشاشات الكبيرة.
 * تُنشأ فقط إن لم تكن موجودة (قاعدة الإنتاج قد تحتوي بعضها)، وتُحذف في down().
 */
return new class extends Migration
{
    /** @var array<int, array{table:string, name:string, columns:array<int,string>}> */
    private array $indexes = [
        ['table' => 'sales_invoices',   'name' => 'idx_s4_si_reference',        'columns' => ['reference']],
        ['table' => 'purchase_invoices', 'name' => 'idx_s4_pi_reference',       'columns' => ['reference']],
        ['table' => 'sales_returns',    'name' => 'idx_s4_sr_reference',        'columns' => ['reference']],
        ['table' => 'purchase_returns', 'name' => 'idx_s4_pr_reference',        'columns' => ['reference']],
        ['table' => 'receipt_vouchers', 'name' => 'idx_s4_rv_is_posted_created', 'columns' => ['is_posted', 'created_at']],
        ['table' => 'payment_vouchers', 'name' => 'idx_s4_pv_is_posted_date',   'columns' => ['is_posted', 'voucherDate']],
        ['table' => 'payment_vouchers', 'name' => 'idx_s4_pv_payment_account',  'columns' => ['paymentAccountID', 'voucherDate']],
        ['table' => 'inventory_movement_details', 'name' => 'idx_s4_imd_code',  'columns' => ['code']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $idx) {
            if (!Schema::hasTable($idx['table'])) {
                continue;
            }
            if ($this->indexExists($idx['table'], $idx['name'])) {
                continue;
            }
            // تخطَّ العمود إن لم يوجد في هذه النسخة من المخطط
            $missing = array_values(array_filter(
                $idx['columns'],
                fn ($col) => !Schema::hasColumn($idx['table'], $col)
            ));
            if ($missing) {
                continue;
            }
            $cols = implode(', ', array_map(fn ($c) => "`{$c}`", $idx['columns']));
            DB::statement("ALTER TABLE `{$idx['table']}` ADD INDEX `{$idx['name']}` ({$cols})");
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $idx) {
            if (!Schema::hasTable($idx['table'])) {
                continue;
            }
            if (!$this->indexExists($idx['table'], $idx['name'])) {
                continue;
            }
            DB::statement("ALTER TABLE `{$idx['table']}` DROP INDEX `{$idx['name']}`");
        }
    }

    private function indexExists(string $table, string $name): bool
    {
        $row = DB::selectOne(
            "SELECT COUNT(*) AS c FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?",
            [$table, $name]
        );
        return (int) ($row->c ?? 0) > 0;
    }
};
