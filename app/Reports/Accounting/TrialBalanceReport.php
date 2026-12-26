<?php

namespace App\Reports\Accounting;

use App\Models\Accounting\JournalEntryLine;
use App\Reports\Contracts\Report;
use Illuminate\Support\Facades\DB;

/**
 * ميزان المراجعة (Trial Balance).
 *
 * لكل حساب له حركة أو رصيد افتتاحي خلال الفترة:
 *  - رصيد افتتاحي (ما قبل تاريخ البداية) موزّعاً على عمودي مدين/دائن.
 *  - حركة الفترة (مدين/دائن).
 *  - رصيد ختامي = افتتاحي + حركة الفترة موزّعاً على عمودي مدين/دائن.
 *
 * كل المبالغ بعملة النظام (localDebit/localCredit) المحفوظة وقت الترحيل.
 */
class TrialBalanceReport implements Report
{
    public function key(): string
    {
        return 'trial-balance';
    }

    public function title(): string
    {
        return 'ميزان المراجعة';
    }

    public function description(): string
    {
        return 'أرصدة الحسابات: رصيد افتتاحي، حركة الفترة، ورصيد ختامي (مدين/دائن)';
    }

    public function icon(): string
    {
        return 'bounding-box-circles';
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
            ['key' => 'code',           'label' => 'رمز الحساب',    'type' => 'text'],
            ['key' => 'account',        'label' => 'اسم الحساب',    'type' => 'text'],
            ['key' => 'opening_debit',  'label' => 'افتتاحي مدين',  'type' => 'money', 'footer' => 'sum'],
            ['key' => 'opening_credit', 'label' => 'افتتاحي دائن',  'type' => 'money', 'footer' => 'sum'],
            ['key' => 'debit',          'label' => 'حركة مدين',     'type' => 'money', 'footer' => 'sum'],
            ['key' => 'credit',         'label' => 'حركة دائن',     'type' => 'money', 'footer' => 'sum'],
            ['key' => 'closing_debit',  'label' => 'ختامي مدين',    'type' => 'money', 'footer' => 'sum'],
            ['key' => 'closing_credit', 'label' => 'ختامي دائن',    'type' => 'money', 'footer' => 'sum'],
        ];
    }

    public function run(array $filters): array
    {
        $dateFrom = (string) ($filters['date_from'] ?? '');
        $dateTo   = (string) ($filters['date_to'] ?? '');

        // ── 1) الأرصدة الافتتاحية: من آخر لقطة إقفال + الحركة بعدها (المرحلة 5)
        //    بلا لقطة إقفال: كل ما قبل تاريخ البداية (السلوك السابق).
        $opening = [];
        $closingBoundary = $dateFrom !== ''
            ? app(\App\Services\Accounting\PeriodClosingService::class)->reportBoundary($dateFrom)
            : null;

        if ($closingBoundary) {
            foreach ($closingBoundary['balances'] as $accId => $b) {
                $opening[(int) $accId] = ['d' => (float) $b['d'], 'c' => (float) $b['c']];
            }

            // الحركة بعد نهاية الفترة المقفلة وقبل بداية التقرير (بلا القيد الافتتاحي لتجنب التكرار)
            $rows = JournalEntryLine::query()
                ->join('journal_entries as je', 'je.entryID', '=', 'journal_entry_lines.entryID')
                ->where('je.entryDate', '>', $closingBoundary['period_end'])
                ->where('je.entryDate', '<', $dateFrom)
                ->where(function ($q) {
                    $q->whereNull('je.docType')->orWhere('je.docType', '<>', 'fiscal_opening');
                })
                ->groupBy('journal_entry_lines.accountID')
                ->selectRaw('journal_entry_lines.accountID as accountID')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localDebit), 0) as d')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localCredit), 0) as c')
                ->get();

            foreach ($rows as $r) {
                $accId = (int) $r->accountID;
                $opening[$accId] = [
                    'd' => round((float) ($opening[$accId]['d'] ?? 0) + (float) $r->d, 2),
                    'c' => round((float) ($opening[$accId]['c'] ?? 0) + (float) $r->c, 2),
                ];
            }
        } elseif ($dateFrom !== '') {
            $rows = JournalEntryLine::query()
                ->join('journal_entries as je', 'je.entryID', '=', 'journal_entry_lines.entryID')
                ->where('je.entryDate', '<', $dateFrom)
                ->groupBy('journal_entry_lines.accountID')
                ->selectRaw('journal_entry_lines.accountID as accountID')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localDebit), 0) as d')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localCredit), 0) as c')
                ->get();

            foreach ($rows as $r) {
                $opening[(int) $r->accountID] = [
                    'd' => (float) $r->d,
                    'c' => (float) $r->c,
                ];
            }
        }

        // ── 2) حركة الفترة ──
        $query = JournalEntryLine::query()
            ->join('journal_entries as je', 'je.entryID', '=', 'journal_entry_lines.entryID')
            ->join('characcount as ca', 'ca.accountID', '=', 'journal_entry_lines.accountID')
            ->select([
                'ca.accountID',
                'ca.accCode as code',
                'ca.accName as account',
            ])
            ->selectRaw('COALESCE(SUM(journal_entry_lines.localDebit), 0) as debit')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.localCredit), 0) as credit')
            ->groupBy('ca.accountID', 'ca.accCode', 'ca.accName');

        if ($closingBoundary) {
            $query->where('je.entryDate', '>', $closingBoundary['period_end']);
            $query->where(function ($q) {
                $q->whereNull('je.docType')->orWhere('je.docType', '<>', 'fiscal_opening');
            });
        }

        if ($dateFrom !== '') {
            $query->where('je.entryDate', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->where('je.entryDate', '<=', $dateTo);
        }

        $period = $query->get()->keyBy('accountID');

        // ── 3) دمج الحسابات: من له حركة فترة أو رصيد افتتاحي غير صفري ──
        $ids = collect($period->keys())
            ->merge(array_keys($opening))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $accounts = DB::table('characcount')
            ->whereIn('accountID', $ids->all())
            ->orderBy('accCode')
            ->get(['accountID', 'accCode', 'accName'])
            ->keyBy('accountID');

        $rows = [];
        $totals = [
            'opening_debit'  => 0.0,
            'opening_credit' => 0.0,
            'debit'          => 0.0,
            'credit'         => 0.0,
            'closing_debit'  => 0.0,
            'closing_credit' => 0.0,
        ];

        foreach ($accounts as $accId => $acc) {
            $openD = (float) ($opening[$accId]['d'] ?? 0);
            $openC = (float) ($opening[$accId]['c'] ?? 0);
            $openNet = $openD - $openC;

            $periodRow = $period->get($accId);
            $debit  = (float) ($periodRow->debit ?? 0);
            $credit = (float) ($periodRow->credit ?? 0);

            // لا نعرض الحسابات الصفرية تماماً
            if (abs($openNet) < 0.005 && abs($debit) < 0.005 && abs($credit) < 0.005) {
                continue;
            }

            $closingNet = $openNet + $debit - $credit;

            $row = [
                'id'             => (int) $accId,
                'code'           => (string) ($acc->accCode ?? ''),
                'account'        => (string) ($acc->accName ?? ''),
                'opening_debit'  => round(max(0.0, $openNet), 2),
                'opening_credit' => round(max(0.0, -$openNet), 2),
                'debit'          => round($debit, 2),
                'credit'         => round($credit, 2),
                'closing_debit'  => round(max(0.0, $closingNet), 2),
                'closing_credit' => round(max(0.0, -$closingNet), 2),
            ];

            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $row[$key];
            }

            $rows[] = $row;
        }

        foreach ($totals as $key => $value) {
            $totals[$key] = round($value, 2);
        }

        return [
            'rows'   => $rows,
            'totals' => $totals,
            'meta'   => [],
        ];
    }
}
