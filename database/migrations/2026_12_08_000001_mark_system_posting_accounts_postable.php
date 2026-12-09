<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * تصحيح أهلية الترحيل للحسابات النظامية الورقية.
 *
 * المشكلة: كان كل الحسابات النظامية isPostable = 0، بما فيها الحسابات التي
 * تُرحّل إليها فواتير البيع والمرتجعات فعلياً (4101، 5101، 4201، 4202)،
 * فتستبعدها كشوف الحساب ونطاق التقارير رغم أنها تحمل حركة.
 *
 * الشرط الأمن: لا نعلّم حساباً قابلاً للترحيل إلا إذا لم يكن له أبناء
 * (أي أنه ليس حساباً تجميعياً). الحسابات التجميعية (1103 العملاء،
 * 2101 الموردون، 41، 51 ...) تبقى كما هي.
 *
 * لا يمس هذا الترحيل أي رصيد أو قيد أو حركة — عمود أهلية فقط.
 */
return new class extends Migration
{
    private const SYSTEM_KEYS = [
        'sales_revenue',
        'cost_of_goods_sold',
        'sales_returns',
        'allowed_discount',
    ];

    public function up(): void
    {
        foreach (self::SYSTEM_KEYS as $key) {
            $account = DB::table('characcount')->where('system_key', $key)->first();

            if (! $account) {
                continue;
            }

            $hasChildren = DB::table('characcount')
                ->where('accParent', $account->accountID)
                ->exists();

            if ($hasChildren) {
                continue; // حساب تجميعي — لا يُعلَّم
            }

            DB::table('characcount')
                ->where('accountID', $account->accountID)
                ->update(['isPostable' => 1]);
        }

        Cache::forget('reports.chart-scope.v1');
    }

    public function down(): void
    {
        DB::table('characcount')
            ->whereIn('system_key', self::SYSTEM_KEYS)
            ->update(['isPostable' => 0]);

        Cache::forget('reports.chart-scope.v1');
    }
};
