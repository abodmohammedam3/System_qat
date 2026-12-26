<?php

namespace App\Services;

use App\Models\Accounting\CharAccount;
use App\Services\Accounting\PeriodClosingService;
use App\Models\Accounting\Coin;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalEntryLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JournalEntryService
{
    /* أقصى فرق محلي (قرش واحد) يُقبل كفرق تقريب بين المبلغ المحلي
       والمبلغ الأجنبي × سعر الصرف، أو بين جانبي القيد. */
    private const LOCAL_ROUNDING_TOLERANCE = 0.01;

    /* سماحية مقارنة سعر الصرف (العمود decimal(18,6)). */
    private const EXCHANGE_RATE_TOLERANCE = 0.000001;

    // =========================================================
    // CREATE
    // =========================================================

    public static function create(array $options): ?int
    {
        // 0) قفل الفترات (المرحلة 5): لا قيد بتاريخ داخل فترة مقفلة
        self::assertEntryDateOpen((string) ($options['entryDate'] ?? now()->toDateString()));

        // 1) التحقق على المبالغ كما وصلت (قبل التقريب): الحسابات وصلاحيتها
        //    للترحيل، العملة، سعر الصرف، واتساق الأجنبي مع المحلي.
        $rawLines = $options['lines'] ?? [];

        if (! self::validateLines($rawLines)) {
            return null;
        }

        // 2) تقريب موحّد إلى منزلتين (مطابقة لأعمدة القيد decimal(18,2)) مع
        //    تسوية فرق القرش المحلي فقط دون المساس بالمبلغ الأجنبي.
        $lines = self::normalizeLines($rawLines);
        $options['lines'] = $lines;

        // 3) بعد التقريب: لا سطر صفري، والمحلي متوازن تماماً.
        if (! self::validateBalancedLines($lines)) {
            return null;
        }

        try {
            return self::runInTransaction(
                fn () => self::createWithinTransaction($options)
            );
        } catch (\Throwable $e) {
            Log::error(
                'Journal entry creation failed.',
                [
                    'docType'   => $options['docType'] ?? null,
                    'docNumber' => $options['docNumber'] ?? null,
                    'error'     => $e->getMessage(),
                ]
            );

            return null;
        }
    }

    private static function createWithinTransaction(array $options): int
    {
        $entryNo     = self::generateNextEntryNumber();
        $lines       = $options['lines'];
        $totalAmount = self::calculateTotalDebit($lines);

        $entry = JournalEntry::create([
            'entryNo'      => $entryNo,
            'entryDate'    => $options['entryDate'] ?? now()->toDateString(),
            'docType'      => $options['docType'] ?? null,
            'docNumber'    => $options['docNumber'] ?? null,
            // العمود NOT NULL — بيان فارغ أفضل من فشل القيد كاملاً.
            'description2' => $options['description'] ?? '',
            'totalAmount'  => $totalAmount,
            'createdAt'    => now(),
        ]);

        self::insertLines((int) $entry->entryID, $lines);
        self::scheduleBalanceRecalculation(self::getAccountIdsFromLines($lines));

        return (int) $entry->entryID;
    }

    // =========================================================
    // UPDATE
    // =========================================================

    public static function updateEntry(int $entryID, array $options): bool
    {
        if ($entryID <= 0) {
            return false;
        }

        // 0) قفل الفترات: يُفحص تاريخ القيد الحالي والتاريخ الجديد
        $currentDate = JournalEntry::query()->where('entryID', $entryID)->value('entryDate');
        if ($currentDate !== null) {
            self::assertEntryDateOpen((string) $currentDate);
        }
        if (isset($options['entryDate'])) {
            self::assertEntryDateOpen((string) $options['entryDate']);
        }

        $rawLines = $options['lines'] ?? [];

        if (! self::validateLines($rawLines)) {
            return false;
        }

        $lines = self::normalizeLines($rawLines);
        $options['lines'] = $lines;

        if (! self::validateBalancedLines($lines)) {
            return false;
        }

        try {
            return self::runInTransaction(
                fn () => self::updateWithinTransaction($entryID, $options)
            );
        } catch (\Throwable $e) {
            Log::error(
                'Journal entry update failed.',
                [
                    'entryID' => $entryID,
                    'error'   => $e->getMessage(),
                ]
            );

            return false;
        }
    }

    private static function updateWithinTransaction(int $entryID, array $options): bool
    {
        $entry = JournalEntry::query()
            ->where('entryID', $entryID)
            ->lockForUpdate()
            ->first();

        if (! $entry) {
            return false;
        }

        $oldAccountIDs = JournalEntryLine::query()
            ->where('entryID', $entryID)
            ->pluck('accountID')
            ->all();

        $lines       = $options['lines'];
        $totalAmount = self::calculateTotalDebit($lines);

        $entry->update([
            'entryDate'    => $options['entryDate'] ?? $entry->entryDate,
            'description2' => $options['description'] ?? $entry->description2,
            'totalAmount'  => $totalAmount,
        ]);

        JournalEntryLine::query()
            ->where('entryID', $entryID)
            ->delete();

        self::insertLines($entryID, $lines);

        $affectedAccountIDs = self::normalizeAccountIds(
            array_merge($oldAccountIDs, self::getAccountIdsFromLines($lines))
        );

        self::scheduleBalanceRecalculation($affectedAccountIDs);

        return true;
    }

    // =========================================================
    // DELETE BY ENTRY ID
    // =========================================================

    public static function delete(int $entryID): bool
    {
        if ($entryID <= 0) {
            return true;
        }

        // 0) قفل الفترات: لا حذف قيد داخل فترة مقفلة
        $entryDate = JournalEntry::query()->where('entryID', $entryID)->value('entryDate');
        if ($entryDate !== null) {
            self::assertEntryDateOpen((string) $entryDate);
        }

        try {
            return self::runInTransaction(
                fn () => self::deleteWithinTransaction($entryID)
            );
        } catch (\Throwable $e) {
            Log::error(
                'Journal entry deletion failed.',
                [
                    'entryID' => $entryID,
                    'error'   => $e->getMessage(),
                ]
            );

            return false;
        }
    }

    private static function deleteWithinTransaction(int $entryID): bool
    {
        $entry = JournalEntry::query()
            ->where('entryID', $entryID)
            ->lockForUpdate()
            ->first();

        if (! $entry) {
            return true;
        }

        $affectedAccountIDs = JournalEntryLine::query()
            ->where('entryID', $entryID)
            ->pluck('accountID')
            ->all();

        JournalEntryLine::query()
            ->where('entryID', $entryID)
            ->delete();

        $entry->delete();

        self::scheduleBalanceRecalculation(self::normalizeAccountIds($affectedAccountIDs));

        return true;
    }

    // =========================================================
    // DELETE BY DOCUMENT NUMBER
    // =========================================================

    /**
     * @param array<int, string> $docTypes
     */
    public static function deleteByDocNumber(string $docNumber, array $docTypes = []): bool
    {
        if ($docNumber === '') {
            return true;
        }

        // 0) قفل الفترات: لا حذف قيود داخل فترة مقفلة
        $datesQuery = JournalEntry::query()->where('docNumber', $docNumber);
        if (! empty($docTypes)) {
            $datesQuery->whereIn('docType', $docTypes);
        }
        foreach ($datesQuery->pluck('entryDate') as $date) {
            if ($date !== null) {
                self::assertEntryDateOpen((string) $date);
            }
        }

        try {
            return self::runInTransaction(
                fn () => self::deleteByDocNumberWithinTransaction($docNumber, $docTypes)
            );
        } catch (\Throwable $e) {
            Log::error(
                'Journal entries deletion by document number failed.',
                [
                    'docNumber' => $docNumber,
                    'docTypes'  => $docTypes,
                    'error'     => $e->getMessage(),
                ]
            );

            return false;
        }
    }

    private static function deleteByDocNumberWithinTransaction(string $docNumber, array $docTypes = []): bool
    {
        $docNumberQuery = JournalEntry::query()
            ->where('docNumber', $docNumber);

        if (! empty($docTypes)) {
            $docNumberQuery->whereIn('docType', $docTypes);
        }

        $entryIDs = (clone $docNumberQuery)
            ->lockForUpdate()
            ->pluck('entryID')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if (empty($entryIDs)) {
            return true;
        }

        $affectedAccountIDs = JournalEntryLine::query()
            ->whereIn('entryID', $entryIDs)
            ->pluck('accountID')
            ->all();

        JournalEntryLine::query()
            ->whereIn('entryID', $entryIDs)
            ->delete();

        JournalEntry::query()
            ->whereIn('entryID', $entryIDs)
            ->delete();

        self::scheduleBalanceRecalculation(self::normalizeAccountIds($affectedAccountIDs));

        return true;
    }

    // =========================================================
    // VALIDATION
    // =========================================================

    /**
     * التحقق المركزي من أسطر القيد على المبالغ كما وصلت (دقة 6 منازل).
     *
     * الاتجاه المعتمد في النظام: المحلي = الأجنبي × سعر الصرف.
     * الأسطر بلا عملة (coinsID = null) هي أسطر محلية فقط ولا يُطبَّق عليها
     * شرط الاتساق (توافقاً مع القيود القديمة والأرصدة الافتتاحية).
     */
    private static function validateLines(array $lines): bool
    {
        if (empty($lines)) {
            return self::reject('قيد بلا أسطر.');
        }

        $accountIDs = [];
        $coinIDs    = [];

        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                return self::reject('سطر قيد غير صالح.', ['line' => $index]);
            }

            $accountID = (int) ($line['accountID'] ?? 0);

            if ($accountID <= 0) {
                return self::reject('سطر بلا حساب.', ['line' => $index]);
            }

            $debit       = (float) ($line['debit'] ?? 0);
            $credit      = (float) ($line['credit'] ?? 0);
            $localDebit  = (float) ($line['localDebit'] ?? 0);
            $localCredit = (float) ($line['localCredit'] ?? 0);

            if ($debit < 0 || $credit < 0 || $localDebit < 0 || $localCredit < 0) {
                return self::reject('مبلغ سالب في سطر القيد.', ['line' => $index, 'accountID' => $accountID]);
            }

            if ($debit === 0.0 && $credit === 0.0 && $localDebit === 0.0 && $localCredit === 0.0) {
                return self::reject('سطر قيد بلا مبلغ.', ['line' => $index, 'accountID' => $accountID]);
            }

            if (($debit > 0 && $credit > 0) || ($localDebit > 0 && $localCredit > 0)) {
                return self::reject('سطر يجمع مديناً ودائناً معاً.', ['line' => $index, 'accountID' => $accountID]);
            }

            if (($debit > 0 && $localCredit > 0) || ($credit > 0 && $localDebit > 0)) {
                return self::reject('اتجاه السطر غير متسق بين الأجنبي والمحلي.', ['line' => $index, 'accountID' => $accountID]);
            }

            $rate = (float) ($line['exchangRate'] ?? 1);

            if (! is_finite($rate) || $rate <= 0) {
                return self::reject('سعر صرف غير صالح.', ['line' => $index, 'accountID' => $accountID, 'exchangRate' => $rate]);
            }

            $coinID = $line['coinsID'] ?? null;

            if ($coinID !== null && $coinID !== '') {
                $coinIDs[(int) $coinID] = true;

                if ($debit > 0 && round(abs($localDebit - ($debit * $rate)), 6) > self::LOCAL_ROUNDING_TOLERANCE) {
                    return self::reject(
                        'المبلغ المحلي لا يطابق المبلغ الأجنبي × سعر الصرف.',
                        ['line' => $index, 'accountID' => $accountID, 'debit' => $debit, 'localDebit' => $localDebit, 'exchangRate' => $rate]
                    );
                }

                if ($credit > 0 && round(abs($localCredit - ($credit * $rate)), 6) > self::LOCAL_ROUNDING_TOLERANCE) {
                    return self::reject(
                        'المبلغ المحلي لا يطابق المبلغ الأجنبي × سعر الصرف.',
                        ['line' => $index, 'accountID' => $accountID, 'credit' => $credit, 'localCredit' => $localCredit, 'exchangRate' => $rate]
                    );
                }
            }

            $accountIDs[$accountID] = true;
        }

        // ---- الحسابات: موجودة، نشطة، وليست حساباً تجميعياً ----
        $accountIDs = array_keys($accountIDs);

        $accounts = CharAccount::query()
            ->whereIn('accountID', $accountIDs)
            ->get(['accountID', 'accCode', 'accName', 'IsActive', 'isPostable'])
            ->keyBy('accountID');

        $aggregatingIDs = CharAccount::query()
            ->whereIn('accParent', $accountIDs)
            ->pluck('accParent')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        foreach ($accountIDs as $accountID) {
            $account = $accounts->get($accountID);

            if (! $account) {
                return self::reject('حساب غير موجود في دليل الحسابات.', ['accountID' => $accountID]);
            }

            /* الحساب التجميعي (له أبناء) لا يُرحَّل إليه. الحسابات التفصيلية
               غير المعلَّمة isPostable=1 تبقى مقبولة توافقاً مع بيانات العملاء
               القائمة ما دامت بلا أبناء.

               ملاحظة: لا يُرفض الحساب بسبب IsActive = 0 هنا: المراقبون
               (CustomerObserver/SupplierObserver/StockObserver) يزامنون هذا
               الحقل مع is_active للسجل التجاري، وفرضه هنا يمنع ترحيل فواتير
               تعمل حالياً. فحص النشاط يبقى في سندات القبض والصرف. */
            if ((int) $account->isPostable !== 1 && in_array($accountID, $aggregatingIDs, true)) {
                return self::reject('حساب تجميعي غير قابل للترحيل.', [
                    'accountID' => $accountID,
                    'accCode'   => $account->accCode,
                    'accName'   => $account->accName,
                ]);
            }
        }

        // ---- العملات: موجودة، وسعر صرف العملة الأساسية = 1 ----
        $coinIDs = array_keys($coinIDs);

        if (! empty($coinIDs)) {
            $coins = Coin::query()
                ->whereIn('coinsID', $coinIDs)
                ->get(['coinsID', 'coinsSystem'])
                ->keyBy('coinsID');

            foreach ($lines as $index => $line) {
                $coinID = $line['coinsID'] ?? null;

                if ($coinID === null || $coinID === '') {
                    continue;
                }

                $coin = $coins->get((int) $coinID);

                if (! $coin) {
                    return self::reject('عملة غير موجودة.', ['line' => $index, 'coinsID' => (int) $coinID]);
                }

                $rate = (float) ($line['exchangRate'] ?? 1);

                if ((int) $coin->coinsSystem === 1 && abs($rate - 1.0) > self::EXCHANGE_RATE_TOLERANCE) {
                    return self::reject(
                        'سعر صرف العملة الأساسية يجب أن يساوي 1.',
                        ['line' => $index, 'coinsID' => (int) $coinID, 'exchangRate' => $rate]
                    );
                }
            }
        }

        return true;
    }

    /**
     * التحقق بعد التقريب: كل سطر له مبلغ، والمحلي متوازن تماماً.
     * أي فرق محلي أكبر من قرش واحد يُرفض ولا يُعتبر فرق تقريب.
     */
    private static function validateBalancedLines(array $lines): bool
    {
        if (empty($lines)) {
            return self::reject('قيد بلا أسطر بعد التقريب.');
        }

        $totalLocalDebit  = 0.0;
        $totalLocalCredit = 0.0;

        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                return self::reject('سطر قيد غير صالح بعد التقريب.', ['line' => $index]);
            }

            $allZero = true;

            foreach (['debit', 'credit', 'localDebit', 'localCredit'] as $field) {
                if (abs((float) ($line[$field] ?? 0)) > 0.0) {
                    $allZero = false;
                    break;
                }
            }

            if ($allZero) {
                return self::reject('سطر قيد صفري بعد التقريب.', ['line' => $index]);
            }

            $totalLocalDebit  += (float) ($line['localDebit'] ?? 0);
            $totalLocalCredit += (float) ($line['localCredit'] ?? 0);
        }

        $totalLocalDebit  = round($totalLocalDebit, 2);
        $totalLocalCredit = round($totalLocalCredit, 2);

        if ($totalLocalDebit === 0.0 && $totalLocalCredit === 0.0) {
            return self::reject('قيد بلا مبالغ محلية.');
        }

        if (round($totalLocalDebit - $totalLocalCredit, 2) !== 0.0) {
            return self::reject(
                'القيد غير متوازن بالعملة المحلية.',
                ['localDebit' => $totalLocalDebit, 'localCredit' => $totalLocalCredit]
            );
        }

        return true;
    }

    private static function reject(string $reason, array $context = []): bool
    {
        Log::warning('Journal entry validation rejected: ' . $reason, $context);

        return false;
    }

    // =========================================================
    // ROUNDING NORMALIZATION
    // =========================================================

    /**
     * تقريب كل المبالغ إلى منزلتين (مطابقة لأعمدة قاعدة البيانات) ثم
     * تسوية فرق القرش الناتج عن التقريب بتعديل أكبر سطر على الجانب الأكبر،
     * حتى يبقى القيد المخزَّن متوازناً تماماً بعد التخزين.
     */
    private static function normalizeLines(array $lines): array
    {
        if (empty($lines)) {
            return [];
        }

        $normalized = [];

        foreach ($lines as $line) {
            if (! is_array($line)) {
                return [];
            }

            $normalized[] = array_merge($line, [
                'debit'       => round((float) ($line['debit'] ?? 0), 2),
                'credit'      => round((float) ($line['credit'] ?? 0), 2),
                'localDebit'  => round((float) ($line['localDebit'] ?? 0), 2),
                'localCredit' => round((float) ($line['localCredit'] ?? 0), 2),
            ]);
        }

        return self::balanceRoundingDifference($normalized);
    }

    /**
     * الفرق المسموح به قرش محلي واحد فقط؛ يُسوّى على أكبر سطر في الجانب
     * الأكبر حتى لا يُرفض قيد صحيح بسبب تقريب سعر الصرف، ولا يُخزَّن قيد
     * غير متوازن.
     *
     * قاعدة العملات: الفرق محسوب بالعملة المحلية. لذلك لا يُعدَّل المبلغ
     * الأجنبي بنفس قيمة الفرق إلا إذا كان سعر صرف السطر = 1 (أي أن الوحدة
     * المحلية والأجنبية متساويتان). مثال: 100 USD × 530 = 53,000 YER؛ فرق
     * 0.01 YER يُطبَّق على المحلي فقط، ويبقى 100 USD كما هو لأن 0.01 YER
     * لا يساوي 0.01 USD.
     */
    private static function balanceRoundingDifference(array $lines): array
    {
        $totalDebit  = 0.0;
        $totalCredit = 0.0;

        foreach ($lines as $line) {
            $totalDebit  += (float) ($line['localDebit'] ?? 0);
            $totalCredit += (float) ($line['localCredit'] ?? 0);
        }

        $difference = round($totalDebit - $totalCredit, 2);

        if ($difference == 0.0 || abs($difference) > self::LOCAL_ROUNDING_TOLERANCE) {
            return $lines;
        }

        $localField   = $difference > 0 ? 'localDebit' : 'localCredit';
        $foreignField = $difference > 0 ? 'debit' : 'credit';
        $targetIndex  = null;
        $targetValue  = 0.0;

        foreach ($lines as $index => $line) {
            if ((float) ($line[$localField] ?? 0) > $targetValue) {
                $targetValue = (float) $line[$localField];
                $targetIndex = $index;
            }
        }

        $adjustment = abs($difference);

        if ($targetIndex === null || $targetValue + 0.000001 < $adjustment) {
            return $lines;
        }

        $target = $lines[$targetIndex];

        $originalLocalValue = (float) $target[$localField];

        $target[$localField] = round($originalLocalValue - $adjustment, 2);

        $rate         = (float) ($target['exchangRate'] ?? 1);
        $foreignValue = (float) ($target[$foreignField] ?? 0);

        if (
            abs($rate - 1.0) <= self::EXCHANGE_RATE_TOLERANCE
            && $foreignValue > 0
            && round(abs($foreignValue - $originalLocalValue), 6) <= self::LOCAL_ROUNDING_TOLERANCE
        ) {
            $target[$foreignField] = round($foreignValue - $adjustment, 2);
        }

        $lines[$targetIndex] = $target;

        return $lines;
    }

    // =========================================================
    // INSERT LINES
    // =========================================================

    private static function insertLines(int $entryID, array $lines): void
    {
        $rows = [];

        foreach ($lines as $line) {
            $rows[] = [
                'entryID'      => $entryID,
                'accountID'    => (int) $line['accountID'],
                'coinsID'      => $line['coinsID'] ?? null,
                'description2' => $line['description2'] ?? null,
                'exchangRate'  => $line['exchangRate'] ?? 1,
                'debit'        => $line['debit'] ?? 0,
                'credit'       => $line['credit'] ?? 0,
                'localDebit'   => $line['localDebit'] ?? 0,
                'localCredit'  => $line['localCredit'] ?? 0,
            ];
        }

        if (! empty($rows)) {
            JournalEntryLine::insert($rows);
        }
    }

    // =========================================================
    // ENTRY NUMBER & TOTALS
    // =========================================================

    private static function generateNextEntryNumber(): int
    {
        $lastEntryNo = JournalEntry::query()
            ->orderByDesc('entryNo')
            ->lockForUpdate()
            ->value('entryNo');

        $nextNumber = ((int) ($lastEntryNo ?? 0)) + 1;

        while (
            JournalEntry::query()
                ->where('entryNo', $nextNumber)
                ->exists()
        ) {
            $nextNumber++;
        }

        return $nextNumber;
    }

    private static function calculateTotalDebit(array $lines): float
    {
        $total = 0.0;

        foreach ($lines as $line) {
            $total += (float) ($line['localDebit'] ?? 0);
        }

        return round($total, 2);
    }

    // =========================================================
    // ACCOUNT IDS & BALANCE RECALCULATION
    // =========================================================

    private static function getAccountIdsFromLines(array $lines): array
    {
        return self::normalizeAccountIds(
            array_column($lines, 'accountID')
        );
    }

    private static function normalizeAccountIds(array $ids): array
    {
        return collect($ids)
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private static function scheduleBalanceRecalculation(array $accountIDs): void
    {
        $accountIDs = self::normalizeAccountIds($accountIDs);

        if (empty($accountIDs)) {
            return;
        }

        if (DB::transactionLevel() > 0) {
            DB::afterCommit(
                fn () => AccountBalanceService::recalculateBatch($accountIDs)
            );

            return;
        }

        AccountBalanceService::recalculateBatch($accountIDs);
    }

    // =========================================================
    // PERIOD LOCK HELPER (المرحلة 5)
    // =========================================================

    private static function assertEntryDateOpen(string $date): void
    {
        $date = substr(trim($date), 0, 10);
        if ($date === '' || $date === '0000-00-00') {
            return;
        }
        app(PeriodClosingService::class)->assertOpen($date);
    }

    private static function runInTransaction(callable $callback): mixed
    {
        if (DB::transactionLevel() > 0) {
            return $callback();
        }

        return DB::transaction($callback);
    }
}
