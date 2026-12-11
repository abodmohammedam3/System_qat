<?php

namespace App\Services\Inventory;

use App\Models\Inventory\Unit;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Purchases\PurchaseInvoiceDetail;
use App\Models\Purchases\PurchaseReturnDetail;
use App\Models\Sales\SalesInvoiceDetail;
use App\Models\Sales\SalesReturnDetail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * خدمة وحدات القياس — نموذج الوحدة 1 (المعيار للوحدات القادمة).
 *
 * القواعد المطبقة: Cache::lock + DB::transaction + RuntimeException + Log::error
 * منع الحذف الناعم: وحدة مستخدمة في أي مستند/حركة لا تُحذف، تُعطّل بدل ذلك.
 */
class UnitService
{
    private const LOCK_KEY = 'unit_write_lock';
    /* أقفال بتوقّع الانتظار بدل الرفض الفوري — انظر SalesInvoiceService */
    private const LOCK_TTL  = 60;
    private const LOCK_WAIT = 15;
    private const PAGE_SIZE = 100;

    /** الجداول التي تستهلك الوحدة (فحص ما قبل الحذف) */
    private const USAGE_TABLES = [
        PurchaseInvoiceDetail::class    => 'فواتير الشراء',
        PurchaseReturnDetail::class     => 'مردودات المشتريات',
        SalesInvoiceDetail::class       => 'فواتير البيع',
        SalesReturnDetail::class        => 'مردودات المبيعات',
        InventoryMovementDetail::class  => 'حركات المخزون',
    ];

    // =========================================================
    // READ (قوائم — بلا كتابة، لا حاجة لقفل)
    // =========================================================

    /**
     * قائمة الوحدات: بحث Prefix + Pagination + limit 100.
     */
    public function list(?string $search, int $page = 1): LengthAwarePaginator
    {
        $query = Unit::query()
            ->orderBy('UnitID', 'asc');

        if ($search !== null && $search !== '') {
            $query->where('UnitName', 'like', "{$search}%");
        }

        return $query->paginate(self::PAGE_SIZE, ['*'], 'page', max($page, 1));
    }

    /**
     * القائمة الكاملة (بدون فلاتر) — تستخدمها الطباعة والتصدير.
     */
    public function allForView()
    {
        return Unit::orderBy('UnitID', 'asc')->get();
    }

    // =========================================================
    // WRITE
    // =========================================================

    public function store(array $data): Unit
    {
        return $this->withWriteLock(function () use ($data) {
            return DB::transaction(function () use ($data) {
                $unit = Unit::create([
                    'UnitName'   => $data['UnitName'],
                    'conversion_factor' => isset($data['conversion_factor']) && (float) $data['conversion_factor'] > 0
                        ? (float) $data['conversion_factor']
                        : 1,
                    'unit_type'  => $data['unit_type'] ?? Unit::TYPE_UNCLASSIFIED,
                    'is_active'  => 1,
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                ]);

                Log::info('Unit created', ['id' => $unit->UnitID, 'name' => $unit->UnitName]);

                return $unit;
            });
        });
    }

    public function update(int $id, array $data): Unit
    {
        return $this->withWriteLock(function () use ($id, $data) {
            return DB::transaction(function () use ($id, $data) {
                $unit = Unit::lockForUpdate()->findOrFail($id);

                $unit->update([
                    'UnitName'   => $data['UnitName'],
                    'conversion_factor' => isset($data['conversion_factor']) && (float) $data['conversion_factor'] > 0
                        ? (float) $data['conversion_factor']
                        : 1,
                    'unit_type'  => $data['unit_type'] ?? $unit->unit_type ?? Unit::TYPE_UNCLASSIFIED,
                    'updated_by' => auth()->id(),
                ]);

                return $unit;
            });
        });
    }

    /**
     * حذف مع منع ناعم: وحدة مستخدمة في مستندات/حركات لا تُحذف.
     *
     * @throws \RuntimeException برسالة عربية مفهومة (422 في الـ Controller)
     */
    public function delete(int $id): void
    {
        $this->withWriteLock(function () use ($id) {
            DB::transaction(function () use ($id) {
                $unit = Unit::lockForUpdate()->findOrFail($id);

                foreach (self::USAGE_TABLES as $modelClass => $label) {
                    $inUse = $modelClass::query()->where('unit_id', $id)->exists();

                    if ($inUse) {
                        throw new \RuntimeException(
                            "لا يمكن حذف الوحدة \"{$unit->UnitName}\" لأنها مستخدمة في {$label}. "
                            . 'يمكنك تعطيلها بدلاً من ذلك.'
                        );
                    }
                }

                $unit->delete();

                Log::info('Unit deleted', ['id' => $id]);
            });
        });
    }

    public function toggleStatus(int $id): Unit
    {
        return $this->withWriteLock(function () use ($id) {
            return DB::transaction(function () use ($id) {
                $unit = Unit::lockForUpdate()->findOrFail($id);

                $unit->update([
                    'is_active'  => ! $unit->is_active,
                    'updated_by' => auth()->id(),
                ]);

                return $unit;
            });
        });
    }

    // =========================================================
    // WRITE LOCK (نمط الوحدة المرجعية)
    // =========================================================

    private function withWriteLock(callable $callback)
    {
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_TTL);

        try {
            // انتظار محدود بدل الرفض الفوري (تعدد المستخدمين).
            $lock->block(self::LOCK_WAIT);
        } catch (LockTimeoutException $e) {
            throw new \RuntimeException('عملية أخرى على الوحدات قيد التنفيذ — حاول بعد لحظات', 0, $e);
        }

        try {
            return $callback();
        } catch (\Throwable $e) {
            Log::error('Unit operation failed', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            throw $e;
        } finally {
            $lock->release();
        }
    }
}
