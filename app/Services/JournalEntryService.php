<?php

namespace App\Services;

use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalEntryLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JournalEntryService
{
    // =========================================================
    // CREATE
    // =========================================================

    public static function create(array $options): ?int
    {
        // تقريب موحّد إلى منزلتين قبل التحقق: أعمدة القيد decimal(18,2)،
        // فأي مقارنة بدقة أعلى قد تنجح قبل التخزين وتفشل بعده.
        $lines = self::normalizeLines($options['lines'] ?? []);
        $options['lines'] = $lines;

        if (! self::validateLines($lines)) {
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

        $lines = self::normalizeLines($options['lines'] ?? []);
        $options['lines'] = $lines;

        if (! self::validateLines($lines)) {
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

    private static function validateLines(array $lines): bool
    {
        if (empty($lines)) {
            return false;
        }

        $totalLocalDebit  = 0.0;
        $totalLocalCredit = 0.0;

        foreach ($lines as $line) {
            $accountID = (int) ($line['accountID'] ?? 0);

            if ($accountID <= 0) {
                return false;
            }

            $debit       = (float) ($line['debit'] ?? 0);
            $credit      = (float) ($line['credit'] ?? 0);
            $localDebit  = (float) ($line['localDebit'] ?? 0);
            $localCredit = (float) ($line['localCredit'] ?? 0);

            if ($debit < 0 || $credit < 0 || $localDebit < 0 || $localCredit < 0) {
                return false;
            }

            if ($debit === 0.0 && $credit === 0.0 && $localDebit === 0.0 && $localCredit === 0.0) {
                return false;
            }

            if (($debit > 0 && $credit > 0) || ($localDebit > 0 && $localCredit > 0)) {
                return false;
            }

            if (($debit > 0 && $localCredit > 0) || ($credit > 0 && $localDebit > 0)) {
                return false;
            }

            $totalLocalDebit  += $localDebit;
            $totalLocalCredit += $localCredit;
        }

        $totalLocalDebit  = round($totalLocalDebit, 2);
        $totalLocalCredit = round($totalLocalCredit, 2);

        if ($totalLocalDebit === 0.0 && $totalLocalCredit === 0.0) {
            return false;
        }

        return round($totalLocalDebit - $totalLocalCredit, 2) === 0.0;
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
     * الفرق المسموح به قرش واحد فقط؛ يُسوّى على أكبر سطر حتى لا يُرفض
     * قيد صحيح بسبب تقريب سعر الصرف، ولا يُخزَّن قيد غير متوازن.
     */
    private static function balanceRoundingDifference(array $lines): array
    {
        $totalDebit  = 0.0;
        $totalCredit = 0.0;

        foreach ($lines as $line) {
            $totalDebit  += $line['localDebit'];
            $totalCredit += $line['localCredit'];
        }

        $difference = round($totalDebit - $totalCredit, 2);

        if ($difference == 0.0 || abs($difference) > 0.01) {
            return $lines;
        }

        $localField   = $difference > 0 ? 'localDebit' : 'localCredit';
        $foreignField = $difference > 0 ? 'debit' : 'credit';
        $targetIndex  = null;
        $targetValue  = 0.0;

        foreach ($lines as $index => $line) {
            if ($line[$localField] > $targetValue) {
                $targetValue = $line[$localField];
                $targetIndex = $index;
            }
        }

        if ($targetIndex === null || $targetValue + 0.000001 < abs($difference)) {
            return $lines;
        }

        $adjustment = abs($difference);

        $lines[$targetIndex][$localField] = round($lines[$targetIndex][$localField] - $adjustment, 2);

        if (($lines[$targetIndex][$foreignField] ?? 0) > 0) {
            $lines[$targetIndex][$foreignField] = round($lines[$targetIndex][$foreignField] - $adjustment, 2);
        }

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

    private static function runInTransaction(callable $callback): mixed
    {
        if (DB::transactionLevel() > 0) {
            return $callback();
        }

        return DB::transaction($callback);
    }
}
