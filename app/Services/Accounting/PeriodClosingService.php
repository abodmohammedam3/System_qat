<?php

namespace App\Services\Accounting;

use App\Exceptions\PeriodClosedException;
use App\Models\Accounting\FiscalClosing;
use App\Models\Accounting\FiscalClosingAccount;
use App\Services\JournalEntryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * خدمة الأقفالات المحاسبية (المرحلة 5):
 *  - قفل زمني يمنع إضافة/تعديل/حذف أي قيد داخل فترة مقفلة (assertPeriodOpen).
 *  - لقطة أرصدة الحسابات لحظة الإقفال (fiscal_closing_accounts).
 *  - الإقفال السنوي: قيد إغلاق أرباح/خسائر إلى الأرباح المحتجزة + قيد افتتاحي للفترة التالية.
 *  - إعادة الفتح: تسمح بالترحيل مرة أخرى وتحذف قيود الإقفال/الافتتاح.
 *  - الأقفال لا يحذف أي بيانات تشغيلية.
 */
class PeriodClosingService
{
    public const TYPES = [
        'day'   => 'يومي',
        'week'  => 'أسبوعي',
        'month' => 'شهري',
        'year'  => 'سنوي',
    ];

    private const PL_ROOT_KEYS = ['revenues', 'cost_of_sales', 'expenses'];

    // مفاتيح حسابات الأرباح والخسائر التفصيلية (للحسابات بلا أب في شجرة الحسابات)
    private const PL_LEAF_KEYS = [
        'sales_revenue', 'service_revenue', 'sales_returns_discounts', 'sales_returns',
        'allowed_discount', 'other_revenues', 'investment_revenues', 'other_revenues_detail',
        'cost_of_goods_sold', 'cost_of_services', 'operating_expenses',
        'salaries_wages', 'rent', 'utilities', 'communications', 'transportation',
        'maintenance', 'marketing_advertising', 'administrative_expenses',
        'other_expenses', 'bank_expenses', 'other_expenses_detail',
    ];

    private const PL_DOC_TYPE     = 'fiscal_closing';
    private const OPENING_DOC_TYPE = 'fiscal_opening';

    // ══════════════════════════════════════════════════════════
    //  الحارس المركزي (يستدعيه JournalEntryService)
    // ══════════════════════════════════════════════════════════

    public function closedPeriodFor(string $date): ?FiscalClosing
    {
        $date = $this->normalizeDate($date);

        return FiscalClosing::query()
            ->where('status', 'closed')
            ->whereDate('period_start', '<=', $date)
            ->whereDate('period_end', '>=', $date)
            ->orderByDesc('period_end')
            ->first();
    }

    public function isOpen(string $date): bool
    {
        return $this->closedPeriodFor($date) === null;
    }

    public function assertOpen(string $date): void
    {
        $date = $this->normalizeDate($date);
        $closing = $this->closedPeriodFor($date);

        if ($closing) {
            throw new PeriodClosedException(
                $date,
                $closing->id,
                "لا يمكن تنفيذ العملية: التاريخ {$date} يقع داخل فترة مقفلة "
                . "({$closing->period_start->format('Y-m-d')} — {$closing->period_end->format('Y-m-d')}). "
                . 'أعد فتح الفترة أولًا.'
            );
        }
    }

    // ══════════════════════════════════════════════════════════
    //  الإقفال
    // ══════════════════════════════════════════════════════════

