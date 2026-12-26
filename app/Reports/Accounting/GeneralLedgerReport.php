<?php

namespace App\Reports\Accounting;

use App\Models\Accounting\JournalEntryLine;
use App\Reports\Contracts\Report;

/**
 * دفتر الأستاذ العام (General Ledger).
 *
 * كل بنود القيود مرتبة زمنياً — المستوى الأدق في دفتر الحسابات.
 */
class GeneralLedgerReport implements Report
{
    /** عدد صفوف الصفحة الواحدة */
    private const PER_PAGE = 50;

    public function key(): string
    {
        return 'general-ledger';
    }

    public function title(): string
    {
        return 'دفتر الأستاذ العام';
    }

    public function description(): string
    {
        return 'جميع بنود القيود مرتبة زمنياً مع الإجماليات';
    }

    public function icon(): string
    {
        return 'journal-text';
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
            [
                'key'    => 'account_id',
                'label'  => 'الحساب',
                'type'   => 'account',
                'mode'   => 'all',
                'source' => 'accounts',
                'col'    => 'col-md-3',
            ],
            [
                'key'    => 'doc_type',
                'label'  => 'نوع المستند',
                'type'   => 'select',
                'source' => 'docTypes',
                'col'    => 'col-md-3',
            ],
            [
                'key'   => 'search',
                'label' => 'بحث',
                'type'  => 'text',
                'col'   => 'col-md-3',
            ],
            [
                'key'    => 'currency_id',
                'label'  => 'العملة',
                'type'   => 'select',
                'source' => 'coins',
                'col'    => 'col-md-3',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'entry_date',   'label' => 'التاريخ',      'type' => 'date'],
            ['key' => 'entry_no',     'label' => 'رقم القيد',    'type' => 'text'],
            ['key' => 'doc_type',     'label' => 'نوع المستند',  'type' => 'text'],
            ['key' => 'doc_number',   'label' => 'رقم المستند',  'type' => 'text'],
            ['key' => 'account',      'label' => 'الحساب',       'type' => 'text'],
            ['key' => 'description',  'label' => 'البيان',       'type' => 'text'],
            ['key' => 'currency',     'label' => 'العملة',       'type' => 'text'],
            ['key' => 'debit',        'label' => 'مدين',         'type' => 'money', 'footer' => 'sum'],
            ['key' => 'credit',       'label' => 'دائن',         'type' => 'money', 'footer' => 'sum'],
            ['key' => 'balance',      'label' => 'الرصيد التراكمي', 'type' => 'money'],
        ];
    }

    public function run(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));

        $currencyId = null;
        $rawCurrency = $filters['currency_id'] ?? null;

        if ($rawCurrency !== null && trim((string) $rawCurrency) !== '') {
            $rawCurrency = trim((string) $rawCurrency);

            if (! ctype_digit($rawCurrency) || (int) $rawCurrency <= 0) {
                throw new \InvalidArgumentException('قيمة فلتر العملة غير صالحة');
            }

            if (! \App\Models\Accounting\Coin::query()->where('coinsID', (int) $rawCurrency)->exists()) {
                throw new \InvalidArgumentException('العملة المحددة غير موجودة');
            }

            $currencyId = (int) $rawCurrency;
        }

        // عند اختيار عملة معيّنة تُعرض مبالغ الحركة بعملتها الأصلية؛
        // وبدون فلتر عملة تُعرض المبالغ المحلية (عملة النظام) كما في السابق.
        $showOriginalCurrency = $currencyId !== null;
        $systemCode = \App\Models\Accounting\Coin::query()
            ->where('coinsSystem', 1)
            ->value('coinsCode') ?? '';

        $query = JournalEntryLine::query()
            ->join('journal_entries as je', 'je.entryID', '=', 'journal_entry_lines.entryID')
            ->join('characcount as ca', 'ca.accountID', '=', 'journal_entry_lines.accountID')
            ->leftJoin('coins as line_coin', 'line_coin.coinsID', '=', 'journal_entry_lines.coinsID')
            ->select([
                'journal_entry_lines.entryID',
                'je.entryNo',
                'je.entryDate',
                'je.docType',
                'je.docNumber',
                'je.description2',
                'ca.accCode as account_code',
                'ca.accName as account_name',
                'line_coin.coinsCode as line_coin_code',
                'journal_entry_lines.debit',
                'journal_entry_lines.credit',
                'journal_entry_lines.localDebit',
                'journal_entry_lines.localCredit',
            ]);

        if ($currencyId !== null) {
            $query->where('journal_entry_lines.coinsID', $currencyId);
        }

        if (!empty($filters['date_from'])) {
            $query->where('je.entryDate', '>=', $filters['date_from']);
        }

        if (!empty($filters['date_to'])) {
            $query->where('je.entryDate', '<=', $filters['date_to']);
        }

        if (!empty($filters['doc_type'])) {
            $query->where('je.docType', $filters['doc_type']);
        }

        $search = $filters['search'] ?? '';
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('je.entryNo', 'like', "%{$search}%")
                  ->orWhere('je.docNumber', 'like', "%{$search}%")
                  ->orWhere('je.description2', 'like', "%{$search}%")
                  ->orWhere('ca.accName', 'like', "%{$search}%")
                  ->orWhere('ca.accCode', 'like', "%{$search}%");
            });
        }

        $accountId = (int) ($filters['account_id'] ?? 0);
        if ($accountId > 0) {
            $query->where('journal_entry_lines.accountID', $accountId);
        }

        // ── الإجماليات على كل النتائج المطابقة (ليس الصفحة فقط) ──
        // نظّف الأعمدة قبل إضافة عمودي SUM (وإلا خلط MySQL بينهما ورفض الاستعلام)
        $sumDebit = $showOriginalCurrency ? 'journal_entry_lines.debit' : 'journal_entry_lines.localDebit';
        $sumCredit = $showOriginalCurrency ? 'journal_entry_lines.credit' : 'journal_entry_lines.localCredit';

        $totalsRow = (clone $query)->toBase()
            ->cloneWithout(['columns'])
            ->selectRaw("COALESCE(SUM({$sumDebit}), 0) as debit")
            ->selectRaw("COALESCE(SUM({$sumCredit}), 0) as credit")
            ->first();

        $total = (clone $query)->count();

        // B1: الطباعة/التصدير (all=true) تتجاوز الترقيم — كل الصفوف حتى حدّ export_max_rows
        $perPage = !empty($filters['_all'])
            ? max(1, min($total, (int) config('reports.export_max_rows', 50000)))
            : self::PER_PAGE;

        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);

        // الرصيد التراكمي عبر دالة نافذة (MySQL/MariaDB 10.2+):
        // مجموع (مدين − دائن) من أول صف مطابق حتى الصف الحالي — يستمر عبر الصفحات.
        $balanceExpr = "SUM(({$sumDebit}) - ({$sumCredit})) OVER (ORDER BY je.entryDate, je.entryID, journal_entry_lines.entryLineID)";

        $lines = (clone $query)
            ->selectRaw("{$balanceExpr} as running_balance")
            ->orderBy('je.entryDate')
            ->orderBy('je.entryID')
            ->orderBy('journal_entry_lines.entryLineID')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        $rows = [];

        foreach ($lines as $line) {
            $rows[] = [
                'id'          => (int) $line->entryID,
                'entry_date'  => $line->entryDate
                    ? \Illuminate\Support\Carbon::parse($line->entryDate)->format('Y-m-d')
                    : '',
                'entry_no'    => $line->entryNo ?? '',
                'doc_type'    => $line->docType ?? '',
                'doc_number'  => $line->docNumber ?? '',
                'account'     => trim(($line->account_code ?? '') . ' - ' . ($line->account_name ?? '')),
                'description' => $line->description2 ?? '',
                'currency'    => $showOriginalCurrency
                    ? ($line->line_coin_code ?? '')
                    : $systemCode,
                'debit'       => $showOriginalCurrency ? (float) $line->debit : (float) $line->localDebit,
                'credit'      => $showOriginalCurrency ? (float) $line->credit : (float) $line->localCredit,
                'balance'     => round((float) ($line->running_balance ?? 0), 2),
            ];
        }

        return [
            'rows'   => $rows,
            'totals' => [
                'debit'  => (float) ($totalsRow->debit ?? 0),
                'credit' => (float) ($totalsRow->credit ?? 0),
            ],
            'meta'   => [
                'pagination' => [
                    'current_page' => $page,
                    'last_page'    => $lastPage,
                    'per_page'     => $perPage,
                    'total'        => $total,
                ],
            ],
        ];
    }
}
