<?php

namespace App\Reports\Accounting;

use App\Reports\Contracts\Report;
use Illuminate\Support\Facades\DB;

/**
 * تقرير جرد الحسابات السالبة (المرحلة 1 — إصلاح البيانات دون تعديل تلقائي).
 *
 * يعرض حسابات الصناديق والبنوك ذات الرصيد المحلي السالب فقط
 * مع إجراء تصحيحي مقترح (قيد افتتاحي / سند قبض) دون أي كتابة على البيانات.
 */
class NegativeAccountsReport implements Report
{
    public function key(): string
    {
        return 'negative-accounts';
    }

    public function title(): string
    {
        return 'جرد الحسابات السالبة';
    }

    public function description(): string
    {
        return 'رصد الصناديق والبنوك ذات الأرصدة السالبة مع إجراء مقترح (قراءة فقط).';
    }

    public function icon(): string
    {
        return 'exclamation-triangle';
    }

    public function category(): string
    {
        return 'accounting';
    }

    public function filters(): array
    {
        return [
            [
                'key'     => 'scope',
                'label'   => 'نطاق الحسابات',
                'type'    => 'select',
                'col'     => 'col-md-3',
                'value'   => 'cash_banks',
                'options' => [
                    ['value' => 'cash_banks', 'label' => 'الصناديق والبنوك فقط'],
                    ['value' => 'all',        'label' => 'كل الحسابات المدينة'],
                ],
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'acc_code',         'label' => 'رمز الحساب',        'type' => 'text',  'footer' => 'none'],
            ['key' => 'acc_name',         'label' => 'اسم الحساب',        'type' => 'text',  'footer' => 'none'],
            ['key' => 'account_type',     'label' => 'النوع',             'type' => 'text',  'footer' => 'none'],
            ['key' => 'local_balance',    'label' => 'الرصيد المحلي',     'type' => 'money', 'footer' => 'sum'],
            ['key' => 'shortage',         'label' => 'مقدار العجز',       'type' => 'money', 'footer' => 'sum'],
            ['key' => 'suggested_action', 'label' => 'الإجراء المقترح',   'type' => 'text',  'footer' => 'none'],
        ];
    }

    public function run(array $filters): array
    {
        $scope = (string) ($filters['scope'] ?? 'cash_banks');

        $boxIds = DB::table('boxes')->pluck('accountID')->map(fn ($v) => (int) $v)->all();
        $bankIds = DB::table('banks')->pluck('accountID')->map(fn ($v) => (int) $v)->all();
        $cashBankIds = array_values(array_unique(array_merge($boxIds, $bankIds)));

        $query = DB::table('characcount as a')
            ->join('journal_entry_lines as l', 'l.accountID', '=', 'a.accountID')
            ->where('a.isPostable', 1)
            ->select([
                'a.accountID',
                'a.accCode',
                'a.accName',
                'a.nature',
                DB::raw('SUM(COALESCE(l.localDebit, 0) - COALESCE(l.localCredit, 0)) AS net_balance'),
            ])
            ->groupBy('a.accountID', 'a.accCode', 'a.accName', 'a.nature')
            ->havingRaw('SUM(COALESCE(l.localDebit, 0) - COALESCE(l.localCredit, 0)) < -0.01')
            ->orderBy('net_balance');

        if ($scope === 'cash_banks') {
            if (empty($cashBankIds)) {
                return [
                    'rows'   => [],
                    'totals' => ['local_balance' => 0.0, 'shortage' => 0.0],
                    'meta'   => [
                        'read_only' => true,
                        'message'   => 'لا توجد حسابات صناديق أو بنوك ذات رصيد سالب.',
                    ],
                ];
            }
            $query->whereIn('a.accountID', $cashBankIds);
        } else {
            // الحسابات ذات الطبيعة المدينة فقط
            $query->where('a.nature', 0);
        }

        $rows = [];
        $totalBalance = 0.0;
        $totalShortage = 0.0;

        foreach ($query->get() as $r) {
            $id = (int) $r->accountID;
            $bal = round((float) $r->net_balance, 2);
            $shortage = round(abs($bal), 2);
            $isBox = in_array($id, $boxIds, true);
            $isBank = in_array($id, $bankIds, true);

            $type = $isBox ? 'صندوق' : ($isBank ? 'بنك' : 'حساب مدين');
            $action = ($isBox || $isBank)
                ? 'سند قبض أو قيد افتتاحي لتغطية العجز البالغ ' . number_format($shortage, 2)
                : 'مراجعة القيود أو تسجيل قيد تسوية بمبلغ ' . number_format($shortage, 2);

            $rows[] = [
                'account_id'       => $id,
                'acc_code'         => (string) $r->accCode,
                'acc_name'         => (string) $r->accName,
                'account_type'     => $type,
                'local_balance'    => $bal,
                'shortage'         => $shortage,
                'suggested_action' => $action,
            ];

            $totalBalance += $bal;
            $totalShortage += $shortage;
        }

        return [
            'rows'   => $rows,
            'totals' => [
                'local_balance' => round($totalBalance, 2),
                'shortage'      => round($totalShortage, 2),
            ],
            'meta'   => [
                'read_only' => true,
                'count'     => count($rows),
                'message'   => count($rows) === 0
                    ? 'لا توجد حسابات سالبة حالياً.'
                    : 'تقرير للعرض فقط — لا يقوم النظام بتعديل الأرصدة التاريخية تلقائياً.',
            ],
        ];
    }
}

