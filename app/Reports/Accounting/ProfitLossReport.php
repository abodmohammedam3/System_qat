<?php

namespace App\Reports\Accounting;

use App\Reports\Contracts\Report;
use Illuminate\Support\Facades\DB;

/**
 * تقرير الأرباح والخسائر — قائمة الدخل للفترة.
 *
 * المصدر الوحيد: القيود المحاسبية المرحّلة (journal_entry_lines) بالعملة
 * المحلية وقت الترحيل (localDebit/localCredit). لا يستخدم المستندات
 * (فواتير/سندات) مباشرة، فلا تدخل أي مسودة غير مرحّلة.
 *
 * التصنيف من دليل الحسابات (شجرة الحسابات) عبر system_key للأب:
 *  - الإيرادات: كل الحسابات تحت «الإيرادات» (revenues).
 *      طبيعة دائنة (nature=1) → إيراد (دائن − مدين).
 *      طبيعة مدينة (nature=0، مثل مردود المبيعات والخصم المسموح) → تخفيض إيراد.
 *  - تكلفة المبيعات: الحسابات تحت «تكلفة المبيعات» (cost_of_sales).
 *  - المصروفات: الحسابات تحت «المصروفات» (expenses) عدا تكلفة المبيعات.
 *
 * صافي الربح = صافي الإيرادات − تكلفة المبيعات − المصروفات.
 */
class ProfitLossReport implements Report
{
    public function key(): string
    {
        return 'profit-loss';
    }

    public function title(): string
    {
        return 'الأرباح والخسائر';
    }

    public function description(): string
    {
        return 'قائمة الدخل من القيود المحاسبية: الإيرادات، تكلفة المبيعات، مجمل الربح، المصروفات وصافي الربح للفترة';
    }

    public function icon(): string
    {
        return 'graph-up-arrow';
    }

    public function category(): string
    {
        return 'accounting';
    }

