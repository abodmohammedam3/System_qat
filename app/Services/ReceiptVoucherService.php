<?php

namespace App\Services;

use App\Models\Accounting\Bank;
use App\Models\Accounting\Box;
use App\Models\Accounting\CharAccount;
use App\Models\Accounting\Coin;
use App\Models\Accounting\ReceiptVoucher;
use App\Models\Customer;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReceiptVoucherService
{
    /*
     * أقفال بتوقّع الانتظار بدل الرفض الفوري — انظر SalesInvoiceService.
     * LOCK_WAIT: انتظار حتى 20 ثانية قبل إعلان الازدحام.
     */
    private const CREATE_LOCK_TTL = 90;
    private const UPDATE_LOCK_TTL = 90;
    private const DELETE_LOCK_TTL = 90;
    private const POST_LOCK_TTL   = 90;
    private const LOCK_WAIT       = 20;

    private const CACHE_TTL = 3600;
    private const DESCENDANT_MAX_LEVELS = 10;
    private const LOCAL_AMOUNT_PRECISION = 2;

    // =========================================================
    // NUMBER
    // =========================================================

    public static function generateNextVoucherNumber(): string
    {
        return self::generateVoucherNumber();
    }

    private static function generateVoucherNumber(): string
    {
        $maxNumber = (int) ReceiptVoucher::query()
            ->selectRaw('MAX(CAST(voucherNumber AS UNSIGNED)) as max_num')
            ->value('max_num');

        $nextNumber = $maxNumber > 0 ? $maxNumber + 1 : 1;

        do {
            $voucherNumber = (string) $nextNumber;

            $exists = ReceiptVoucher::query()
                ->where('voucherNumber', $voucherNumber)
                ->exists();

            if ($exists) {
                $nextNumber++;
            }
        } while ($exists);

        return $voucherNumber;
    }

    // =========================================================
    // LIST & FIND
    // =========================================================

    public static function getList(string $search = ''): Collection
    {
        $query = ReceiptVoucher::query()
            ->select([
                'receiptID', 'voucherNumber', 'voucherDate',
                'creditAccountID', 'debitAccountID', 'coinsID',
                'entryID', 'amount', 'exchangeRate', 'localAmount',
                'paymentMethod', 'chequeNumber', 'notes',
                'is_posted', 'posted_at', 'posted_by',
                'created_by', 'updated_by',
            ])
            ->with([
                'creditAccount:accountID,accCode,accName',
                'debitAccount:accountID,accCode,accName',
                'currency:coinsID,coinsCode,coinsName',
                'poster:id,name',
            ])
            ->orderByDesc('receiptID');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('voucherNumber', 'like', "{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('creditAccount', function ($a) use ($search) {
                        $a->where('accName', 'like', "%{$search}%")
                            ->orWhere('accCode', 'like', "%{$search}%");
                    })
                    ->orWhereHas('debitAccount', function ($a) use ($search) {
                        $a->where('accName', 'like', "%{$search}%")
                            ->orWhere('accCode', 'like', "%{$search}%");
                    });
            });
        }

        return $query->limit(100)->get();
    }

    public static function findForShow(int $id): ?ReceiptVoucher
    {
        return ReceiptVoucher::query()
            ->select([
                'receiptID', 'voucherNumber', 'voucherDate',
                'creditAccountID', 'debitAccountID', 'coinsID',
                'entryID', 'amount', 'exchangeRate', 'localAmount',
                'paymentMethod', 'chequeNumber', 'notes',
                'is_posted', 'posted_at', 'posted_by',
                'created_by', 'updated_by',
            ])
            ->with([
                'creditAccount:accountID,accCode,accName,nature',
                'debitAccount:accountID,accCode,accName',
                'currency:coinsID,coinsCode,coinsName',
                'entry:entryID,entryNo',
                'creator:id,name',
                'updater:id,name',
                'poster:id,name',
            ])
            ->find($id);
    }

    public static function findForPrint(int $id): ?ReceiptVoucher
    {
        return self::findForShow($id);
    }

    // =========================================================
    // CURRENCIES
    // =========================================================

    public static function getCurrencies(): Collection
    {
        return Cache::remember(
            'receipt_voucher_currencies',
            self::CACHE_TTL,
            fn () => Coin::query()
                ->where('is_active', 1)
                ->orderByDesc('coinsSystem')
                ->orderBy('coinsName')
                ->get([
                    'coinsID', 'coinsName', 'coinsCode',
                    'coinsExchangeRate', 'coinsSystem',
                ])
        );
    }

    public static function getSystemCurrencyCode(): string
    {
        return (string) (
            Cache::remember(
                'receipt_voucher_system_currency_code',
                self::CACHE_TTL,
                fn () => Coin::query()
                    ->where('coinsSystem', 1)
                    ->value('coinsCode')
            ) ?? ''
        );
    }

    // =========================================================
    // CREATE — حفظ + ترحيل تلقائي
    // =========================================================

    public static function create(array $data): ReceiptVoucher
    {
        $lock = self::acquireLock(
            'receipt_voucher_create',
            self::CREATE_LOCK_TTL,
            'لا يمكن إنشاء السند حالياً. حاول بعد قليل.'
        );

        try {
            return DB::transaction(function () use ($data) {
                $userId = Auth::id();

                if ($error = self::validateCurrency($data)) {
                    throw new \RuntimeException($error);
                }

                $manualNumberProvided = ! empty($data['voucherNumber']);

                $amount = (float) ($data['amount'] ?? 0);
                $exchangeRate = (float) ($data['exchangeRate'] ?? 1);

                $payload = array_merge($data, [
                    'voucherNumber' => $manualNumberProvided
                        ? $data['voucherNumber']
                        : self::generateVoucherNumber(),
                    'voucherDate'   => $data['voucherDate'] ?? now()->toDateString(),
                    'amount'        => $amount,
                    'exchangeRate'  => $exchangeRate,
                    'localAmount'   => self::calculateLocalAmount($amount, $exchangeRate),
                    'created_by'    => $userId,
                    'updated_by'    => $userId,
                    'is_posted'     => false,
                    'posted_at'     => null,
                    'posted_by'     => null,
                ]);

                if (! $manualNumberProvided) {
                    $maxAttempts = 5;
                    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                        try {
                            $voucher = ReceiptVoucher::create($payload);
                            break;
                        } catch (QueryException $e) {
                            if ($attempt === $maxAttempts) {
                                throw $e;
                            }
                            $payload['voucherNumber'] = self::generateVoucherNumber();
                        }
                    }
                } else {
                    if (ReceiptVoucher::query()->where('voucherNumber', $payload['voucherNumber'])->exists()) {
                        throw new \RuntimeException(
                            'رقم السند مستخدم مسبقاً. حدّث الصفحة للحصول على رقم جديد.'
                        );
                    }
                    $voucher = ReceiptVoucher::create($payload);
                }

                self::postVoucherInternal($voucher, $userId);

                return self::freshVoucher($voucher);
            });
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Receipt voucher creation failed.', [
                'error' => $e->getMessage(),
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
            ]);

            throw new \RuntimeException('فشل حفظ السند. يرجى المحاولة مرة أخرى.');
        } finally {
            self::releaseLock($lock);
        }
    }

    // =========================================================
    // UPDATE — يبقى مسودة (لا يُعيد الترحيل)
    // =========================================================

    public static function update(int $id, array $data): ReceiptVoucher
    {
        self::validateId($id);

        $lock = self::acquireLock(
            'receipt_voucher_update_' . $id,
            self::UPDATE_LOCK_TTL,
            'لا يمكن تعديل السند حالياً.'
        );

        try {
            return DB::transaction(function () use ($id, $data) {
                $voucher = self::findLockedVoucher($id);

                if ($voucher->is_posted) {
                    throw new \RuntimeException(
                        'لا يمكن تعديل سند مرحّل. ألغِ الترحيل أولاً.'
                    );
                }

                if ($error = self::validateCurrency($data, $voucher)) {
                    throw new \RuntimeException($error);
                }

                unset($data['voucherNumber']);

                $amount = (float) ($data['amount'] ?? $voucher->amount);
                $exchangeRate = (float) ($data['exchangeRate'] ?? $voucher->exchangeRate ?? 1);

                $data['amount'] = $amount;
                $data['exchangeRate'] = $exchangeRate;
                $data['localAmount'] = self::calculateLocalAmount($amount, $exchangeRate);
                $data['updated_by'] = Auth::id();

                $voucher->update($data);

                return self::freshVoucher($voucher);
            });
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Receipt voucher update failed.', [
                'receiptID' => $id,
                'error'     => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);

            throw new \RuntimeException('فشل تعديل السند. يرجى المحاولة مرة أخرى.');
        } finally {
            self::releaseLock($lock);
        }
    }

    // =========================================================
    // POST — ترحيل يدوي
    // =========================================================

    public static function post(int $id): ReceiptVoucher
    {
        self::validateId($id);

        $lock = self::acquireLock(
            'receipt_voucher_post_' . $id,
            self::POST_LOCK_TTL,
            'لا يمكن ترحيل السند حالياً.'
        );

        try {
            return DB::transaction(function () use ($id) {
                $voucher = self::findLockedVoucher($id);

                if ($voucher->is_posted) {
                    throw new \RuntimeException('السند مُرحّل بالفعل.');
                }

                if ($error = self::validateCurrency([], $voucher)) {
                    throw new \RuntimeException($error);
                }

                self::postVoucherInternal($voucher, Auth::id());

                return self::freshVoucher($voucher);
            });
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Receipt voucher post failed.', [
                'receiptID' => $id,
                'error'     => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);

            throw new \RuntimeException('فشل ترحيل السند. يرجى المحاولة مرة أخرى.');
        } finally {
            self::releaseLock($lock);
        }
    }

    // =========================================================
    // UNPOST — إلغاء الترحيل
    // =========================================================

    public static function unpost(int $id): ReceiptVoucher
    {
        self::validateId($id);

        $lock = self::acquireLock(
            'receipt_voucher_unpost_' . $id,
            self::POST_LOCK_TTL,
            'لا يمكن إلغاء الترحيل حالياً.'
        );

        try {
            return DB::transaction(function () use ($id) {
                $voucher = self::findLockedVoucher($id);

                if (! $voucher->is_posted) {
                    throw new \RuntimeException('السند غير مُرحّل.');
                }

                $entryID = $voucher->entryID;

                $voucher->update([
                    'entryID'    => null,
                    'is_posted'  => false,
                    'posted_at'  => null,
                    'posted_by'  => null,
                    'updated_by' => Auth::id(),
                ]);

                $deleted = ! empty($entryID)
                    ? JournalEntryService::delete((int) $entryID)
                    : JournalEntryService::deleteByDocNumber('RC-' . $voucher->receiptID);

                if (! $deleted) {
                    throw new \RuntimeException('فشل حذف القيد المحاسبي.');
                }

                return self::freshVoucher($voucher);
            });
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Receipt voucher unpost failed.', [
                'receiptID' => $id,
                'error'     => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);

            throw new \RuntimeException('فشل إلغاء الترحيل. يرجى المحاولة مرة أخرى.');
        } finally {
            self::releaseLock($lock);
        }
    }

    // =========================================================
    // DELETE — يُسمح للمسودة فقط
    // =========================================================

    public static function delete(int $id): void
    {
        self::validateId($id);

        $lock = self::acquireLock(
            'receipt_voucher_delete_' . $id,
            self::DELETE_LOCK_TTL,
            'لا يمكن حذف السند حالياً.'
        );

        try {
            DB::transaction(function () use ($id) {
                $voucher = self::findLockedVoucher($id);

                if ($voucher->is_posted) {
                    throw new \RuntimeException(
                        'لا يمكن حذف سند مرحّل. ألغِ الترحيل أولاً.'
                    );
                }

                if (! empty($voucher->entryID)) {
                    $deleted = JournalEntryService::delete((int) $voucher->entryID);
                    if (! $deleted) {
                        throw new \RuntimeException('فشل حذف القيد المحاسبي.');
                    }
                }

                $voucher->delete();
            });
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Receipt voucher deletion failed.', [
                'receiptID' => $id,
                'error'     => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);

            throw new \RuntimeException('فشل حذف السند. يرجى المحاولة مرة أخرى.');
        } finally {
            self::releaseLock($lock);
        }
    }

    // =========================================================
    // PICKER
    // =========================================================

    public static function getPickerData(
        string $type,
        string $search = '',
        $coinsID = null
    ): array {
        $parentKey = match ($type) {
            'customer' => 'customers',
            'cash'     => 'cash',
            'bank'     => 'banks',
            default    => 'customers',
        };

        $parentId = Cache::remember(
            'receipt_picker_parent_' . $parentKey,
            self::CACHE_TTL,
            fn () => CharAccount::query()
                ->where('system_key', $parentKey)
                ->value('accountID')
        );

        if (! $parentId) {
            return ['error' => true, 'message' => 'لم يتم العثور على الحساب الأب'];
        }

        $ids = self::getDescendantIds((int) $parentId);

        if (empty($ids)) {
            return ['error' => false, 'type' => $type, 'rows' => []];
        }

        if (in_array($type, ['cash', 'bank'], true) && ! empty($coinsID)) {
            $matchingAccountIds = self::filterAccountIdsByCurrency(
                $type,
                $ids,
                (int) $coinsID
            );

            if (empty($matchingAccountIds)) {
                return ['error' => false, 'type' => $type, 'rows' => []];
            }

            $ids = $matchingAccountIds;
        }

        $query = CharAccount::query()
            ->whereIn('accountID', $ids)
            ->where('IsActive', 1);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('accCode', 'like', "{$search}%")
                    ->orWhere('accName', 'like', "%{$search}%");
            });
        }

        $accounts = $query->orderBy('accCode')->limit(50)
            ->get(['accountID', 'accCode', 'accName', 'nature']);

        if ($accounts->isEmpty()) {
            return ['error' => false, 'type' => $type, 'rows' => []];
        }

        $accountIDs = $accounts->pluck('accountID')->map(fn ($i) => (int) $i)->all();
        $entities = self::getPickerEntities($type, $accountIDs);
        $balances = AccountBalanceService::getBalances($accountIDs);

        $rows = [];

        foreach ($accounts as $account) {
            $entity = $entities->get($account->accountID);
            if (! $entity) {
                continue;
            }

            $row = [
                'id'            => $account->accountID,
                'code'          => $account->accCode,
                'name'          => $account->accName,
                'extra'         => '—',
                'balance'       => (float) ($balances[$account->accountID] ?? 0),
                'currency_id'   => null,
                'currency_code' => null,
                'exchange_rate' => 1,
                'nature'        => (int) $account->nature,
            ];

            if ($type === 'customer') {
                $row['name'] = $entity->CustomersName2 ?? $account->accName;
                $row['extra'] = ! empty($entity->CusPhone) ? $entity->CusPhone : '—';
            } elseif ($type === 'cash') {
                $row['name'] = $entity->boxName ?? $account->accName;
                $row['extra'] = $entity->coin->coinsCode ?? '—';
                $row['currency_id'] = $entity->coinsID;
                $row['currency_code'] = $entity->coin->coinsCode ?? '';
                $row['exchange_rate'] = (float) ($entity->coin->coinsExchangeRate ?? 1);
            } elseif ($type === 'bank') {
                $row['name'] = $entity->bankName ?? $account->accName;
                $row['extra'] = $entity->coin->coinsCode ?? '—';
                $row['currency_id'] = $entity->coinsID;
                $row['currency_code'] = $entity->coin->coinsCode ?? '';
                $row['exchange_rate'] = (float) ($entity->coin->coinsExchangeRate ?? 1);
            }

            $rows[] = $row;
        }

        // فصل الرصيد الأصلي (بعملة الصندوق/البنك) عن الرصيد المحلي
        return [
            'error' => false,
            'type'  => $type,
            'rows'  => AccountBalanceService::splitPickerBalances($rows, $type),
        ];
    }

    private static function filterAccountIdsByCurrency(
        string $type,
        array $accountIds,
        int $coinsID
    ): array {
        if ($type === 'cash') {
            return Box::query()
                ->whereIn('accountID', $accountIds)
                ->where('coinsID', $coinsID)
                ->where('is_active', 1)
                ->pluck('accountID')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if ($type === 'bank') {
            return Bank::query()
                ->whereIn('accountID', $accountIds)
                ->where('coinsID', $coinsID)
                ->where('is_active', 1)
                ->pluck('accountID')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return $accountIds;
    }

    private static function getPickerEntities(string $type, array $accountIDs)
    {
        if ($type === 'customer') {
            return Customer::query()
                ->whereIn('accountID', $accountIDs)
                ->where('is_active', 1)
                ->get(['accountID', 'CustomersName2', 'CusPhone'])
                ->keyBy('accountID');
        }

        if ($type === 'cash') {
            return Box::query()
                ->whereIn('accountID', $accountIDs)
                ->where('is_active', 1)
                ->with(['coin:coinsID,coinsCode,coinsExchangeRate'])
                ->get(['accountID', 'coinsID', 'boxName'])
                ->keyBy('accountID');
        }

        if ($type === 'bank') {
            return Bank::query()
                ->whereIn('accountID', $accountIDs)
                ->where('is_active', 1)
                ->with(['coin:coinsID,coinsCode,coinsExchangeRate'])
                ->get(['accountID', 'coinsID', 'bankName', 'accountNumber'])
                ->keyBy('accountID');
        }

        return collect();
    }

    private static function getDescendantIds(int $parentId): array
    {
        if ($parentId <= 0) {
            return [];
        }

        return Cache::remember(
            'receipt_picker_descendants_' . $parentId,
            self::CACHE_TTL,
            function () use ($parentId) {
                $ids = [];
                $currentLevel = [$parentId];

                for ($level = 0; $level < self::DESCENDANT_MAX_LEVELS; $level++) {
                    $children = CharAccount::query()
                        ->whereIn('accParent', $currentLevel)
                        ->where('IsActive', 1)
                        ->pluck('accountID')
                        ->map(fn ($id) => (int) $id)
                        ->all();

                    if (empty($children)) {
                        break;
                    }

                    $ids = array_merge($ids, $children);
                    $currentLevel = $children;
                }

                return array_values(array_unique($ids));
            }
        );
    }

    // =========================================================
    // INTERNAL HELPERS & JOURNAL
    // =========================================================

    private static function validateId(int $id): void
    {
        if ($id <= 0) {
            throw new \RuntimeException('معرّف السند غير صالح.');
        }
    }

    private static function acquireLock(string $key, int $ttl, string $busyMessage): Lock
    {
        $lock = Cache::lock($key, $ttl);

        try {
            // انتظار محدود بدل الرفض الفوري (تعدد المستخدمين).
            $lock->block(self::LOCK_WAIT);
        } catch (LockTimeoutException $e) {
            throw new \RuntimeException($busyMessage, 0, $e);
        }

        return $lock;
    }

    private static function releaseLock(?Lock $lock): void
    {
        if ($lock) {
            try {
                $lock->release();
            } catch (\Throwable $e) {
                Log::warning('Failed releasing receipt voucher cache lock.', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private static function findLockedVoucher(int $id): ReceiptVoucher
    {
        $voucher = ReceiptVoucher::query()
            ->where('receiptID', $id)
            ->lockForUpdate()
            ->first();

        if (! $voucher) {
            throw new \RuntimeException('السند غير موجود.');
        }

        return $voucher;
    }

    private static function postVoucherInternal(ReceiptVoucher $voucher, ?int $userId): void
    {
        $voucher->loadMissing('creditAccount:accountID,accName');

        $entryID = self::createJournalEntry($voucher);

        if (! $entryID) {
            throw new \RuntimeException(
                'فشل إنشاء القيد المحاسبي. تحقق من صحة البيانات.'
            );
        }

        $voucher->update([
            'entryID'   => $entryID,
            'is_posted' => true,
            'posted_at' => now(),
            'posted_by' => $userId,
        ]);
    }

    private static function freshVoucher(ReceiptVoucher $voucher): ReceiptVoucher
    {
        return $voucher->fresh([
            'creditAccount:accountID,accCode,accName',
            'debitAccount:accountID,accCode,accName',
            'currency:coinsID,coinsCode,coinsName',
            'creator:id,name',
            'updater:id,name',
            'poster:id,name',
        ]);
    }

    private static function createJournalEntry(ReceiptVoucher $voucher): ?int
    {
        return JournalEntryService::create([
            'docType'     => 'سند قبض',
            'docNumber'   => 'RC-' . $voucher->receiptID,
            'entryDate'   => $voucher->voucherDate,
            'description' => self::buildJournalDescription($voucher),
            'totalAmount' => $voucher->localAmount,
            'lines'       => self::buildEntryLines($voucher),
        ]);
    }

    private static function buildEntryLines(ReceiptVoucher $voucher): array
    {
        return [
            [
                'accountID'    => (int) $voucher->debitAccountID,
                'coinsID'      => (int) $voucher->coinsID,
                'description2' => 'سند قبض رقم ' . $voucher->voucherNumber,
                'exchangRate'  => $voucher->exchangeRate,
                'debit'        => $voucher->amount,
                'credit'       => 0,
                'localDebit'   => $voucher->localAmount,
                'localCredit'  => 0,
            ],
            [
                'accountID'    => (int) $voucher->creditAccountID,
                'coinsID'      => (int) $voucher->coinsID,
                'description2' => 'سند قبض رقم ' . $voucher->voucherNumber,
                'exchangRate'  => $voucher->exchangeRate,
                'debit'        => 0,
                'credit'       => $voucher->amount,
                'localDebit'   => 0,
                'localCredit'  => $voucher->localAmount,
            ],
        ];
    }

    private static function buildJournalDescription(ReceiptVoucher $voucher): string
    {
        return 'سند قبض رقم ' . $voucher->voucherNumber
            . ' - '
            . ($voucher->creditAccount?->accName ?? '');
    }

    /**
     * فحص عملة السند مقابل عملة حساب الصندوق/البنك وسعر الصرف.
     * لا يُسمح بسند بعملة تختلف عن عملة الصندوق الدائن/المدين.
     */
    private static function validateCurrency(array $data, ?ReceiptVoucher $voucher = null): ?string
    {
        $coinsID        = (int) ($data['coinsID'] ?? $voucher?->coinsID ?? 0);
        $exchangeRate   = (float) ($data['exchangeRate'] ?? $voucher?->exchangeRate ?? 1);
        $debitAccountID = (int) ($data['debitAccountID'] ?? $voucher?->debitAccountID ?? 0);

        if ($coinsID <= 0) {
            return 'العملة مطلوبة.';
        }

        if (! is_finite($exchangeRate) || $exchangeRate <= 0) {
            return 'سعر الصرف يجب أن يكون أكبر من صفر.';
        }

        $coin = Coin::query()->find($coinsID);

        if (! $coin) {
            return 'العملة المحددة غير موجودة.';
        }

        if ((int) $coin->coinsSystem === 1 && abs($exchangeRate - 1.0) > 0.000001) {
            return 'سعر صرف العملة الأساسية يجب أن يساوي 1.';
        }

        $accountCoinID = self::resolveAccountCoinId($debitAccountID);

        if ($accountCoinID > 0 && $accountCoinID !== $coinsID) {
            return 'عملة السند يجب أن تطابق عملة الصندوق/البنك المختار.';
        }

        return null;
    }

    /** عملة الصندوق/البنك المرتبط بالحساب (0 إن لم يكن مرتبطاً) */
    private static function resolveAccountCoinId(int $accountID): int
    {
        if ($accountID <= 0) {
            return 0;
        }

        $coinID = Box::query()->where('accountID', $accountID)->value('coinsID');

        if ((int) $coinID > 0) {
            return (int) $coinID;
        }

        return (int) Bank::query()->where('accountID', $accountID)->value('coinsID');
    }

    private static function calculateLocalAmount(
        float $amount,
        float $exchangeRate
    ): float {
        return round($amount * $exchangeRate, self::LOCAL_AMOUNT_PRECISION);
    }
}
