<?php

namespace App\Reports;

use App\Reports\Contracts\Report;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * محرّك التقارير — الطبقة الوسطى بين الـ Controller والتقارير.
 *
 * المسؤوليات:
 *  - التحقق من الفلاتر الواردة (فقط المفاتيح المصرّح بها في تعريف التقرير).
 *  - فرض قاعدة: لا بيانات قبل إدخال الفلاتر الإلزامية (required).
 *  - تنفيذ التقرير عبر العقد الموحّد.
 *  - توحيد شكل الإرجاع: rows + totals + columns + pagination.
 */
class ReportEngine
{
    /**
     * تنفيذ تقرير بمفتاحه على فلاتر الطلب الخام.
     *
     * @param  array<string, mixed> $rawFilters فلاتر من الطلب (غير موثوقة)
     * @param  bool $all طبقة الطباعة/التصدير: تلغي ترقيم الصفحة وتمشي التقرير على كل الصفوف
     *                  (حتى حدّ reports.export_max_rows) عبر فلتر مخفي _all
     * @return array{
     *   rows: array<int, array<string, mixed>>,
     *   totals: array<string, float>,
     *   columns: array<int, array<string, mixed>>,
     *   meta: array<string, mixed>
     * }
     *
     * @throws InvalidArgumentException إذا كان المفتاح غير مسجل
     */
    public static function execute(string $key, array $rawFilters, bool $all = false): array
    {
        $report = ReportRegistry::get($key);
        if ($report === null) {
            throw new \InvalidArgumentException("التقرير غير مسجّل: {$key}");
        }
        $filters = self::sanitizeFilters($report, $rawFilters);

        // قاعدة: لا بيانات قبل إدخال الفلاتر الإلزامية
        $missing = self::missingRequiredFilters($report, $filters);
        if ($missing !== []) {
            return [
                'rows'    => [],
                'totals'  => [],
                'columns' => $report->columns(),
                'meta'    => [
                    'requires_filters' => true,
                    'missing_filters'  => $missing,
                    'message'          => 'حدّد الفلاتر المطلوبة أولاً: ' . implode('، ', $missing),
                ],
            ];
        }

        // B1: الطباعة/التصدير يشملان كل الصفوف — نسقط page ونفعّل _all
        // داخل الفلاتر بعد التنظيف (لأنه مفتاح مخفي لا يحتاج إعلاناً في تعريف التقرير)
        if ($all) {
            unset($filters['page']);
            $filters['_all'] = true;
        }

        $result = $report->run($filters);

        $meta = $result['meta'] ?? [];
        $meta['filter_display'] = self::describeFilters($report, $filters);

        return [
            'rows'     => $result['rows'] ?? [],
            'totals'   => $result['totals'] ?? [],
            // التقرير قد يعدّل أعمدته ديناميكياً حسب الفلاتر
            'columns'  => $result['meta']['columns'] ?? $report->columns(),
            'meta'     => $meta,
        ];
    }

    /**
     * أسماء الفلاتر الإلزامية الغائبة (أو الفارغة).
     *
     * @param  array<string, mixed> $filters
     * @return list<string>
     */
    private static function missingRequiredFilters(Report $report, array $filters): array
    {
        $missing = [];

        foreach ($report->filters() as $filter) {
            if (empty($filter['required']) || ! empty($filter['hidden'])) {
                continue;
            }

            $key = $filter['key'] ?? null;
            if (! $key) {
                continue;
            }

            $value = $filters[$key] ?? null;

            if ($value === null || $value === '' || $value === '0' || $value === 0) {
                $missing[] = (string) ($filter['label'] ?? $key);
            }
        }

        return $missing;
    }