    /**
     * إقفال فترة. الأنواع: day/week/month/year.
     * السنوي يُنشئ قيد إقفال (أرباح/خسائر → الأرباح المحتجزة) + قيد افتتاحي لليوم التالي.
     */
    public function close(string $type, string $periodStart, string $periodEnd, ?int $userId = null, ?string $notes = null): array
    {
        if (!array_key_exists($type, self::TYPES)) {
            throw new RuntimeException('نوع الفترة غير صالح.');
        }

        $start = $this->normalizeDate($periodStart);
        $end   = $this->normalizeDate($periodEnd);

        if ($start > $end) {
            throw new RuntimeException('تاريخ بداية الفترة يجب أن يكون قبل أو يساوي تاريخ نهايتها.');
        }

        // منع تداخل الفترات المقفلة
        $overlap = FiscalClosing::query()
            ->where('status', 'closed')
            ->whereDate('period_start', '<=', $end)
            ->whereDate('period_end', '>=', $start)
            ->first();

        if ($overlap) {
            throw new RuntimeException(
                'الفترة تتقاطع مع فترة مقفلة بالفعل ('
                . $overlap->period_start->format('Y-m-d') . ' — '
                . $overlap->period_end->format('Y-m-d') . ').'
            );
        }

        return DB::transaction(function () use ($type, $start, $end, $userId, $notes) {
            $carryEntryId = null;
            $openingEntryId = null;

            // 1) قيد الإقفال السنوي (أرباح/خسائر → الأرباح المحتجزة)
            if ($type === 'year') {
                $carryEntryId = $this->createAnnualClosingEntry($start, $end);
            }

            // 2) اللقطة بعد قيد الإقفال وقبل القيد الافتتاحي
            $snapshot = $this->computeSnapshot($start, $end);

            $closing = FiscalClosing::create([
                'type'          => $type,
                'period_start'  => $start,
                'period_end'    => $end,
                'status'        => 'closed',
                'closed_by'     => $userId,
                'closed_at'     => now(),
                'carry_entry_id' => $carryEntryId,
                'notes'         => $notes,
            ]);

            $this->storeSnapshot($closing->id, $snapshot);

            // 3) القيد الافتتاحي للفترة التالية (سنوي فقط) — بعد اللقطة
            if ($type === 'year') {
                $openingEntryId = $this->createOpeningEntry($end);
                $closing->update(['opening_entry_id' => $openingEntryId]);
            }

            Log::info('[FiscalClosing] closed', [
                'id' => $closing->id, 'type' => $type,
                'start' => $start, 'end' => $end,
                'user_id' => $userId,
                'carry_entry_id' => $carryEntryId,
                'opening_entry_id' => $openingEntryId,
            ]);

            return $this->present($closing->fresh());
        });
    }

    // ══════════════════════════════════════════════════════════
    //  إعادة الفتح
    // ══════════════════════════════════════════════════════════

    public function reopen(int $closingId, ?int $userId = null, ?string $notes = null): array
    {
        $closing = FiscalClosing::find($closingId);

        if (!$closing) {
            throw new RuntimeException('فترة الإقفال غير موجودة.');
        }
        if ($closing->status !== 'closed') {
            throw new RuntimeException('هذه الفترة غير مقفلة بالفعل.');
        }

        // لا يُسمح بإعادة فتح فترة أقدم تليها فترة أحدث مقفلة
        $laterClosed = FiscalClosing::query()
            ->where('status', 'closed')
            ->where('id', '<>', $closing->id)
            ->whereDate('period_start', '>', $closing->period_end->format('Y-m-d'))
            ->first();

        if ($laterClosed) {
            throw new RuntimeException(
                'لا يمكن إعادة فتح هذه الفترة لأن هناك فترة أحدث مقفلة ('
                . $laterClosed->period_start->format('Y-m-d') . ' — '
                . $laterClosed->period_end->format('Y-m-d') . '). أعد فتح الأحدث أولًا.'
            );
        }

        return DB::transaction(function () use ($closing, $userId, $notes) {
            $closing->update([
                'status'       => 'reopened',
                'reopened_by'  => $userId,
                'reopened_at'  => now(),
                'reopen_notes' => $notes,
            ]);

            // حذف قيد الافتتاح ثم قيد الإقفال (بعد فتح الفترة أصبح مسموحًا)
            if ($closing->opening_entry_id) {
                JournalEntryService::delete((int) $closing->opening_entry_id);
            }
            if ($closing->carry_entry_id) {
                JournalEntryService::delete((int) $closing->carry_entry_id);
            }

            Log::info('[FiscalClosing] reopened', [
                'id' => $closing->id, 'user_id' => $userId, 'notes' => $notes,
            ]);

            return $this->present($closing->fresh());
        });
    }

    // ══════════════════════════════════════════════════════════
    //  قيد الإقفال السنوي والقيد الافتتاحي
    // ══════════════════════════════════════════════════════════

