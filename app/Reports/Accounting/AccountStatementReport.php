<?php

namespace App\Reports\Accounting;

use App\Models\Accounting\CharAccount;
use App\Models\Accounting\JournalEntryLine;
use App\Reports\Contracts\Report;
use App\Services\ChartAccountScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * كشف حساب (عميل / رعوي / أي حساب من الدليل).
 *
 * حركة حساب واحد زمنياً مع رصيد أول المدة والرصيد التراكمي.
 * الرصيد يُحسب حسب طبيعة الحساب (nature): مدينة أو دائنة.
 */
class AccountStatementReport implements Report
{
    public function key(): string
    {
        return 'account-statement';
    }

    public function title(): string
    {
        return 'حركات العمليات';
    }

    public function description(): string
    {
        return 'حركات الحسابات مع رصيد أول المدة والرصيد التراكمي';
    }

    public function icon(): string
    {
        return 'receipt';
    }

    public function category(): string
    {
        return 'accounting';
    }

    /**
     * ثلاثة حقول للحسابات:
     *  - account_parent: الحساب الرئيسي (الأب المباشر) — إلزامي.
     *  - account_from / account_to: نطاق الأبناء المباشرين تحت الأب.
     */
    public function filters(): array
    {
        return [
            // توافق خلفي: روابط قديمة تحمل account_id مفرد — خفي (لا يُرسم في الواجهة)
            [
                'key'    => 'account_id',
                'label'  => '',
                'type'   => 'number',
                'hidden' => true,
            ],
            [
                'key'    => 'account_parent',
                'label'  => 'الحساب',
                'type'   => 'account',
                'mode'   => 'parent',
                'source' => 'accounts',
                'col'    => 'col-md-4',
            ],
            [
                'key'   => 'account_from',
                'label'  => 'من حساب',
                'type'   => 'account',
                'mode'   => 'child',
                'source' => 'accounts',
                'col'    => 'col-md-4',
            ],
            [
                'key'    => 'account_to',
                'label'  => 'إلى حساب',
                'type'   => 'account',
                'mode'   => 'child',
                'source' => 'accounts',
                'col'    => 'col-md-4',
            ],
            [
                'key'   => 'date_from',
                'label' => 'من تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
            [
                'key'   => 'date_to',
                'label' => 'إلى تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'date',         'label' => 'التاريخ',         'type' => 'date'],
            ['key' => 'doc_type',     'label' => 'نوع المستند',     'type' => 'text'],
            ['key' => 'doc_number',   'label' => 'رقم المستند',     'type' => 'text'],
            ['key' => 'entry_no',     'label' => 'رقم القيد',       'type' => 'text'],
            ['key' => 'description',  'label' => 'البيان',          'type' => 'text'],
            ['key' => 'currency',     'label' => 'العملة',          'type' => 'text'],
            ['key' => 'debit',        'label' => 'مدين',            'type' => 'money', 'footer' => 'sum'],
            ['key' => 'credit',       'label' => 'دائن',            'type' => 'money', 'footer' => 'sum'],
            ['key' => 'balance',      'label' => 'الرصيد',          'type' => 'money', 'footer' => 'last'],
        ];
    }

    /**
     * ترتيب طبيعي للأكواد: يحافظ على ترتيب الأرقام (1101 قبل 11010)
     * ويدعم الأكواد النصية (C901, C902...) دون فقدان قيمتها.
     *
     * @param  \Illuminate\Support\Collection<int, array>  $accounts
     * @return \Illuminate\Support\Collection<int, array>
     */
    private function sortByCode($accounts)
    {
        return $accounts
            ->sortBy(fn ($a) => (string) ($a['accCode'] ?? ''), SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * مقارنة كودي حساب نصيًّا (طبيعيًّا، غير حساس لحالة الأحرف).
     * لا تُستخدم أي مقارنة رقمية هنا لأنها تُفقد الأكواد النصية قيمتها.
     */
    private function compareCodes(string $a, string $b): int
    {
        return strnatcasecmp($a, $b);
    }

    public function run(array $filters): array
    {
        $startedAt = microtime(true);
        $maxRows = (int) config('reports.statement_max_rows', 20000);
        $maxSeconds = (float) config('reports.statement_max_seconds', 5);

        // ── 1) الأب إلزامي (رسالة واحدة فقط) ──
        $parentRaw = trim((string) ($filters['account_parent'] ?? ''));

        // توافق خلفي: روابط قديمة تحمل account_id المفرد
        // (ملاحظة: الحساب القديم قد يكون تجميعياً — نبحث في الدليل كاملاً لا في المؤهلين فقط)
        if ($parentRaw === '' && !empty($filters['account_id'])) {
            $legacyId = (int) $filters['account_id'];
            $byId = ChartAccountScope::eligible()->keyBy('accountID');
            if ($byId->has($legacyId)) {
                $parentRaw = (string) $byId->get($legacyId)['accParent'];
                $filters['account_from'] = $legacyId;
                $filters['account_to'] = $legacyId;
            }
        }

        if ($parentRaw === '') {
            return [
                'rows' => [], 'totals' => [],
                'meta' => ['message' => 'اختر الحساب الرئيسي أولاً (مثل: الصناديق، البنوك، العملاء...)'],
            ];
        }

        $eligible = ChartAccountScope::eligible();
        $eligibleById = $eligible->keyBy('accountID');

        // ── 2) النطاق: أبناء الأب المباشرين فقط ──
        $parentLabel = null;

        if ($parentRaw === 'all') {
            $scope = $this->sortByCode($eligible);
            $parentLabel = 'كل الحسابات التفصيلية';
        } else {
            $parentId = (int) $parentRaw;
            $children = $this->sortByCode(ChartAccountScope::childrenOf($parentId));

            if ($children->isNotEmpty()) {
                $scope = $children;
                $pRow = $eligibleById->get($parentId)
                    ?? ChartAccountScope::parents()->firstWhere('accountID', $parentId);
                $parentLabel = $pRow
                    ? (($pRow['accCode'] ?? '') . ' - ' . ($pRow['accName'] ?? ''))
                    : ('#' . $parentId);
            } elseif ($eligibleById->has($parentId)) {
                $scope = collect([$eligibleById->get($parentId)]);
                $one = $eligibleById->get($parentId);
                $parentLabel = $one['accCode'] . ' - ' . $one['accName'];
            } else {
                return [
                    'rows' => [], 'totals' => [],
                    'meta' => ['message' => 'لا توجد حسابات تفصيلية قابلة للحركة تحت هذا الحساب'],
                ];
            }
        }

        // ── 3) تطبيع من/إلى ──
        $fromRaw = trim((string) ($filters['account_from'] ?? ''));
        $toRaw = trim((string) ($filters['account_to'] ?? ''));
        $swapped = false;

        if ($fromRaw !== '' && $toRaw === '') {
            $toRaw = $fromRaw;                       // من وحدها = حساب واحد
        } elseif ($fromRaw === '' && $toRaw !== '') {
            $fromRaw = $toRaw;                       // تطبيع صامت + سجل
            Log::debug('[Reports] account_to بدون account_from — طُبّع', [
                'account_to' => $toRaw, 'parent' => $parentRaw,
            ]);
        }

        if ($fromRaw !== '' && $toRaw !== '') {
            $fromAcc = $eligibleById->get((int) $fromRaw);
            $toAcc = $eligibleById->get((int) $toRaw);

            if (!$fromAcc || !$toAcc) {
                return [
                    'rows' => [], 'totals' => [],
                    'meta' => ['message' => 'الحساب المحدد في النطاق غير صالح'],
                ];
            }

            // المقارنة بكود الحساب النصي كما هو — لا بتحويله إلى int.
            // بعض أكواد العملاء نصية مثل "C9xx"، وتحويلها إلى int يعطي 0
            // فتصبح كل الأكواد متساوية ويختلط كشف الحساب بعملاء آخرين.
            $fromCode = (string) ($fromAcc['accCode'] ?? '');
            $toCode   = (string) ($toAcc['accCode'] ?? '');

            if ($this->compareCodes($fromCode, $toCode) > 0) {
                [$fromAcc, $toAcc] = [$toAcc, $fromAcc];
                [$fromCode, $toCode] = [$toCode, $fromCode];
                $swapped = true;
            }

            $scope = $scope->filter(function ($a) use ($fromCode, $toCode) {
                $code = (string) ($a['accCode'] ?? '');

                return $this->compareCodes($code, $fromCode) >= 0
                    && $this->compareCodes($code, $toCode) <= 0;
            });

            $scope = $this->sortByCode($scope);

            if ($scope->isEmpty()) {
                return [
                    'rows' => [], 'totals' => [],
                    'meta' => ['message' => 'النطاق المحدد لا يقع تحت الحساب الرئيسي المختار'],
                ];
            }
        }

        $accountIds = $scope->pluck('accountID')->all();
        $isSingle = count($accountIds) === 1;

        $query = JournalEntryLine::query()
            ->join('journal_entries as je', 'je.entryID', '=', 'journal_entry_lines.entryID')
            ->whereIn('journal_entry_lines.accountID', $accountIds)
            ->select([
                'journal_entry_lines.accountID',
                'je.entryID',
                'je.entryNo',
                'je.entryDate',
                'je.docType',
                'je.docNumber',
                'je.description2',
                'journal_entry_lines.localDebit',
                'journal_entry_lines.localCredit',
                'journal_entry_lines.coinsID as line_coin_id',
            ])->leftJoin('coins as line_coin', 'line_coin.coinsID', '=', 'journal_entry_lines.coinsID')
              ->addSelect('line_coin.coinsCode as line_coin_code');

        // ── رصيد أول المدة: مجموع الحركة قبل بداية الفترة ──
        $openingDebit = 0.0;
        $openingCredit = 0.0;

        if (!empty($filters['date_from'])) {
            $query->where('je.entryDate', '>=', $filters['date_from']);
        }

        if (!empty($filters['date_to'])) {
            $query->where('je.entryDate', '<=', $filters['date_to']);
        }

        // صمام الصفوف: عدّاد خفيف قبل الجلب (رفض كامل — لا قصّ للأرصدة)
        $lineCount = (clone $query)->toBase()->cloneWithout(['columns'])->count();

        if ($lineCount > $maxRows) {
            return [
                'rows' => [], 'totals' => [],
                'meta' => [
                    'message' => "النطاق واسع جداً ({$lineCount} صف) — حدّد نطاقاً أضيق أو فترة زمنية",
                    'accounts_count' => count($accountIds),
                ],
            ];
        }

        // افتتاحيات مجمّعة لكل حساب (استعلام واحد GROUP BY)
        $openings = [];

        if (!empty($filters['date_from'])) {
            $openRows = JournalEntryLine::query()
                ->join('journal_entries as je', 'je.entryID', '=', 'journal_entry_lines.entryID')
                ->whereIn('journal_entry_lines.accountID', $accountIds)
                ->where('je.entryDate', '<', $filters['date_from'])
                ->toBase()
                ->select('journal_entry_lines.accountID')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localDebit), 0) as d')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localCredit), 0) as c')
                ->groupBy('journal_entry_lines.accountID')
                ->get();

            foreach ($openRows as $o) {
                $openings[(int) $o->accountID] = [
                    'd' => (float) $o->d,
                    'c' => (float) $o->c,
                ];
            }
        }

        $lines = $query
            ->orderBy('journal_entry_lines.accountID')
            ->orderBy('je.entryDate')
            ->orderBy('je.entryID')
            ->orderBy('journal_entry_lines.entryLineID')
            ->get()
            ->groupBy('accountID');

        // صمام الزمن
        $elapsed = microtime(true) - $startedAt;

        if ($elapsed > $maxSeconds) {
            Log::warning('[Reports] تجاوز زمن كشف الحساب الحد', [
                'seconds' => round($elapsed, 3),
                'accounts' => count($accountIds),
                'lines' => $lineCount,
            ]);

            return [
                'rows' => [], 'totals' => [],
                'meta' => [
                    'message' => 'استغرق تنفيذ التقرير وقتاً طويلاً (' . round($elapsed, 1) . ' ث) — حدّد نطاقاً أضيق أو فترة زمنية',
                    'accounts_count' => count($accountIds),
                ],
            ];
        }

        // ── 5) بناء الصفوف: رصيد يُصفَّر لكل حساب ──
        $rows = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $dateFrom = $filters['date_from'] ?? null;

        foreach ($scope as $acc) {
            $accId = (int) $acc['accountID'];
            $isDebitNature = ((int) $acc['nature']) !== 1;
            $accLabel = $acc['accCode'] . ' - ' . $acc['accName'];

            $openD = (float) ($openings[$accId]['d'] ?? 0);
            $openC = (float) ($openings[$accId]['c'] ?? 0);
            $balance = $isDebitNature ? $openD - $openC : $openC - $openD;

            if ($openD > 0 || $openC > 0) {
                $rows[] = [
                    'id' => 0,
                    'account' => $accLabel,
                    'date' => $dateFrom ?? '',
                    'doc_type' => 'opening',
                    'doc_number' => '',
                    'entry_no' => '',
                    'description' => $isSingle ? '' : $accLabel,
                    'currency' => '',
                    'debit' => $openD,
                    'credit' => $openC,
                    'balance' => round($balance, 2),
                    '_account_id' => $accId,
                ];
                $totalDebit += $openD;
                $totalCredit += $openC;
            }

            $accDebit = $openD;
            $accCredit = $openC;

            foreach (($lines->get($accId) ?? collect()) as $line) {
                $debit = (float) $line->localDebit;
                $credit = (float) $line->localCredit;
                $accDebit += $debit;
                $accCredit += $credit;
                $totalDebit += $debit;
                $totalCredit += $credit;

                $balance = $isDebitNature
                    ? $balance + $debit - $credit
                    : $balance + $credit - $debit;

                $rows[] = [
                    'id' => (int) $line->entryID,
                    'account' => $accLabel,
                    'date' => $line->entryDate ? Carbon::parse($line->entryDate)->format('Y-m-d') : '',
                    'doc_type' => $line->docType ?? '',
                    'doc_number' => $line->docNumber ?? '',
                    'entry_no' => $line->entryNo ?? '',
                    'description' => $line->description2 ?? '',
                    'currency' => $line->line_coin_code ?? '',
                    'debit' => $debit,
                    'credit' => $credit,
                    'balance' => round($balance, 2),
                    '_account_id' => $accId,
                ];
            }

            // صف إقفال لكل حساب في الوضع المتعدد فقط
            // A+E: الأرقام تبقى تراكمية (حجم التعامل)، والنص يوضّح أنه رصيد ختامي
            if (!$isSingle && ($accDebit > 0 || $accCredit > 0 || ($lines->get($accId) ?? collect())->isNotEmpty())) {
                $rows[] = [
                    'id' => -1,
                    'account' => $accLabel,
                    'date' => '',
                    'doc_type' => 'closing',
                    'doc_number' => '',
                    'entry_no' => '',
                    'description' => 'رصيد ختامي',
                    'currency' => '',
                    'debit' => round($accDebit, 2),
                    'credit' => round($accCredit, 2),
                    'balance' => round($balance, 2),
                    '_account_id' => $accId,
                ];
            }
        }

        // ── 6) الأعمدة: عمود الحساب يظهر في المتعدد فقط ──
        $columns = $this->columns();
        $meta = [
            'parent' => $parentLabel,
            'accounts_count' => count($accountIds),
            'swapped' => $swapped,
        ];

        $rowsByAcc = collect($rows)->groupBy('_account_id');
        $meta['accounts'] = [];
        foreach ($scope as $acc) {
            $accId = (int) $acc['accountID'];
            $accRows = $rowsByAcc->get($accId, collect());
            if ($accRows->isEmpty()) continue;
            $lastRow = $accRows->last();
            $meta['accounts'][] = [
                'id'         => $accId,
                'code'       => $acc['accCode'],
                'name'       => $acc['accName'],
                'nature'     => (int) $acc['nature'],
                'closing'    => round($lastRow['balance'] ?? 0, 2),
                'rows_count' => $accRows->count(),
            ];
        }

        if (!$isSingle) {
            array_unshift($columns, ['key' => 'account', 'label' => 'الحساب', 'type' => 'text']);
            $meta['columns'] = $columns;
            $totals = ['debit' => round($totalDebit, 2), 'credit' => round($totalCredit, 2)];
        } else {
            $only = $scope->first();
            $isDebit = ((int) $only['nature']) !== 1;
            $totals = [
                'debit' => round($totalDebit, 2),
                'credit' => round($totalCredit, 2),
                'balance' => round($isDebit ? $totalDebit - $totalCredit : $totalCredit - $totalDebit, 2),
            ];
            $meta['account'] = ['code' => $only['accCode'], 'name' => $only['accName']];
        }

        return ['rows' => $rows, 'totals' => $totals, 'meta' => $meta];
    }
}