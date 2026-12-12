<?php

namespace App\Services\Inventory;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * أقفال موحّدة لعمليات المخزون (F-4 / F-5).
 * ---------------------------------------------------------
 * المشكلة المثبتة: بيع + فرز متزامنان أنتجا رصيداً سالباً، وفرزان
 * متزامنان استهلكا الدفعة نفسها مرتين. السبب أن الحماية كانت أقفال
 * Cache فقط، وهي لا ترى عمليات أخرى لم تصل إلى تلك النقطة بعد، ولا
 * تمنع قراءة snapshot قديمة داخل REPEATABLE READ.
 *
 * الحل هنا:
 *  1) قفل قاعدة بيانات حقيقي (MySQL GET_LOCK) — لكل مجموعة
 *     (صنف/مخزن) على حدة، لا قفل عام. الأسماء مرتّبة أبجدياً دائماً
 *     لتقليل Deadlock.
 *  2) القفل يُحجز قبل بدء المعاملة ويُحرَّر بعد انتهائها (finally).
 *  3) إعادة محاولة محدودة (3) عند Deadlock (1213) أو Lock wait
 *     timeout (1205) — المعاملة تُعاد كاملة فلا تُترك بيانات ناقصة.
 *  4) القراءات الحسّاسة داخل المعاملة تستخدم lockForUpdate
 *     (batchRemainingMap) فترى آخر التغييرات المثبّتة لا snapshot قديمة.
 *
 * ملاحظة: الأقفال المسماة في MySQL مرتبطة بالاتصال. المشروع يستخدم
 * اتصالاً واحداً (بلا read/write split) فالعملية آمنة.
 */
class InventoryLockService
{
    public const PREFIX        = 'erp_inv:';
    public const WAIT_SECONDS  = 20;
    public const MAX_ATTEMPTS  = 3;

    /**
     * مفاتيح المجموعات من صفوف فيها item_id / warehouse_id.
     *
     * @param  iterable<array<string, mixed>>  $rows
     * @return list<string>
     */
    public static function groupKeys(iterable $rows): array
    {
        $keys = [];

        foreach ($rows as $row) {
            $itemId      = (int) ($row['item_id'] ?? 0);
            $warehouseId = (int) ($row['warehouse_id'] ?? 0);

            if ($itemId <= 0 || $warehouseId <= 0) {
                continue;
            }

            $keys[] = 'stock:' . $itemId . ':' . $warehouseId;
        }

        return array_values(array_unique($keys));
    }

    /**
     * تنفيذ عملية تحت قفل قاعدة البيانات وإعادة المحاولة عند Deadlock.
     *
     * @param  list<string>  $keys
     * @return mixed
     */
    public static function withLock(array $keys, Closure $callback, int $attempts = self::MAX_ATTEMPTS)
    {
        $keys = array_values(array_unique(array_filter(array_map('strval', $keys))));
        sort($keys, SORT_STRING);

        $acquired = [];

        try {
            foreach ($keys as $key) {
                $name = self::PREFIX . $key;
                $row  = DB::selectOne('SELECT GET_LOCK(?, ?) AS l', [$name, self::WAIT_SECONDS]);

                if (!$row || (int) $row->l !== 1) {
                    throw new RuntimeException(
                        'عملية مخزون أخرى على نفس الصنف/المخزن قيد التنفيذ — حاول بعد لحظات',
                        409
                    );
                }

                $acquired[] = $name;
            }

            return self::retryOnDeadlock($callback, $attempts);
        } finally {
            foreach (array_reverse($acquired) as $name) {
                try {
                    DB::select('SELECT RELEASE_LOCK(?)', [$name]);
                } catch (\Throwable $e) {
                    Log::warning('Inventory lock release failed', [
                        'lock'    => $name,
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * @return mixed
     */
    public static function retryOnDeadlock(Closure $callback, int $attempts = self::MAX_ATTEMPTS)
    {
        $attempt = 1;

        while (true) {
            try {
                return $callback();
            } catch (\Throwable $e) {
                if ($attempt >= $attempts || !self::isRetryable($e)) {
                    throw $e;
                }

                Log::warning('Inventory operation retried after deadlock', [
                    'attempt' => $attempt,
                    'message' => $e->getMessage(),
                ]);

                usleep(150000 * $attempt);
                $attempt++;
            }
        }
    }

    private static function isRetryable(\Throwable $e): bool
    {
        if ($e instanceof QueryException) {
            $code = $e->errorInfo[1] ?? null;

            return in_array((int) $code, [1205, 1213], true);
        }

        $message = $e->getMessage();

        return str_contains($message, 'Deadlock found')
            || str_contains($message, 'Lock wait timeout');
    }
}