    private function createAnnualClosingEntry(string $start, string $end): ?int
    {
        $balances = $this->balancesThrough($end);
        $plIds = $this->plAccountIds();

        $lines = [];
        $net = 0.0; // مجموع أرصدة حسابات الأرباح والخسائر (موجب = مدين/خسارة)

        foreach ($balances as $accountId => $bal) {
            if (!isset($plIds[$accountId])) {
                continue;
            }
            $net += $bal['net'];

            if (abs($bal['net']) < 0.005) {
                continue;
            }

            // عكس الرصيد لتصفية الحساب: مدين → دائن ، دائن → مدين
            $amount = round(abs($bal['net']), 2);
            $lines[] = [
                'accountID'   => $accountId,
                'debit'       => $bal['net'] < 0 ? $amount : 0,
                'credit'      => $bal['net'] > 0 ? $amount : 0,
                'localDebit'  => $bal['net'] < 0 ? $amount : 0,
                'localCredit' => $bal['net'] > 0 ? $amount : 0,
                'exchangRate' => 1,
                'coinsID'     => null,
                'description2' => 'إقفال حساب أرباح/خسائر',
            ];
        }

        $net = round($net, 2);

        if (empty($lines) && abs($net) < 0.005) {
            return null; // لا حركة أرباح/خسائر خلال السنة
        }

        // صافي الربح (دائن) أو الخسارة (مدين) إلى الأرباح المحتجزة
        if (abs($net) >= 0.005) {
            $equityId = $this->equityTargetAccountId();
            $profit = -$net; // موجب = ربح دائن
            $lines[] = [
                'accountID'   => $equityId,
                'debit'       => $profit < 0 ? round(abs($profit), 2) : 0,
                'credit'      => $profit > 0 ? round($profit, 2) : 0,
                'localDebit'  => $profit < 0 ? round(abs($profit), 2) : 0,
                'localCredit' => $profit > 0 ? round($profit, 2) : 0,
                'exchangRate' => 1,
                'coinsID'     => null,
                'description2' => $profit >= 0 ? 'ترحيل صافي الربح إلى الأرباح المحتجزة' : 'ترحيل صافي الخسارة إلى الأرباح المحتجزة',
            ];
        }

        if (empty($lines)) {
            return null;
        }

        $entryId = JournalEntryService::create([
            'entryDate'    => $end,
            'docType'      => self::PL_DOC_TYPE,
            'docNumber'    => 'FISCAL-CLOSE-' . substr($end, 0, 4),
            'description'  => 'قيد إقفال السنة المالية ' . substr($end, 0, 4),
            'lines'        => $lines,
        ]);

        if (!$entryId) {
            throw new RuntimeException('تعذّر إنشاء قيد الإقفال السنوي — تحقق من الحسابات.');
        }

        return $entryId;
    }

    /**
     * القيد الافتتاحي للفترة التالية: يُرحّل أرصدة الميزانية (الأصول/الخصوم/حقوق الملكية)
     * إلى أول يوم بعد نهاية السنة (الأرباح/الخسائر صفرت بقيد الإقفال).
     */
    private function createOpeningEntry(string $end): ?int
    {
        $nextDate = Carbon::parse($end)->addDay()->toDateString();
        $balances = $this->balancesThrough($end);
        $plIds = $this->plAccountIds();

        $lines = [];
        $debits = 0.0;
        $credits = 0.0;

        foreach ($balances as $accountId => $bal) {
            if (isset($plIds[$accountId])) {
                continue; // حسابات الأرباح والخسائر أُقفلت
            }
            if (abs($bal['net']) < 0.005) {
                continue;
            }
            $amount = round(abs($bal['net']), 2);
            $isDebit = $bal['net'] > 0;
            $debits += $isDebit ? $amount : 0;
            $credits += $isDebit ? 0 : $amount;
            $lines[] = [
                'accountID'   => $accountId,
                'debit'       => $isDebit ? $amount : 0,
                'credit'      => $isDebit ? 0 : $amount,
                'localDebit'  => $isDebit ? $amount : 0,
                'localCredit' => $isDebit ? 0 : $amount,
                'exchangRate' => 1,
                'coinsID'     => null,
                'description2' => 'رصيد افتتاحي',
            ];
        }

        if (empty($lines)) {
            return null;
        }

        // فرق تقريب (قرش) — يضبط على سطر من الجانب الأكبر
        $diff = round($debits - $credits, 2);
        if (abs($diff) > 0.005) {
            if (abs($diff) > 0.05) {
                throw new RuntimeException('تعذّر إنشاء القيد الافتتاحي: الأرصدة غير متوازنة (فرق ' . $diff . ').');
            }
            foreach ($lines as $i => $ln) {
                if ($diff > 0 && $ln['debit'] > 0) {
                    $lines[$i]['debit'] = round($ln['debit'] - $diff, 2);
                    $lines[$i]['localDebit'] = $lines[$i]['debit'];
                    break;
                }
                if ($diff < 0 && $ln['credit'] > 0) {
                    $lines[$i]['credit'] = round($ln['credit'] + $diff, 2);
                    $lines[$i]['localCredit'] = $lines[$i]['credit'];
                    break;
                }
            }
        }

        $entryId = JournalEntryService::create([
            'entryDate'   => $nextDate,
            'docType'     => self::OPENING_DOC_TYPE,
            'docNumber'   => 'FISCAL-OPEN-' . substr($nextDate, 0, 4),
            'description' => 'قيد افتتاحي للسنة المالية ' . substr($nextDate, 0, 4),
            'lines'       => $lines,
        ]);

        if (!$entryId) {
            throw new RuntimeException('تعذّر إنشاء القيد الافتتاحي للسنة التالية.');
        }

        return $entryId;
    }

