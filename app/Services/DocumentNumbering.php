<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * مُصدِر أرقام المستندات الذرّي (بديل نمط MAX+1 — الفحص F-17).
 *
 * كيف يعمل:
 *  1) عند أول استخدام لكل مفتاح يُهيأ العداد من أعلى رقم قائم في الجدول
 *     (لضمان التوافق مع البيانات الحالية دون تكرار أرقام).
 *  2) ثم يُرفع العداد داخل معاملة مع lockForUpdate على صف العداد نفسه —
 *     أمان مطلق على مستوى قاعدة البيانات حتى لو تعددت الخوادم أو تعطل
 *     مخزن الكاش (النمط القديم كان يعتمد على Cache::lock وحده).
 *  3) العداد لا يتناقص أبداً: حذف آخر فاتورة لا يُعيد استخدام رقمها.
 *
 * الاستخدام:
 *   DocumentNumbering::allocate('sales_invoices');          // 1, 2, 3 ...
 */
class DocumentNumbering
{
    /**
     * صدّر الرقم التالي مع ضمان عدم التصادم مع الصفوف المدرجة خارج العداد
     * (بيانات مستوردة/يدوية/صفوف أُدخلت مباشرة قبل تهيئة العداد).
     *
     * المسار السريع O(1): فحص فهرس فريد للرقم المقترح فقط.
     * المسار البطيء (نادر): إعادة تهيئة العداد من أعلى رقم رقمي في الجدول.
     *
     * يبقى ذرّياً: كله داخل معاملة مع lockForUpdate على صف العداد نفسه.
     */
    public static function allocateSynced(string $docKey): int
    {
        $docKey = trim($docKey);

        if ($docKey === '') {
            throw new RuntimeException('مفتاح عداد المستندات فارغ');
        }

        return DB::transaction(function () use ($docKey) {
            $row = DB::table('document_counters')
                ->where('doc_key', $docKey)
                ->lockForUpdate()
                ->first();

            $next = $row === null
                ? null
                : (int) $row->last_number + 1;

            if ($next === null || self::numberExists($docKey, $next)) {
                // الرقم المقترح مستخدم بالفعل (صف خارج العداد) —
                // أعد التهيئة من أعلى رقم رقمي ثم اجتاز أي تصادم متبقٍ.
                $next = self::seedFromTable($docKey) + 1;

                while (self::numberExists($docKey, $next)) {
                    $next++;
                }

                if ($row === null) {
                    DB::table('document_counters')->insert([
                        'doc_key'     => $docKey,
                        'last_number' => $next,
                        'updated_at'  => now(),
                    ]);
                }
            }

            DB::table('document_counters')
                ->where('doc_key', $docKey)
                ->update([
                    'last_number' => $next,
                    'updated_at'  => now(),
                ]);

            return $next;
        });
    }

    /**
     * هل الرقم مستخدَم في جدول المستند المرتبط بالمفتاح؟
     * (فحص مفهرس واحد — يغطي أيضاً الصفوف غير المُرسَلة من نفس المعاملة)
     */
    protected static function numberExists(string $docKey, int $number): bool
    {
        [$table, $column] = self::tableFor($docKey);

        if ($table === null || ! DB::getSchemaBuilder()->hasTable($table)) {
            return false;
        }

        return DB::table($table)
            ->where($column, (string) $number)
            ->exists();
    }

    /**
     * الجدول والعمود المرتبطان بمفتاح العداد (null إن لم يكن مربوطاً).
     */
    protected static function tableFor(string $docKey): ?array
    {
        $map = [
            'sales_invoices'        => ['sales_invoices', 'invoice_number'],
            'purchase_invoices'     => ['purchase_invoices', 'invoice_number'],
            'sales_returns'         => ['sales_returns', 'return_number'],
            'purchase_returns'      => ['purchase_returns', 'return_number'],
            'inventory_movements'   => ['inventory_movements', 'display_id'],
            'sorting_documents'     => null, // رقم الفرز مخزّن بصيغة SORT-000123 داخل document_number — لا فحص مباشر
        ];

        return $map[$docKey] ?? null;
    }

    /**
     * صدّر الرقم التالي للمفتاح المطلوب (ذرّي وغير قابل للتراجع).
     */
    public static function allocate(string $docKey): int
    {
        $docKey = trim($docKey);

        if ($docKey === '') {
            throw new RuntimeException('مفتاح عداد المستندات فارغ');
        }

        return DB::transaction(function () use ($docKey) {
            // إنشاء صف العداد عند أول استخدام مع تهيئته من أعلى رقم قائم
            $row = DB::table('document_counters')
                ->where('doc_key', $docKey)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                $seed = self::seedFromTable($docKey);

                // أول إصدار: العداد يخزّن الرقم المُصدَر نفسه (لا الرقم السابق
                // له) — وإلا تعاد نفس العدد في الإصدار التالي.
                DB::table('document_counters')->insert([
                    'doc_key'     => $docKey,
                    'last_number' => $seed + 1,
                    'updated_at'  => now(),
                ]);

                return $seed + 1;
            }

            $next = (int) $row->last_number + 1;

            DB::table('document_counters')
                ->where('doc_key', $docKey)
                ->update([
                    'last_number' => $next,
                    'updated_at'  => now(),
                ]);

            return $next;
        });
    }

    /**
     * تهيئة العداد من أعلى رقم موجود في جدول المستند المرتبط بالمفتاح.
     * تُرجع 0 إذا كان الجدول فارغاً أو المفتاح غير مربوط بجدول.
     */
    protected static function seedFromTable(string $docKey): int
    {
        $map = [
            'sales_invoices'        => ['sales_invoices', 'invoice_number'],
            'purchase_invoices'     => ['purchase_invoices', 'invoice_number'],
            'sales_returns'         => ['sales_returns', 'return_number'],
            'purchase_returns'      => ['purchase_returns', 'return_number'],
            /*
             * حركات المخزون: display_id قد يحمل قيماً غير رقمية (بيانات
             * مستوردة/قديمة مثل 'QA1') — CAST(... AS UNSIGNED) يتجاهلها
             * بأمان (تعامل معاملة 0) فلا يولد العداد رقماً مصادماً معها.
             */
            'inventory_movements'   => ['inventory_movements', 'display_id'],
            /*
             * مستندات الفرز: الرقم داخل document_number بصيغة SORT-000123؛
             * نستخرج الجزء الرقمي فقط من صفوف SORT ثم نأخذ MAX له.
             */
            'sorting_documents'     => ['inventory_movements',
                "CASE WHEN document_number LIKE 'SORT-%' THEN SUBSTRING(document_number, 6) END"],
        ];

        if (! isset($map[$docKey])) {
            return 0;
        }

        [$table, $column] = $map[$docKey];

        if (! DB::getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        $max = DB::table($table)
            ->selectRaw("CAST(MAX(CAST({$column} AS UNSIGNED)) AS UNSIGNED) as max_num")
            ->value('max_num');

        return (int) ($max ?? 0);
    }
}