    /**
     * وصف مقروء للفلاتر المطبّقة (لصفحة الطباعة بدل عرض المعرّفات الرقمية).
     *
     * @param  array<string, mixed> $filters
     * @return array<string, string>
     */
    private static function describeFilters(Report $report, array $filters): array
    {
        $out = [];

        try {
            foreach ($report->filters() as $filter) {
                $key = $filter['key'] ?? null;
                if (! $key || empty($filters[$key])) {
                    continue;
                }

                $value = $filters[$key];

                if ($key === 'account_parent' && $value === 'all') {
                    $out[$key] = 'كل الحسابات التفصيلية';
                    continue;
                }

                $source = $filter['source'] ?? match ($filter['type'] ?? '') {
                    'account' => 'accounts',
                    'item'    => 'items',
                    'invoice' => 'purchaseInvoices',
                    default   => '',
                };

                $out[$key] = self::describeValue($source, (string) $value);
            }
        } catch (\Throwable $e) {
            // الوصف تحسين للعرض فقط — لا يُفشل التقرير
            return [];
        }

        return $out;
    }

    private static function describeValue(string $source, string $value): string
    {
        return match ($source) {
            'accounts' => (function () use ($value) {
                $row = DB::table('characcount')
                    ->where('accountID', (int) $value)
                    ->first(['accCode', 'accName']);
                return $row ? trim(($row->accCode ?? '') . ' - ' . ($row->accName ?? '')) : $value;
            })(),
            'items' => (string) (DB::table('items')->where('itemID', (int) $value)->value('itemName2') ?? $value),
            'coins' => (function () use ($value) {
                $row = DB::table('coins')->where('coinsID', (int) $value)->first(['coinsName', 'coinsCode']);
                return $row ? trim(($row->coinsName ?? '') . ' (' . ($row->coinsCode ?? '') . ')') : $value;
            })(),
            'customers' => (string) (DB::table('customers')->where('CustomersID', (int) $value)->value('CustomersName2') ?? $value),
            'suppliers' => (string) (DB::table('suppliers')->where('supID', (int) $value)->value('supName') ?? $value),
            'voucherTypes' => match ($value) {
                '1' => 'سندات القبض',
                '2' => 'سندات الصرف',
                default => $value,
            },
            'paymentMethodsSales', 'paymentMethodsPurchases' => match ($value) {
                '1' => 'آجل',
                '2' => 'نقد',
                '3' => 'بنك / محفظة / صراف',
                '4' => 'شبكة',
                default => $value,
            },
            default => $value,
        };
    }

    /**
     * تنظيف الفلاتر: يقبل فقط المفاتيح المعرّفة في التقرير
     * ويحوّل القيم إلى أنواع آمنة حسب نوع الفلتر.
     *
     * @return array<string, mixed>
     */
    public static function sanitizeFilters(Report $report, array $raw): array
    {
        $allowed = [];

        // مفتاح التقسيم (page) مسموح دائماً — لا يحتاج إعلاناً في تعريف التقرير
        if (isset($raw['page']) && $raw['page'] !== '' && $raw['page'] !== null) {
            $allowed['page'] = max(1, (int) $raw['page']);
        }

        foreach ($report->filters() as $filter) {
            $key = $filter['key'] ?? null;

            if (!$key) {
                continue;
            }

            $type = $filter['type'] ?? 'text';
            $value = $raw[$key] ?? null;

            // القيم غير المفردة (مصفوفات/كائنات) لا تُحوَّل إطلاقاً — تُتجاهل
            if (!is_scalar($value)) {
                continue;
            }

            // القيمة الفارغة تُسقَط (لا يُطبَّق الفلتر) — إلا للحقول الخفية (توافق خلفي)
            if (($value === null || $value === '') && empty($filter['hidden'])) {
                continue;
            }

            $allowed[$key] = self::castValue($type, $value);
        }

        return $allowed;
    }

    /**
     * تحويل قيمة الفلتر حسب نوعه.
     *
     * القاعدة: select أو text يبقى نصاً دائماً ولا يُحوَّل إلى int،
     * و number أو money يُحوَّل إلى float.
     */
    private static function castValue(string $type, mixed $value): mixed
    {
        return match ($type) {
            'number', 'money' => (float) $value,
            // date / select / text / account / item تبقى نصاً دائماً —
            // والأمان يتحقق في التقرير نفسه عبر Eloquent bindings
            default => trim((string) $value),
        };
    }
}