    // ══════════════════════════════════════════════════════════
    //  اللقطة والأرصدة
    // ══════════════════════════════════════════════════════════

    /** أرصدة الحسابات التراكمية حتى تاريخ معين: accountID => ['d','c','net'] */
    public function balancesThrough(string $date): array
    {
        $date = $this->normalizeDate($date);

        $rows = DB::table('journal_entry_lines as l')
            ->join('journal_entries as je', 'je.entryID', '=', 'l.entryID')
            ->whereDate('je.entryDate', '<=', $date)
            ->groupBy('l.accountID')
            ->selectRaw('l.accountID as accountID')
            ->selectRaw('COALESCE(SUM(l.localDebit), 0) as d')
            ->selectRaw('COALESCE(SUM(l.localCredit), 0) as c')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $d = (float) $r->d;
            $c = (float) $r->c;
            $out[(int) $r->accountID] = ['d' => round($d, 2), 'c' => round($c, 2), 'net' => round($d - $c, 2)];
        }
        return $out;
    }

    /** حساب الأرباح والخسائر المنتمي لأحد الجذور (revenues/cost_of_sales/expenses) */
    public function plAccountIds(): array
    {
        $accounts = DB::table('characcount')
            ->get(['accountID', 'accParent', 'system_key'])
            ->keyBy('accountID');

        $roots = [];
        foreach ($accounts as $acc) {
            if (in_array((string) $acc->system_key, self::PL_ROOT_KEYS, true)) {
                $roots[(int) $acc->accountID] = true;
            }
        }

        $isPl = [];
        foreach ($accounts as $acc) {
            $id = (int) $acc->accountID;
            $cur = $acc;
            $depth = 0;
            while ($cur && $depth++ < 30) {
                $curId = (int) $cur->accountID;
                if (isset($roots[$curId]) || in_array((string) $cur->system_key, self::PL_LEAF_KEYS, true)) {
                    $isPl[$id] = true;
                    break;
                }
                $parentId = $cur->accParent !== null ? (int) $cur->accParent : null;
                $cur = $parentId ? $accounts->get($parentId) : null;
            }
        }

        return $isPl;
    }

    public function equityTargetAccountId(): int
    {
        foreach (['retained_earnings', 'net_profit_loss', 'capital'] as $key) {
            $id = DB::table('characcount')->where('system_key', $key)->value('accountID');
            if ($id) {
                return (int) $id;
            }
        }
        throw new RuntimeException('لم يُعثر على حساب الأرباح المحتجزة/رأس المال في دليل الحسابات.');
    }

    /** حساب اللقطة: accountID => [period_d, period_c, total_d, total_c, closing_balance] */
    private function computeSnapshot(string $start, string $end): array
    {
        $rows = DB::table('journal_entry_lines as l')
            ->join('journal_entries as je', 'je.entryID', '=', 'l.entryID')
            ->whereDate('je.entryDate', '<=', $end)
            ->groupBy('l.accountID')
            ->selectRaw('l.accountID as accountID')
            ->selectRaw('COALESCE(SUM(l.localDebit), 0) as total_d')
            ->selectRaw('COALESCE(SUM(l.localCredit), 0) as total_c')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN je.entryDate >= ? AND je.entryDate <= ? THEN l.localDebit ELSE 0 END), 0) as period_d",
                [$start, $end]
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN je.entryDate >= ? AND je.entryDate <= ? THEN l.localCredit ELSE 0 END), 0) as period_c",
                [$start, $end]
            )
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $td = round((float) $r->total_d, 2);
            $tc = round((float) $r->total_c, 2);
            $pd = round((float) $r->period_d, 2);
            $pc = round((float) $r->period_c, 2);
            if (abs($td) < 0.005 && abs($tc) < 0.005) {
                continue;
            }
            $out[(int) $r->accountID] = [
                'period_d' => $pd,
                'period_c' => $pc,
                'total_d'  => $td,
                'total_c'  => $tc,
                'closing'  => round($td - $tc, 2),
            ];
        }
        return $out;
    }

    private function storeSnapshot(int $closingId, array $snapshot): void
    {
        $now = now();
        $rows = [];
        foreach ($snapshot as $accountId => $s) {
            $rows[] = [
                'closing_id'      => $closingId,
                'account_id'      => $accountId,
                'period_debit'    => $s['period_d'],
                'period_credit'   => $s['period_c'],
                'total_debit'     => $s['total_d'],
                'total_credit'    => $s['total_c'],
                'closing_balance' => $s['closing'],
                'created_at'      => $now,
                'updated_at'      => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            FiscalClosingAccount::insert($chunk);
        }
    }

    // ══════════════════════════════════════════════════════════
    //  ربط التقارير باللقطات
    // ══════════════════════════════════════════════════════════

    /**
     * أحدث لقطة إقفال قبل تاريخ بداية التقرير.
     * تُعيد: closing_id, period_end, balances (accountID => d/c/net التراكمي حتى نهاية الفترة).
     * التقرير يبدأ من هذه اللقطة + الحركة بعدها، فلا يمسح كل التاريخ.
     */
    public function reportBoundary(string $dateFrom): ?array
    {
        $dateFrom = $this->normalizeDate($dateFrom);

        $closing = FiscalClosing::query()
            ->where('status', 'closed')
            ->whereDate('period_end', '<', $dateFrom)
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->first();

        if (!$closing) {
            return null;
        }

        $balances = [];
        foreach ($closing->accounts()->get() as $row) {
            $net = round((float) $row->closing_balance, 2);
            $balances[(int) $row->account_id] = [
                'd'   => max(0.0, $net),
                'c'   => max(0.0, -$net),
                'net' => $net,
            ];
        }

        return [
            'closing_id' => (int) $closing->id,
            'period_end' => $closing->period_end->format('Y-m-d'),
            'date_from'  => $dateFrom,
            'balances'   => $balances,
        ];
    }

    // ══════════════════════════════════════════════════════════
    //  العرض والقوائم
    // ══════════════════════════════════════════════════════════

    public function list(): array
    {
        return FiscalClosing::query()
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn ($c) => $this->present($c))
            ->all();
    }

    public function present(FiscalClosing $c): array
    {
        return [
            'id'               => (int) $c->id,
            'type'             => $c->type,
            'type_label'       => self::TYPES[$c->type] ?? $c->type,
            'period_start'     => $c->period_start?->format('Y-m-d'),
            'period_end'       => $c->period_end?->format('Y-m-d'),
            'status'           => $c->status,
            'status_label'     => $c->status === 'closed' ? 'مقفلة' : 'معاد فتحها',
            'closed_by'        => $c->closed_by,
            'closed_at'        => $c->closed_at?->format('Y-m-d H:i'),
            'reopened_by'      => $c->reopened_by,
            'reopened_at'      => $c->reopened_at?->format('Y-m-d H:i'),
            'carry_entry_id'   => $c->carry_entry_id,
            'opening_entry_id' => $c->opening_entry_id,
            'notes'            => $c->notes,
            'reopen_notes'     => $c->reopen_notes,
        ];
    }

    private function normalizeDate(string $date): string
    {
        $trimmed = trim($date);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            $parsed = Carbon::parse($trimmed);
            return $parsed->toDateString();
        }
        // التحقق من صلاحية التاريخ الميلادي
        $dt = Carbon::createFromFormat('Y-m-d', $trimmed);
        if (!$dt || $dt->toDateString() !== $trimmed) {
            throw new RuntimeException('تاريخ غير صالح: ' . $date);
        }
        return $trimmed;
    }
}