    public function filters(): array
    {
        return [
            [
                'key'   => 'date_from',
                'required' => true,
                'label' => 'من تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
            [
                'key'   => 'date_to',
                'required' => true,
                'label' => 'إلى تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'line',        'label' => 'البند',           'type' => 'text'],
            ['key' => 'section',     'label' => 'القسم',           'type' => 'text'],
            ['key' => 'amount',      'label' => 'المبلغ (' . \App\Support\Money::systemCode() . ')', 'type' => 'money', 'footer' => 'none', 'color' => 'green'],
            ['key' => 'percentage',  'label' => 'النسبة من الإيراد', 'type' => 'text'],
        ];
    }

    public function run(array $filters): array
    {
        $dateFrom = (string) ($filters['date_from'] ?? '');
        $dateTo   = (string) ($filters['date_to'] ?? '');

        // ── 1) تصنيف الحسابات من شجرة الدليل ─────────────────────────
        $chart = DB::table('characcount')
            ->get(['accountID', 'accCode', 'accName', 'accParent', 'nature', 'system_key']);

        $byId = $chart->keyBy('accountID');
        $classOf = [];

        foreach ($chart as $acc) {
            $type = $this->classify($acc, $byId);
            if ($type !== null) {
                $classOf[(int) $acc->accountID] = $type;
            }
        }

        $revenueIds = array_keys(array_filter($classOf, fn ($t) => $t === 'revenue' || $t === 'revenue_contra'));
        $cogsIds    = array_keys(array_filter($classOf, fn ($t) => $t === 'cogs'));
        $expenseIds = array_keys(array_filter($classOf, fn ($t) => $t === 'expense'));

        $relevant = array_merge($revenueIds, $cogsIds, $expenseIds);

        // ── 2) حركة الفترة من القيود ─────────────────────────────────
        $movements = [];

        if ($relevant !== []) {
            $query = DB::table('journal_entry_lines as l')
                ->join('journal_entries as je', 'je.entryID', '=', 'l.entryID')
                ->whereIn('l.accountID', $relevant)
                ->groupBy('l.accountID')
                ->selectRaw('l.accountID as accountID')
                ->selectRaw('COALESCE(SUM(l.localDebit), 0) as d')
                ->selectRaw('COALESCE(SUM(l.localCredit), 0) as c');

            if ($dateFrom !== '') {
                $query->where('je.entryDate', '>=', $dateFrom);
            }
            if ($dateTo !== '') {
                $query->where('je.entryDate', '<=', $dateTo);
            }

            foreach ($query->get() as $r) {
                $movements[(int) $r->accountID] = [
                    'd' => (float) $r->d,
                    'c' => (float) $r->c,
                ];
            }
        }

        // ── 3) بناء البنود ──────────────────────────────────────────
        $rows = [];

        $revenueTotal = 0.0;
        $salesGross = 0.0;
        $contraTotal = 0.0;

        $revenueAccounts = $chart->filter(fn ($a) => isset($classOf[(int) $a->accountID])
            && in_array($classOf[(int) $a->accountID], ['revenue', 'revenue_contra'], true))
            ->sortBy('accCode');

        foreach ($revenueAccounts as $acc) {
            $id = (int) $acc->accountID;
            if (! isset($movements[$id])) {
                continue;
            }

            $d = $movements[$id]['d'];
            $c = $movements[$id]['c'];
            $isContra = $classOf[$id] === 'revenue_contra';

            // الإيراد طبيعته دائنة: (دائن − مدين). الحساب المقابل (مردود) يُعرض سالباً.
            $amount = $isContra ? ($d - $c) : ($c - $d);

            if (abs($amount) < 0.005) {
                continue;
            }

            if ($isContra) {
                $contraTotal += $amount;
            } else {
                $salesGross += $amount;
            }
            $revenueTotal += ($c - $d);

            $rows[] = [
                'id'      => $id,
                'line'    => trim(($acc->accCode ?? '') . ' - ' . ($acc->accName ?? '')),
                'section' => 'الإيرادات',
                'amount'  => round($isContra ? -$amount : $amount, 2),
            ];
        }

        $netRevenue = round($revenueTotal, 2);

        // تكلفة المبيعات
        $cogsTotal = 0.0;
        $cogsAccounts = $chart->filter(fn ($a) => ($classOf[(int) $a->accountID] ?? null) === 'cogs')->sortBy('accCode');

        foreach ($cogsAccounts as $acc) {
            $id = (int) $acc->accountID;
            if (! isset($movements[$id])) {
                continue;
            }

            $net = $movements[$id]['d'] - $movements[$id]['c'];
            if (abs($net) < 0.005) {
                continue;
            }

            $cogsTotal += $net;

            $rows[] = [
                'id'      => $id,
                'line'    => trim(($acc->accCode ?? '') . ' - ' . ($acc->accName ?? '')),
                'section' => 'التكلفة',
                'amount'  => round(-$net, 2),
            ];
        }

        $netCogs = round($cogsTotal, 2);
        $grossProfit = round($netRevenue - $netCogs, 2);

        // المصروفات
        $expensesTotal = 0.0;
        $expenseAccounts = $chart->filter(fn ($a) => ($classOf[(int) $a->accountID] ?? null) === 'expense')->sortBy('accCode');

        foreach ($expenseAccounts as $acc) {
            $id = (int) $acc->accountID;
            if (! isset($movements[$id])) {
                continue;
            }

            $net = $movements[$id]['d'] - $movements[$id]['c'];
            if (abs($net) < 0.005) {
                continue;
            }

            $expensesTotal += $net;

            $rows[] = [
                'id'      => $id,
                'line'    => trim(($acc->accCode ?? '') . ' - ' . ($acc->accName ?? '')),
                'section' => 'المصروفات',
                'amount'  => round(-$net, 2),
            ];
        }

        $expenses = round($expensesTotal, 2);
        $netProfit = round($grossProfit - $expenses, 2);

        // ── 4) صفوف الملخص ──────────────────────────────────────────
        $pct = fn (float $v): string => abs($netRevenue) > 0.005
            ? round(($v / $netRevenue) * 100, 1) . '%'
            : '—';

        $nextId = 1_000_000;

        $rows[] = [
            'id' => $nextId++, 'line' => 'صافي الإيرادات', 'section' => 'الإيرادات',
            'amount' => $netRevenue, 'percentage' => $netRevenue !== 0.0 ? '100%' : '—',
        ];
        $rows[] = [
            'id' => $nextId++, 'line' => 'مجمل الربح', 'section' => 'النتيجة',
            'amount' => $grossProfit, 'percentage' => $pct($grossProfit),
        ];
        $rows[] = [
            'id' => $nextId++, 'line' => 'صافي الربح / الخسارة', 'section' => 'النتيجة',
            'amount' => $netProfit, 'percentage' => $pct($netProfit),
        ];

        // ضمان وجود النسبة لكل بند مبيعات/تكلفة/مصروف
        foreach ($rows as &$row) {
            if (! isset($row['percentage'])) {
                $row['percentage'] = $pct((float) $row['amount']);
            }
        }
        unset($row);

        return [
            'rows'   => $rows,
            'totals' => [
                'net_revenue'   => $netRevenue,
                'net_cogs'      => $netCogs,
                'gross_profit'  => $grossProfit,
                'expenses'      => $expenses,
                'net_profit'    => $netProfit,
            ],
            'meta'   => [
                'totals_labels' => [
                    'net_revenue'  => 'صافي الإيرادات',
                    'net_cogs'     => 'تكلفة المبيعات',
                    'gross_profit' => 'مجمل الربح',
                    'expenses'     => 'المصروفات',
                    'net_profit'   => 'صافي الربح / الخسارة',
                ],
                'period'   => [
                    'from' => $dateFrom !== '' ? $dateFrom : null,
                    'to'   => $dateTo !== '' ? $dateTo : null,
                ],
                'currency' => 'العملة المحلية (' . \App\Support\Money::systemCode() . ')',
                'source'   => 'القيود المحاسبية المحلية (localDebit/localCredit)',
            ],
        ];
    }

    /**
     * تصنيف حساب حسب سلسلة آبائه في شجرة الدليل (system_key للأب).
     *
     * @return string|null revenue | revenue_contra | cogs | expense | null
     */
    private function classify(object $account, $byId): ?string
    {
        $current = $account;
        $hops = 0;
        $branch = null;

        while ($current && $hops < 15) {
            $key = (string) ($current->system_key ?? '');

            if ($key === 'revenues') {
                $branch = 'revenue';
                break;
            }
            if ($key === 'cost_of_sales') {
                $branch = 'cogs';
                break;
            }
            if ($key === 'expenses') {
                $branch = 'expense';
                break;
            }

            $parentId = $current->accParent ?? null;
            if (! $parentId) {
                break;
            }

            $current = $byId->get($parentId);
            $hops++;
        }

        if ($branch === null) {
            return null;
        }

        if ($branch === 'revenue') {
            // داخل شجرة الإيرادات: الطبيعة المدينة = حساب مقابل (مردود/خصم)
            return ((int) ($account->nature ?? 0)) === 0
                ? 'revenue_contra'
                : 'revenue';
        }

        return $branch;
    }
}
