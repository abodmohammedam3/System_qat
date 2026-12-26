<?php

namespace App\Reports\Accounting;

use App\Models\Accounting\Coin;
use App\Models\Accounting\JournalEntryLine;
use App\Reports\Contracts\Report;
use App\Services\ChartAccountScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * حركات العمليات (كشف حساب متعدد الحسابات).
 *
 * حركة الحسابات زمنياً مع رصيد أول المدة والرصيد التراكمي.
 * الرصيد يُحسب حسب طبيعة الحساب (nature): مدينة أو دائنة.
 *
 * العملات:
 *  - الافتراضي: كل حركة تُعرض بعملتها الأصلية المحفوظة على القيد.
 *  - فلتر "العملة": يحصر الحركات بعملة محددة.
 *  - فلتر "العملة الموحدة":
 *      عملة النظام → استخدام localDebit/localCredit المحفوظين بسعر الصرف
 *      التاريخي وقت الترحيل.
 *      عملة أجنبية → تُرفض إذا وُجدت حركات بعملة أخرى لعدم توفر سعر صرف
 *      تاريخي لها (لا تخمين ولا استخدام سعر حالي).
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
                'key'   => 'account_to',
                'label'  => 'إلى حساب',
                'type'   => 'account',
                'mode'   => 'child',
                'source' => 'accounts',
                'col'    => 'col-md-4',
            ],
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
                'key'   => 'currency_id',
                'label' => 'العملة',
                'type'  => 'select',
                'source' => 'coins',
                'col'   => 'col-md-3',
            ],
            [
                'key'   => 'report_currency',
                'label' => 'العملة الموحدة',
                'type'  => 'select',
                'source' => 'coins',
                'placeholder' => 'عملة كل مستند',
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

    /**
     * التحقق من قيمة فلتر عملة (اختياري) وإرجاع المعرّف أو null.
     */
    private function parseCurrencyId($raw, string $label): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $value = trim((string) $raw);

        if ($value === '') {
            return null;
        }

        if (! ctype_digit($value) || (int) $value <= 0) {
            throw new InvalidArgumentException("قيمة فلتر {$label} غير صالحة");
        }

        if (! Coin::query()->where('coinsID', (int) $value)->exists()) {
            throw new InvalidArgumentException("العملة المحددة في {$label} غير موجودة");
        }

        return (int) $value;
    }

    public function run(array $filters): array
    {
        $startedAt = microtime(true);
        $maxRows = (int) config('reports.statement_max_rows', 20000);
        $maxSeconds = (float) config('reports.statement_max_seconds', 5);

        // ── 0) التحقق من فلاتر العملات على الخادم ──
        $currencyFilterId = $this->parseCurrencyId($filters['currency_id'] ?? null, 'العملة');
        $reportCurrencyId = $this->parseCurrencyId($filters['report_currency'] ?? null, 'العملة الموحدة');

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

        $coins = Coin::query()->get()->keyBy('coinsID');
        $systemCoin = $coins->first(fn ($c) => (int) $c->coinsSystem === 1);
        $systemCode = $systemCoin->coinsCode ?? '';
        $filterCoin = $currencyFilterId !== null ? $coins->get($currencyFilterId) : null;
        $targetCoin = $reportCurrencyId !== null ? $coins->get($reportCurrencyId) : null;
        $useSystemLocal = $targetCoin !== null && (int) $targetCoin->coinsSystem === 1;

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
                'journal_entry_lines.debit as line_debit',
                'journal_entry_lines.credit as line_credit',
                'journal_entry_lines.localDebit',
                'journal_entry_lines.localCredit',
                'journal_entry_lines.exchangRate as line_exchange_rate',
                'journal_entry_lines.coinsID as line_coin_id',
            ])->leftJoin('coins as line_coin', 'line_coin.coinsID', '=', 'journal_entry_lines.coinsID')
              ->addSelect('line_coin.coinsCode as line_coin_code');

        if ($currencyFilterId !== null) {
            $query->where('journal_entry_lines.coinsID', $currencyFilterId);
        }

        // ── رصيد أول المدة: مجموع الحركة قبل بداية الفترة ──
        $openingDebit = 0.0;
        $openingCredit = 0.0;

        // المرحلة 5: ربط بكشف الحساب بلقطة الإقفال (بلا فلتر عملة)
        $closingBoundary = null;
        if (!empty($filters['date_from']) && $currencyFilterId === null) {
            $closingBoundary = app(\App\Services\Accounting\PeriodClosingService::class)
                ->reportBoundary((string) $filters['date_from']);
        }

        if ($closingBoundary) {
            $query->where('je.entryDate', '>', $closingBoundary['period_end']);
            $query->where(function ($q) {
                $q->whereNull('je.docType')->orWhere('je.docType', '<>', 'fiscal_opening');
            });
        }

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

        if ($closingBoundary) {
            // الأساس من اللقطة التراكمية حتى نهاية الفترة المقفلة
            foreach ($accountIds as $accId) {
                $b = $closingBoundary['balances'][(int) $accId] ?? null;
                if (!$b) {
                    continue;
                }
                $d = (float) $b['d'];
                $c = (float) $b['c'];
                $openings[(int) $accId] = [
                    'd' => $d, 'c' => $c, 'od' => $d, 'oc' => $c,
                    'coin_count' => (abs($d) + abs($c) > 0.005) ? 1 : 0,
                    'single_coin_id' => null,
                ];
            }

            // + الحركة بعد نهاية الفترة المقفلة وقبل بداية الفترة
            $extraQuery = JournalEntryLine::query()
                ->join('journal_entries as je', 'je.entryID', '=', 'journal_entry_lines.entryID')
                ->whereIn('journal_entry_lines.accountID', $accountIds)
                ->where('je.entryDate', '>', $closingBoundary['period_end'])
                ->where('je.entryDate', '<', $filters['date_from'])
                ->where(function ($q) {
                    $q->whereNull('je.docType')->orWhere('je.docType', '<>', 'fiscal_opening');
                });

            foreach ($extraQuery->toBase()
                ->select('journal_entry_lines.accountID')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localDebit), 0) as d')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localCredit), 0) as c')
                ->groupBy('journal_entry_lines.accountID')
                ->get() as $o) {
                $accId = (int) $o->accountID;
                $base = $openings[$accId] ?? ['d' => 0.0, 'c' => 0.0, 'od' => 0.0, 'oc' => 0.0, 'coin_count' => 0, 'single_coin_id' => null];
                $base['d'] = round($base['d'] + (float) $o->d, 2);
                $base['c'] = round($base['c'] + (float) $o->c, 2);
                $base['od'] = round($base['od'] + (float) $o->d, 2);
                $base['oc'] = round($base['oc'] + (float) $o->c, 2);
                $base['coin_count'] = 1;
                $openings[$accId] = $base;
            }
        } elseif (!empty($filters['date_from'])) {
            $openQuery = JournalEntryLine::query()
                ->join('journal_entries as je', 'je.entryID', '=', 'journal_entry_lines.entryID')
                ->whereIn('journal_entry_lines.accountID', $accountIds)
                ->where('je.entryDate', '<', $filters['date_from']);

            if ($currencyFilterId !== null) {
                $openQuery->where('journal_entry_lines.coinsID', $currencyFilterId);
            }

            $openRows = $openQuery
                ->toBase()
                ->select('journal_entry_lines.accountID')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localDebit), 0) as d')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.localCredit), 0) as c')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as od')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.credit), 0) as oc')
                ->selectRaw('COUNT(DISTINCT journal_entry_lines.coinsID) as coin_count')
                ->selectRaw('MIN(journal_entry_lines.coinsID) as single_coin_id')
                ->groupBy('journal_entry_lines.accountID')
                ->get();

            foreach ($openRows as $o) {
                $openings[(int) $o->accountID] = [
                    'd' => (float) $o->d,
                    'c' => (float) $o->c,
                    'od' => (float) $o->od,
                    'oc' => (float) $o->oc,
                    'coin_count' => (int) $o->coin_count,
                    'single_coin_id' => $o->single_coin_id !== null ? (int) $o->single_coin_id : null,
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

        // ── منع التحويل الموحد إلى عملة أجنبية بلا سعر تاريخي ──
        if ($targetCoin !== null && ! $useSystemLocal) {
            $badLine = $lines->flatten(1)->contains(
                fn ($l) => (int) $l->line_coin_id !== (int) $targetCoin->coinsID
            );

            $badOpening = collect($openings)->contains(function ($o) use ($targetCoin) {
                if ((int) $o['coin_count'] > 1) {
                    return true;
                }

                return (int) $o['coin_count'] === 1
                    && (int) $o['single_coin_id'] !== (int) $targetCoin->coinsID;
            });

            if ($badLine || $badOpening) {
                return [
                    'rows' => [], 'totals' => [],
                    'meta' => [
                        'message' => 'لا يمكن التحويل الموحد إلى (' . ($targetCoin->coinsName ?? '') . '): سعر الصرف التاريخي لهذه العملة غير محفوظ مع الحركات. اختر عملة النظام أو اعرض كل مستند بعملته.',
                    ],
                ];
            }
        }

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
        // رصيد أول المدة لا يدخل في إجماليات المدين/الدائن (لا ازدواج مع حركات الفترة)
        $openingNetTotal = 0.0;
        $usedCurrencies = [];
        $dateFrom = $filters['date_from'] ?? null;

        foreach ($scope as $acc) {
            $accId = (int) $acc['accountID'];
            $isDebitNature = ((int) $acc['nature']) !== 1;
            $accLabel = $acc['accCode'] . ' - ' . $acc['accName'];

            $openD = (float) ($openings[$accId]['d'] ?? 0);
            $openC = (float) ($openings[$accId]['c'] ?? 0);
            $openOrigD = (float) ($openings[$accId]['od'] ?? 0);
            $openOrigC = (float) ($openings[$accId]['oc'] ?? 0);
            $openCoinsCount = (int) ($openings[$accId]['coin_count'] ?? 0);
            $openSingleCoinId = $openings[$accId]['single_coin_id'] ?? null;

            // عملة وعرض صف الافتتاح
            $dispOpenD = $openD;
            $dispOpenC = $openC;
            $openCurrencyCode = $systemCode;

            if ($targetCoin !== null) {
                if ($useSystemLocal) {
                    $dispOpenD = $openD;
                    $dispOpenC = $openC;
                    $openCurrencyCode = $targetCoin->coinsCode ?? '';
                } else {
                    $dispOpenD = $openOrigD;
                    $dispOpenC = $openOrigC;
                    $openCurrencyCode = $targetCoin->coinsCode ?? '';
                }
            } elseif ($filterCoin !== null) {
                $dispOpenD = $openOrigD;
                $dispOpenC = $openOrigC;
                $openCurrencyCode = $filterCoin->coinsCode ?? '';
            } elseif ($openCoinsCount === 1 && $openSingleCoinId !== null && $coins->has($openSingleCoinId)) {
                $dispOpenD = $openOrigD;
                $dispOpenC = $openOrigC;
                $openCurrencyCode = $coins->get($openSingleCoinId)->coinsCode ?? '';
            }

            if ($openD > 0 || $openC > 0) {
                $rows[] = [
                    'id' => 0,
                    'account' => $accLabel,
                    'date' => $dateFrom ?? '',
                    'doc_type' => 'opening',
                    'doc_number' => '',
                    'entry_no' => '',
                    'description' => $isSingle ? '' : $accLabel,
                    'currency' => $openCurrencyCode,
                    'debit' => $dispOpenD,
                    'credit' => $dispOpenC,
                    'balance' => round($isDebitNature ? $dispOpenD - $dispOpenC : $dispOpenC - $dispOpenD, 2),
                    '_account_id' => $accId,
                ];
                $openingNetTotal += $isDebitNature ? ($dispOpenD - $dispOpenC) : ($dispOpenC - $dispOpenD);

                if ($openCurrencyCode !== '') {
                    $usedCurrencies[$openCurrencyCode] = true;
                }
            }

            $accDebit = $dispOpenD;
            $accCredit = $dispOpenC;
            $balance = $isDebitNature ? $dispOpenD - $dispOpenC : $dispOpenC - $dispOpenD;

            foreach (($lines->get($accId) ?? collect()) as $line) {
                $origD = (float) $line->line_debit;
                $origC = (float) $line->line_credit;

                // توافق: صف قديم بلا مبالغ أصلية → استخدام المبلغ المحلي
                if ($origD == 0.0 && $origC == 0.0
                    && ((float) $line->localDebit != 0.0 || (float) $line->localCredit != 0.0)) {
                    $origD = (float) $line->localDebit;
                    $origC = (float) $line->localCredit;
                }

                $lineCoin = $line->line_coin_id !== null ? $coins->get((int) $line->line_coin_id) : null;
                $lineCode = $line->line_coin_code ?? ($lineCoin->coinsCode ?? $systemCode);

                if ($targetCoin !== null) {
                    if ($useSystemLocal) {
                        $debit = (float) $line->localDebit;
                        $credit = (float) $line->localCredit;
                    } else {
                        $debit = $origD;
                        $credit = $origC;
                    }
                    $currencyCode = $targetCoin->coinsCode ?? '';
                } else {
                    $debit = $origD;
                    $credit = $origC;
                    $currencyCode = $lineCode;
                }

                $accDebit += $debit;
                $accCredit += $credit;
                $totalDebit += $debit;
                $totalCredit += $credit;

                $balance = $isDebitNature
                    ? $balance + $debit - $credit
                    : $balance + $credit - $debit;

                if ($currencyCode !== '') {
                    $usedCurrencies[$currencyCode] = true;
                }

                $rows[] = [
                    'id' => (int) $line->entryID,
                    'account' => $accLabel,
                    'date' => $line->entryDate ? Carbon::parse($line->entryDate)->format('Y-m-d') : '',
                    'doc_type' => $line->docType ?? '',
                    'doc_number' => $line->docNumber ?? '',
                    'entry_no' => $line->entryNo ?? '',
                    'description' => $line->description2 ?? '',
                    'currency' => $currencyCode,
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
            'currency_filter' => $filterCoin->coinsCode ?? null,
            'report_currency' => $targetCoin->coinsCode ?? null,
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

        // لا نجمع مبالغ بعملات مختلفة في إجمالي واحد بلا تحويل
        $mixedCurrencies = $targetCoin === null && count($usedCurrencies) > 1;

        if ($mixedCurrencies) {
            $meta['currency_note'] = 'الحركات بعملات مختلفة؛ الإجماليات غير مجمّعة. اختر عملة موحدة لعرض الإجماليات.';
        }

        if (!$isSingle) {
            array_unshift($columns, ['key' => 'account', 'label' => 'الحساب', 'type' => 'text']);
            $meta['columns'] = $columns;
            $totals = $mixedCurrencies ? [] : ['debit' => round($totalDebit, 2), 'credit' => round($totalCredit, 2)];
        } else {
            $only = $scope->first();
            $isDebit = ((int) $only['nature']) !== 1;
            $movementNet = $isDebit ? $totalDebit - $totalCredit : $totalCredit - $totalDebit;
            $totals = $mixedCurrencies ? [] : [
                'debit' => round($totalDebit, 2),
                'credit' => round($totalCredit, 2),
                'balance' => round($openingNetTotal + $movementNet, 2),
            ];
            $meta['account'] = ['code' => $only['accCode'], 'name' => $only['accName']];
        }

        return ['rows' => $rows, 'totals' => $totals, 'meta' => $meta];
    }
}
