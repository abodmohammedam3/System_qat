<?php

namespace App\Services\Purchases;

use App\Models\Accounting\CharAccount;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Inventory\Stock;
use App\Models\Purchases\PurchaseInvoice;
use App\Models\Purchases\PurchaseInvoiceDetail;
use App\Services\AccountBalanceService;
use App\Services\JournalEntryService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PurchaseInvoiceService
{
    private const LOCK_KEY = 'purchase_invoice_write_lock';
    /* أقفال بتوقّع الانتظار بدل الرفض الفوري — انظر SalesInvoiceService */
    private const LOCK_TTL  = 240;
    private const LOCK_WAIT = 30;

    private const ACCRUED_COSTS_CACHE_KEY  = 'accounting.accrued_purchase_costs_id';
    private const ACCRUED_COSTS_CACHE_TTL  = 3600;
    private const ACCRUED_COSTS_SYSTEM_KEY = 'AccruedPurchaseCosts';

    private const INVENTORY_ACCOUNT_CACHE_TTL = 3600;

    // =========================================================
    // القيم الافتراضية لفاتورة الشراء
    // =========================================================
    /**
     * القيم الافتراضية لفاتورة الشراء.
     *
     * ⚠️ لا fallback صلب بمعرّفات وهمية — لكن عند فقدان القيمة المرجعية
     * المحددة نستبدلها بأول صف نشط من نفس الجدول (وليس معرّف مخترعًا)،
     * مع تسجيل الملاحظة في 'warnings' لتُعرض للواجهة دون منع الحفظ.
     */
    public function getDefaults(): array
    {
        $warnings = [];

        // 1. عملة النظام — وإن لم توجد: أول عملة نشطة
        $systemCoin = \App\Models\Accounting\Coin::where('coinsSystem', true)
            ->where('is_active', true)
            ->first();

        if (!$systemCoin) {
            $systemCoin = \App\Models\Accounting\Coin::where('is_active', true)
                ->orderBy('coinsID', 'asc')
                ->first();
            if ($systemCoin) {
                $warnings[] = 'لم تُضبط عملة النظام — استُخدمت أول عملة نشطة ('.$systemCoin->coinsName.')';
            }
        }

        // 2. المخزن الرئيسي — أول مخزن نشط (كما هو)
        $mainWarehouse = \App\Models\Inventory\Stock::where('is_active', true)
            ->orderBy('StockID', 'asc')
            ->first();

        if (!$mainWarehouse) {
            $warnings[] = 'لا يوجد أي مخزن نشط في النظام';
        }

        // 3. طريقة الدفع الافتراضية (نقدي) — قيمة رقمية موحّدة
        $paymentMethod = \App\Models\Purchases\PurchaseInvoice::PAYMENT_CASH;

        // 4. الصندوق الرئيسي الافتراضي لحساب الدفع عند اختيار "نقدي"
        $defaultBox = null;
        $coinId = $systemCoin ? (int) $systemCoin->coinsID : null;

        if ($coinId) {
            $defaultBox = \Illuminate\Support\Facades\DB::table('boxes')
                ->where('is_active', 1)
                ->where('coinsID', $coinId)
                ->where('boxName', 'like', '%رئيسي%')
                ->orderBy('boxID', 'asc')
                ->first();

            // لا صندوق رئيسي على عملة النظام؟ أول صندوق نشط على نفس العملة
            if (!$defaultBox) {
                $defaultBox = \Illuminate\Support\Facades\DB::table('boxes')
                    ->where('is_active', 1)
                    ->where('coinsID', $coinId)
                    ->orderBy('boxID', 'asc')
                    ->first();
            }
        }

        if (!$defaultBox && $coinId) {
            $warnings[] = 'لا يوجد صندوق نشط على عملة النظام — يجب اختيار الصندوق يدويًا';
        }

        return [
            'invoice_date' => now()->toDateString(),
            'payment_method' => $paymentMethod, // 2 = نقدي
            'coin_id' => $systemCoin ? (int) $systemCoin->coinsID : null,
            'currency_code' => $systemCoin ? $systemCoin->coinsCode : null,
            'currency_name' => $systemCoin ? $systemCoin->coinsName : null,
            'warehouse_id' => $mainWarehouse ? (int) $mainWarehouse->StockID : null,
            'warehouse_name' => $mainWarehouse ? $mainWarehouse->StockName : null,
            // الصندوق الرئيسي الافتراضي (حساب الدفع)
            'default_box_account_id' => $defaultBox ? (int) $defaultBox->accountID : null,
            'default_box_name' => $defaultBox ? $defaultBox->boxName : null,
            'exchange_rate' => 1,
            'expenses' => 0,
            'tax_cost' => 0,
            'transportation' => 0,
            'other_cost' => 0,
            'warnings' => $warnings,
        ];
    }

    /**
     * تطبيق الافتراضيات على الحقول الرقمية/التواريخ فقط.
     * لا يمس الحقول النصية القابلة للإلغاء (statement / reference)
     * حتى لا يُعاد تشكيل مدخلات المستخدم المتعمدة.
     */
    public function applyDefaults(array $data): array
    {
        $defaults = $this->getDefaults();

        // الحقول التي يُسمح بتطبيق الافتراضي عليها فقط
        $applyableKeys = [
            'invoice_date', 'payment_method', 'coin_id', 'warehouse_id',
            'exchange_rate', 'expenses', 'tax_cost', 'transportation', 'other_cost',
        ];

        foreach ($defaults as $key => $value) {
            if (!in_array($key, $applyableKeys, true)) {
                continue;
            }

            if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
                $data[$key] = $value;
            }
        }
        
        return $data;
    }

    // =========================================================
    // CREATE
    // =========================================================
    public function create(array $data): PurchaseInvoice
    {
        // تطبيق القيم الافتراضية
        $data = $this->applyDefaults($data);
        
        return $this->withWriteLock(function () use ($data) {
            return DB::transaction(function () use ($data) {
                $details = $data['details'] ?? [];

                $this->lockStockRows($details, (int) ($data['warehouse_id'] ?? 0));

                $nextNumber = $this->nextInvoiceNumber();
                $header = $this->headerData($data);
                $header['invoice_number'] = (string) $nextNumber;
                $header['created_by']     = auth()->id();

                $invoice = PurchaseInvoice::create($header);
                $this->saveDetails($invoice, $details);
                $this->recalculateTotals($invoice);

                $this->postInternal($invoice);

                return $invoice->fresh(['details', 'supplierAccount']);
            });
        });
    }

    // =========================================================
    // UPDATE
    // =========================================================
    public function update(int $id, array $data): PurchaseInvoice
    {
        // تطبيق القيم الافتراضية للحقول الفارغة فقط
        $data = $this->applyDefaults($data);
        
        return $this->withWriteLock(function () use ($id, $data) {
            return DB::transaction(function () use ($id, $data) {
                $invoice = PurchaseInvoice::lockForUpdate()->findOrFail($id);

                if ($invoice->isPosted()) {
                    throw new \RuntimeException('لا يمكن تعديل فاتورة مرحّلة. قم بإلغاء الترحيل أولًا.');
                }

                if ($invoice->returns()->exists()) {
                    throw new \RuntimeException('لا يمكن تعديل فاتورة لها مرتجعات. احذف المرتجعات أولًا.');
                }

                $details = $data['details'] ?? [];
                $this->lockStockRows($details, (int) ($data['warehouse_id'] ?? 0));

                $header = $this->headerData($data);
                unset($header['invoice_number'], $header['created_by']);
                $header['updated_by'] = auth()->id();

                $invoice->update($header);
                $invoice->details()->delete();
                $this->saveDetails($invoice, $details);
                $this->recalculateTotals($invoice);

                return $invoice->fresh(['details', 'supplierAccount']);
            });
        });
    }

    // =========================================================
    // DELETE — مع الحماية
    // =========================================================
    public function delete(int $id): void
    {
        $this->withWriteLock(function () use ($id) {
            $keys = $this->lockKeysForInvoiceId($id);

            \App\Services\Inventory\InventoryLockService::withLock($keys, function () use ($id) {
                DB::transaction(function () use ($id) {
                    $invoice = PurchaseInvoice::lockForUpdate()->findOrFail($id);

                    if ($invoice->isPosted()) {
                        throw new \RuntimeException('لا يمكن حذف فاتورة مرحّلة. قم بإلغاء الترحيل أولًا.');
                    }

                    if ($invoice->returns()->exists()) {
                        throw new \RuntimeException('لا يمكن حذف فاتورة لها مرتجعات. احذف المرتجعات أولًا.');
                    }

                    $this->assertNoDownstreamDependencies($invoice);

                    $this->deleteAccountingEntry($invoice);
                    $this->deleteInventoryMovement($invoice);

                    $invoice->details()->delete();
                    $invoice->delete();
                });
            });
        });
    }

    // =========================================================
    // POST
    // =========================================================
    public function post(int $id): PurchaseInvoice
    {
        return $this->withWriteLock(function () use ($id) {
            return DB::transaction(function () use ($id) {
                $invoice = PurchaseInvoice::lockForUpdate()->findOrFail($id);

                if ($invoice->isPosted()) {
                    throw new \RuntimeException('الفاتورة مرحّلة مسبقًا');
                }

                $this->postInternal($invoice);

                return $invoice->fresh(['details', 'supplierAccount']);
            });
        });
    }

    // =========================================================
    // UNPOST — مع الحماية
    // =========================================================
    public function unpost(int $id): PurchaseInvoice
    {
        return $this->withWriteLock(function () use ($id) {
            /* F-4: قفل مجموعات المخزون قبل بدء المعاملة. لو أُخذ القفل داخل
               المعاملة فقط، لبدأت المعاملة snapshot قبل تثبيت البيع المتزامن
               فلا يرى فحص التبعيات صفوفه (وهو سبب رصيد سالب مثبت). */
            $keys = $this->lockKeysForInvoiceId($id);

            return \App\Services\Inventory\InventoryLockService::withLock($keys, function () use ($id) {
                return DB::transaction(function () use ($id) {
                    $invoice = PurchaseInvoice::lockForUpdate()->findOrFail($id);

                    if (!$invoice->isPosted()) {
                        throw new \RuntimeException('الفاتورة غير مرحّلة');
                    }

                    if ($invoice->returns()->exists()) {
                        throw new \RuntimeException('لا يمكن إلغاء ترحيل فاتورة لها مرتجعات. احذف المرتجعات أولًا.');
                    }

                    $this->assertNoDownstreamDependencies($invoice);

                    $this->unpostInternal($invoice);

                    return $invoice->fresh(['details', 'supplierAccount']);
                });
            });
        });
    }

    /**
     * مفاتيح قفل المخزون لفاتورة شراء (المخزن من رأس الفاتورة
     * لأن purchase_invoice_details لا يحمل warehouse_id).
     *
     * @return list<string>
     */
    private function lockKeysForInvoiceId(int $invoiceId): array
    {
        $invoice = PurchaseInvoice::query()->find($invoiceId);

        if (!$invoice) {
            return [];
        }

        return \App\Services\Inventory\InventoryLockService::groupKeys(
            $invoice->details()->pluck('item_id')
                ->map(fn ($itemId) => [
                    'item_id'      => (int) $itemId,
                    'warehouse_id' => (int) $invoice->warehouse_id,
                ])
                ->all()
        );
    }

    // =========================================================
    // INTERNAL
    // =========================================================
    private function postInternal(PurchaseInvoice $invoice): void
    {
        $invoice->loadMissing(['details', 'supplierAccount']);

        $this->assertCashPaymentAllowed($invoice);

        $this->syncInventoryMovement($invoice);
        $entryId = $this->syncAccountingEntry($invoice);

        $invoice->entryID    = $entryId;
        $invoice->is_posted  = true;
        $invoice->posted_at  = now();
        $invoice->posted_by  = auth()->id();
        $invoice->updated_by = auth()->id();
        $invoice->save();
    }

    /**
     * حارس الدفع النقدي: لا يُرحَّل صرف من الصندوق/البنك بمبلغ أكبر من رصيده المتاح.
     * المبلغ المخصوم من حساب الدفع هو قيمة البضاعة فقط (المصاريف الإضافية
     * تُسجَّل على حساب المصاريف المستحقة).
     */
    private function assertCashPaymentAllowed(PurchaseInvoice $invoice): void
    {
        if ((int) $invoice->payment_method === PurchaseInvoice::PAYMENT_CREDIT) {
            return;
        }

        $paymentAccountId = (int) $invoice->payment_account_id;

        if ($paymentAccountId <= 0) {
            return; // يُرفض لاحقًا في syncAccountingEntry برسالة «حساب الدفع غير محدد»
        }

        $rate = (float) ($invoice->exchange_rate ?: 1);
        $itemsNet = (float) $invoice->items_total - (float) $invoice->discount_total;

        AccountBalanceService::assertSufficientBalance(
            $paymentAccountId,
            $itemsNet,
            $rate,
            'فاتورة الشراء رقم ' . $invoice->invoice_number
        );
    }

    private function unpostInternal(PurchaseInvoice $invoice): void
    {
        $this->deleteAccountingEntry($invoice);
        $this->deleteInventoryMovement($invoice);

        $invoice->is_posted  = false;
        $invoice->posted_at  = null;
        $invoice->posted_by  = null;
        $invoice->updated_by = auth()->id();
        $invoice->save();
    }

    // =========================================================
    // جمع الدفعات + الفرزات (مع maxDepth)
    // =========================================================
    private function collectAllBatchIds(PurchaseInvoice $invoice): array
    {
        $batchIds = InventoryMovementDetail::query()
            ->whereHas('movement', function ($q) use ($invoice) {
                $q->where('source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
                  ->where('source_id', $invoice->purchase_invoice_id);
            })
            ->pluck('movement_detail_id')
            ->toArray();

        if (empty($batchIds)) return [];

        $allIds   = $batchIds;
        $visited  = $batchIds;
        $maxDepth = 10;
        $depth    = 0;

        do {
            if ($depth++ > $maxDepth) {
                throw new \RuntimeException(
                    'تجاوز عمق تتبع الفرزات الحد الأقصى (' . $maxDepth . '). '
                    . 'قد تكون هناك بيانات تالفة أو حلقة دائرية.'
                );
            }

            $newIds = DB::table('inventory_movement_details as imd')
                ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
                ->whereIn('imd.lot_source_detail_id', $allIds)
                ->whereIn('im.movement_type', [
                    InventoryMovement::TYPE_SORTING_IN,
                    InventoryMovement::TYPE_SORTING_OUT,
                ])
                ->whereNotIn('imd.movement_detail_id', $visited)
                ->pluck('imd.movement_detail_id')
                ->toArray();

            if (!empty($newIds)) {
                $allIds  = array_merge($allIds, $newIds);
                $visited = array_merge($visited, $newIds);
            }
        } while (!empty($newIds));

        return $allIds;
    }

    // =========================================================
    // ✅ الحماية — بدون Audit Log (المشروع صغير)
    // =========================================================
    private function assertNoDownstreamDependencies(PurchaseInvoice $invoice): void
    {
        $allBatchIds = $this->collectAllBatchIds($invoice);
        if (empty($allBatchIds)) return;

        /*
         * F-1: لا يُسمح بحذف/إلغاء ترحيل مصدر تعتمد عليه حركات لاحقة.
         * الفحص يعمل على مستوى حركات المخزون (مصدر الحقيقة) لا على جداول
         * المستندات فقط — لذا يلتقط البيع المباشر أيضًا وليس التوزيع فقط.
         */

        // 1) مبيعات مباشرة أو بيع توزيع مرحّلة تعتمد على هذه الدفعات
        $hasSales = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->whereIn('imd.lot_source_detail_id', $allBatchIds)
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_INVOICE)
            ->where('im.direction', InventoryMovement::DIRECTION_OUT)
            ->exists();

        if ($hasSales) {
            throw new \RuntimeException(
                'لا يمكن إلغاء ترحيل/حذف الفاتورة — توجد فواتير مبيعات مرحّلة تعتمد عليها. '
                . 'ألغِ ترحيل فواتير المبيعات أولاً (من شاشة فواتير البيع).'
            );
        }

        // 2) مرتجعات مبيعات
        $hasSalesReturns = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->whereIn('imd.lot_source_detail_id', $allBatchIds)
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_RETURN)
            ->exists();

        if ($hasSalesReturns) {
            throw new \RuntimeException(
                'لا يمكن إلغاء ترحيل/حذف الفاتورة — توجد مرتجعات مبيعات مرتبطة بدفعاتها. '
                . 'احذف مرتجعات المبيعات أولاً.'
            );
        }

        // 3) مرتجعات شراء — مستند مستقل مرتبط بالفاتورة الأصلية
        $hasPurchaseReturns = DB::table('purchase_returns')
            ->where('original_purchase_invoice_id', $invoice->purchase_invoice_id)
            ->exists();

        if ($hasPurchaseReturns) {
            throw new \RuntimeException(
                'لا يمكن إلغاء ترحيل/حذف الفاتورة — لها مرتجعات شراء. '
                . 'احذف مرتجعات الشراء أولاً.'
            );
        }

        // 4) حجوزات توزيع نشطة (التوزيع حجز لا حركة — لكنه يمنع الحذف)
        $hasReservations = DB::table('distribution_details as dd')
            ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
            ->whereIn('dd.movement_detail_id', $allBatchIds)
            ->where('d.status', '!=', 'cancelled')
            ->exists();

        if ($hasReservations) {
            throw new \RuntimeException(
                'لا يمكن إلغاء ترحيل/حذف الفاتورة — توجد توزيعات (حجوزات) تعتمد عليها. '
                . 'احذف التوزيعات أولاً (من شاشة سجل التوزيعات).'
            );
        }

        // 5) فرزات
        $hasSortings = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->whereIn('imd.lot_source_detail_id', $allBatchIds)
            ->whereIn('im.movement_type', [
                InventoryMovement::TYPE_SORTING_IN,
                InventoryMovement::TYPE_SORTING_OUT,
            ])
            ->exists();

        if ($hasSortings) {
            throw new \RuntimeException(
                'لا يمكن إلغاء ترحيل/حذف الفاتورة — توجد عمليات فرز تعتمد عليها. '
                . 'اعكس عمليات الفرز أولاً (من شاشة حركات المخزون).'
            );
        }

        // 6) أي حركة خروج أخرى مرتبطة بهذه الدفعات (سلامة أخيرة)
        $hasOtherOutflows = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->whereIn('imd.lot_source_detail_id', $allBatchIds)
            ->where('im.direction', InventoryMovement::DIRECTION_OUT)
            ->whereIn('im.source_type', [
                InventoryMovement::SOURCE_SALES_INVOICE,
                InventoryMovement::SOURCE_SALES_RETURN,
                InventoryMovement::SOURCE_PURCHASE_RETURN,
            ])
            ->exists();

        if ($hasOtherOutflows) {
            throw new \RuntimeException(
                'لا يمكن إلغاء ترحيل/حذف الفاتورة — توجد حركات مخزون لاحقة تعتمد على دفعاتها.'
            );
        }
    }

    // =========================================================
    // WRITE LOCK
    // =========================================================
    private function withWriteLock(callable $callback)
    {
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_TTL);

        try {
            // انتظار محدود بدل الرفض الفوري (تعدد المستخدمين).
            $lock->block(self::LOCK_WAIT);
        } catch (LockTimeoutException $e) {
            throw new \RuntimeException(
                'عملية أخرى على فواتير الشراء قيد التنفيذ — حاول بعد لحظات',
                0,
                $e
            );
        }

        try {
            return $callback();
        } catch (\Throwable $e) {
            Log::error('Purchase invoice operation failed', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    // =========================================================
    // LOCK STOCK ROWS — محسّن (استعلام واحد)
    // =========================================================
    protected function lockStockRows(array $details, int $defaultWarehouseId): void
    {
        $pairs = [];
        foreach ($details as $row) {
            $itemId      = (int) ($row['item_id'] ?? 0);
            $warehouseId = (int) ($row['warehouse_id'] ?? $defaultWarehouseId);
            $unitId      = isset($row['unit_id']) && $row['unit_id'] !== null
                ? (int) $row['unit_id'] : null;

            if (!$itemId || !$warehouseId) continue;

            $key = $itemId . '|' . $warehouseId . '|' . ($unitId ?? 0);
            $pairs[$key] = [
                'item_id'      => $itemId,
                'warehouse_id' => $warehouseId,
                'unit_id'      => $unitId,
            ];
        }

        if (empty($pairs)) return;

        ksort($pairs);

        // ✅ قفل في استعلام واحد
        DB::table('inventory_movement_details')
            ->where(function ($q) use ($pairs) {
                foreach ($pairs as $pair) {
                    $q->orWhere(function ($sub) use ($pair) {
                        $sub->where('item_id', $pair['item_id'])
                            ->where('warehouse_id', $pair['warehouse_id']);
                        if ($pair['unit_id']) {
                            $sub->where('unit_id', $pair['unit_id']);
                        }
                    });
                }
            })
            ->lockForUpdate()
            ->pluck('movement_detail_id');
    }

    // =========================================================
    // INVENTORY MOVEMENT
    // =========================================================
    public function syncInventoryMovement(PurchaseInvoice $invoice): void
    {
        $invoice->loadMissing('supplierAccount');

        $this->deleteInventoryMovement($invoice);

        // الرقم من العداد الذرّي المشترك — بديل نمط آخر صف الهش.
        $nextNumber = \App\Services\Inventory\InventoryService::nextMovementNumber();

        $supplierName = trim((string) optional($invoice->supplierAccount)->accName);

        $purchaseStatement = trim((string) ($invoice->statement ?? ''));
        if ($purchaseStatement === '') {
            $purchaseStatement = 'توريد تلقائي من فاتورة الشراء رقم ' . $invoice->invoice_number;
        }
        if ($supplierName !== '') {
            $purchaseStatement .= ' — المورد: ' . $supplierName;
        }

        $movement = InventoryMovement::create([
            'display_id'      => (string) $nextNumber,
            'movement_type'   => InventoryMovement::TYPE_PURCHASE,
            'direction'       => InventoryMovement::directionForType(InventoryMovement::TYPE_PURCHASE),
            'movement_date'   => $invoice->invoice_date,
            'document_number' => $invoice->invoice_number,
            'warehouse_id'    => $invoice->warehouse_id,
            'statement'       => $purchaseStatement,
            'source_type'     => InventoryMovement::SOURCE_PURCHASE_INVOICE,
            'source_id'       => $invoice->purchase_invoice_id,
            'total'           => 0,
        ]);

        $rate = (float) ($invoice->exchange_rate ?: 1);
        $extraCostsFC = (float) $invoice->expenses
                      + (float) $invoice->tax_cost
                      + (float) $invoice->transportation
                      + (float) $invoice->other_cost;

        $detailsCollection = $invoice->details;
        $lineCount = $detailsCollection->count();

        $movementTotalBC  = 0;
        $allocatedCostsFC = 0;
        $index = 0;

        foreach ($detailsCollection as $detail) {
            $quantity   = (float) $detail->quantity;
            $priceFC    = (float) $detail->price;
            $discountFC = (float) $detail->discount;

            $lineNetFC = max(0, ($quantity * $priceFC) - $discountFC);

            $shareFC = 0;
            if ($lineCount > 0 && $extraCostsFC > 0) {
                if ($index === $lineCount - 1) {
                    $shareFC = $extraCostsFC - $allocatedCostsFC;
                } else {
                    $shareFC = $extraCostsFC / $lineCount;
                    $allocatedCostsFC += $shareFC;
                }
            }

            $landedFC   = $lineNetFC + $shareFC;
            $unitCostFC = $quantity > 0 ? ($landedFC / $quantity) : 0;

            $unitCostBC  = $unitCostFC * $rate;
            $lineTotalBC = $landedFC   * $rate;

            $minPrice  = round($unitCostBC, 6);
            $maxPrice  = round($unitCostBC * 2, 6);
            $salePrice = round($unitCostBC * 1.5, 6);

            InventoryMovementDetail::create([
                'movement_id'  => $movement->movement_id,
                'item_id'      => $detail->item_id,
                // حركة الشراء بلا نوع — النوع يُملأ لاحقاً في تفاصيل حركة التوزيع
                'type_id'      => null,
                'unit_id'      => $detail->unit_id,
                'code'         => $detail->code,
                'warehouse_id' => $invoice->warehouse_id,
                'supplier_account_id' => $invoice->account_id,
                'quantity'     => $quantity,
                'unit_cost'    => $unitCostBC,
                'min_price'    => $minPrice,
                'max_price'    => $maxPrice,
                'sale_price'   => $salePrice,
                'total'        => $lineTotalBC,
            ]);

            $movementTotalBC += $lineTotalBC;
            $index++;
        }

        $movement->total = $movementTotalBC;
        $movement->save();
    }

    public function deleteInventoryMovement(PurchaseInvoice $invoice): void
    {
        $movements = InventoryMovement::where('source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
            ->where('source_id', $invoice->purchase_invoice_id)
            ->get();

        foreach ($movements as $movement) {
            $movement->details()->delete();
            $movement->delete();
        }
    }

    // =========================================================
    // ACCOUNTING
    // =========================================================
    protected function syncAccountingEntry(PurchaseInvoice $invoice): int
    {
        $this->deleteAccountingEntry($invoice);

        $rate       = (float) ($invoice->exchange_rate ?: 1);
        $itemsNet   = (float) $invoice->items_total - (float) $invoice->discount_total;
        $extraCosts = (float) $invoice->expenses
                    + (float) $invoice->tax_cost
                    + (float) $invoice->transportation
                    + (float) $invoice->other_cost;

        $totalFC = round($itemsNet + $extraCosts, 6);
        $totalBC = round($totalFC * $rate, 6);

        if ($totalBC <= 0) {
            throw new \RuntimeException('إجمالي فاتورة الشراء يجب أن يكون أكبر من صفر لإنشاء القيد');
        }

        $warehouseId        = (int) $invoice->warehouse_id;
        $inventoryAccountId = $this->getInventoryAccountIdFromWarehouse($warehouseId);

        if ($inventoryAccountId <= 0) {
            throw new \RuntimeException('حساب المخزون غير مُعرّف للمخزن رقم ' . $warehouseId);
        }

        $paymentMethod   = (int) $invoice->payment_method;
        $creditAccountId = $paymentMethod === PurchaseInvoice::PAYMENT_CREDIT
            ? (int) $invoice->account_id
            : (int) $invoice->payment_account_id;

        if ($creditAccountId <= 0) {
            throw new \RuntimeException('حساب الدفع غير محدد للفاتورة رقم ' . $invoice->invoice_number);
        }

        $accruedCostsAccountId = 0;
        if ($extraCosts > 0) {
            $accruedCostsAccountId = $this->getAccruedCostsAccountId();
            if ($accruedCostsAccountId <= 0) {
                throw new \RuntimeException(
                    'حساب المصاريف المستحقة (' . self::ACCRUED_COSTS_SYSTEM_KEY . ') غير موجود في دليل الحسابات'
                );
            }
        }

        $extraFC = round($extraCosts, 6);
        $extraBC = round($extraCosts * $rate, 6);
        $itemsFC = round($totalFC - $extraFC, 6);
        $itemsBC = round($totalBC - $extraBC, 6);

        $entryDate = $invoice->invoice_date instanceof \DateTimeInterface
            ? $invoice->invoice_date->format('Y-m-d')
            : (string) ($invoice->invoice_date ?: now()->toDateString());

        $docType = $invoice->journal_doc_type_label;
        $supplierName = $invoice->supplierAccount->accName ?? '';

        $description = $invoice->journal_doc_type_label
            . ' رقم ' . $invoice->invoice_number
            . ($supplierName !== '' ? ' - ' . $supplierName : '');

        $lines = [
            [
                'accountID'    => $inventoryAccountId,
                'coinsID'      => $invoice->coin_id,
                'exchangRate'  => $rate,
                'debit'        => $totalFC,
                'credit'       => 0,
                'localDebit'   => $totalBC,
                'localCredit'  => 0,
                'description2' => $description,
            ],
            [
                'accountID'    => $creditAccountId,
                'coinsID'      => $invoice->coin_id,
                'exchangRate'  => $rate,
                'debit'        => 0,
                'credit'       => $itemsFC,
                'localDebit'   => 0,
                'localCredit'  => $itemsBC,
                'description2' => $description . ' - قيمة البضاعة',
            ],
        ];

        if ($extraCosts > 0) {
            $lines[] = [
                'accountID'    => $accruedCostsAccountId,
                'coinsID'      => $invoice->coin_id,
                'exchangRate'  => $rate,
                'debit'        => 0,
                'credit'       => $extraFC,
                'localDebit'   => 0,
                'localCredit'  => $extraBC,
                'description2' => $description . ' - مصاريف مستحقة',
            ];
        }

        $entryId = JournalEntryService::create([
            'entryDate'   => $entryDate,
            'docType'     => $docType,
            'docNumber'   => (string) $invoice->invoice_number,
            'description' => $description,
            'lines'       => $lines,
        ]);

        if (!$entryId) {
            throw new \RuntimeException('فشل إنشاء القيد المحاسبي لفاتورة الشراء رقم ' . $invoice->invoice_number);
        }

        return (int) $entryId;
    }

    protected function deleteAccountingEntry(PurchaseInvoice $invoice): void
    {
        if (!empty($invoice->entryID)) {
            JournalEntryService::delete((int) $invoice->entryID);
            $invoice->entryID = null;
            $invoice->saveQuietly();
            return;
        }

        if (!empty($invoice->invoice_number)) {
            JournalEntryService::deleteByDocNumber(
                (string) $invoice->invoice_number,
                PurchaseInvoice::journalDocTypeLabels()
            );
        }
    }

    // =========================================================
    // CACHE RESOLVERS
    // =========================================================
    private function getAccruedCostsAccountId(): int
    {
        return (int) Cache::remember(
            self::ACCRUED_COSTS_CACHE_KEY,
            self::ACCRUED_COSTS_CACHE_TTL,
            fn() => (int) CharAccount::query()
                ->where('system_key', self::ACCRUED_COSTS_SYSTEM_KEY)
                ->value('accountID')
        );
    }

    private function getInventoryAccountIdFromWarehouse(int $warehouseId): int
    {
        if ($warehouseId <= 0) return 0;

        return (int) Cache::remember(
            "warehouse.inventory_account.{$warehouseId}",
            self::INVENTORY_ACCOUNT_CACHE_TTL,
            fn() => (int) Stock::query()->where('StockID', $warehouseId)->value('accountID')
        );
    }

    // =========================================================
    // HELPERS
    // =========================================================
    private function nextInvoiceNumber(): int
    {
        // عدّاد ذرّي مع إعادة استخدام آخر رقم محذوف فقط عند عدم وجود أي مرجع
        return \App\Services\DocumentNumbering::allocateReusable('purchase_invoices');
    }

    private function headerData(array $data): array
    {
        $otherCost = (float) ($data['other_cost'] ?? 0);

        return [
            'invoice_number'         => $data['invoice_number'] ?? null,
            'invoice_date'           => $data['invoice_date'] ?? null,
            'account_id'             => $data['account_id'] ?? null,
            'payment_account_id'     => $data['payment_account_id'] ?? null,
            'coin_id'                => $data['coin_id'] ?? null,
            'warehouse_id'           => $data['warehouse_id'] ?? null,
            'exchange_rate'          => $data['exchange_rate'] ?? 1,
            'payment_method'         => $data['payment_method'] ?? null,
            'expenses'               => $data['expenses'] ?? 0,
            'tax_cost'               => $data['tax_cost'] ?? 0,
            'transportation'         => $data['transportation'] ?? 0,
            'other_cost'             => $otherCost,
            'other_cost_description' => $otherCost > 0 ? ($data['other_cost_description'] ?? null) : null,
            'statement'              => $data['statement'] ?? null,
            'reference'              => $data['reference'] ?? null,
        ];
    }

    private function saveDetails(PurchaseInvoice $invoice, array $details): void
    {
        foreach ($details as $row) {
            $quantity = (float) ($row['quantity'] ?? 0);
            $price    = (float) ($row['price'] ?? 0);
            $discount = (float) ($row['discount'] ?? 0);
            $total    = max(0, ($quantity * $price) - $discount);

            PurchaseInvoiceDetail::create([
                'purchase_invoice_id' => $invoice->purchase_invoice_id,
                'item_id'             => $row['item_id'],
                // النوع (type_id) حُذف من تفاصيل الشراء — يُختار لاحقاً في نافذة التوزيع
                'unit_id'             => $row['unit_id'] ?? null,
                'code'                => $row['code'] ?? null,
                'quantity'            => $quantity,
                'price'               => $price,
                'discount'            => $discount,
                'total'               => $total,
            ]);
        }
    }

    private function recalculateTotals(PurchaseInvoice $invoice): void
    {
        $details = $invoice->details()->get();

        $itemsTotal    = 0;
        $discountTotal = 0;

        foreach ($details as $d) {
            $itemsTotal    += (float) $d->quantity * (float) $d->price;
            $discountTotal += (float) $d->discount;
        }

        $net = max(0, $itemsTotal - $discountTotal);
        $rate = (float) ($invoice->exchange_rate ?: 1);

        /*
         * توحيد مفهوم "إجمالي الفاتورة بالعملة الأساسية" مع القيد المحاسبي
         * وحركة المخزون: كلاهما يشمل التكاليف الإضافية (syncAccountingEntry
         * يدين المخزون بـ itemsNet + extraCosts، وsyncInventoryMovement يسعّر
         * الحركة بالتكلفة الأرضية Landed Cost). كان الحقل يُحسب net فقط
         * فتتعارض أرقام الداشبورد والتقارير مع القيد والحركة.
         */
        $extraCosts = (float) $invoice->expenses
                    + (float) $invoice->tax_cost
                    + (float) $invoice->transportation
                    + (float) $invoice->other_cost;

        $invoice->items_total    = $itemsTotal;
        $invoice->discount_total = $discountTotal;
        $invoice->total_in_base_currency = ($net + $extraCosts) * $rate;
        $invoice->save();
    }
}