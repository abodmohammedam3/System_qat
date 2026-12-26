<?php

namespace App\Reports\Purchases;

use App\Models\Accounting\Coin;
use App\Reports\Contracts\Report;
use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * تقرير ملخص التوزيع — النسخة التحليلية المجمّعة للتوزيع.
 *
 * التجميع: (اليوم × العميل × فاتورة الشراء × النوع × وحدة التوزيع)
 * بحيث تظهر لكل مجموعة: من أُوزِّع، ومن أي فاتورة شراء أُخذ،
 * وبأي نوع ووحدة (حبة/كيلو/جرام...) — فتكون الكمية مفهومة دائماً
 * بسياق وحدتها.
 *
 * المعادلات الموثقة (منهج DashboardService::distributionDaily):
 *
 *  1) العملة: sale_price محفوظ بعملة فاتورة الشراء الأصلية، فالأساس =
 *       (total أو quantity × sale_price) × exchange_rate
 *     (نمط recalculateTotals الموثق في Services).
 *
 *  2) التحويل للسعودي = الأساس ÷ سعر صرف RSA من coins
 *     (coinsSystem = 1 هو اليمني بسعر 1).
 *
 *  3) الوزن بالكيلو: سلسلة lot_source_detail_id حتى أول دفعة دخول بوحدة
 *     كيلو، بمعامل تراكمي = كمية الدفعة ÷ كمية الأصل، وحصة الصف =
 *     كمية التوزيع ÷ كمية الدفعة × وزن الدفعة بالكيلو.
 *
 * الفلاتر: الصنف، العميل، رقم فاتورة الشراء (بحث جزئي)، التاريخ من/إلى.
 *
 * إضافة التقرير = هذا الـ class + سطر واحد في ReportRegistry::REGISTRY.
 */
class DistributionSummaryReport implements Report
{
    private const PER_PAGE = 50;

    /** عمق أقصى لسلسلة الفرز (نفس حد DashboardService::weightInKg) */
    private const MAX_LOT_DEPTH = 20;

    /** كاش صفوف تفاصيل حركة المخزون لكل تنفيذ (يمنع تكرار الاستعلام لكل مجموعة/دفعة) */
    private array $detailRows = [];

    /** كاش وزن الدفعة بالكيلو لكل movement_detail_id */
    private array $batchKgMemo = [];

    private function groupKey(string $date, int $customerId, string $invoice, int $typeId, int $unitId): string
    {
        return $date . '|' . $customerId . '|' . $invoice . '|' . $typeId . '|' . $unitId;
    }

    public function key(): string
    {
        return 'distribution-summary';
    }

    public function title(): string
    {
        return 'ملخص التوزيع';
    }

    public function description(): string
    {
        return 'إجماليات التوزيع لكل عميل وفاتورة شراء ونوع ووحدة: الكميات والإجماليات بعملة النظام (' . Money::systemCode() . ') وبالسعودي والوزن بالكيلو';
    }

    public function icon(): string
    {
        return 'collection';
    }

    public function category(): string
    {
        return 'purchases';
    }

    public function filters(): array
    {
        return [
            [
                'key' => 'item_id',
                'label' => 'الصنف',
                'type' => 'item',
                'source' => 'items',
                'col' => 'col-md-3',
            ],
            [
                // نافذة اختيار العملاء المنبثقة (picker الحسابات بتقييد customers) —
                // القيمة المعادة accountID، والربط عبر customers.accountID.
                'key' => 'customer_account',
                'label' => 'العميل',
                'type' => 'account',
                'mode' => 'all',
                'source' => 'accounts',
                'restrict' => 'customers',
                'placeholder' => 'اكتب أو اضغط Enter لاختيار العميل...',
                'col' => 'col-md-3',
            ],
            [
                // نافذة اختيار الفواتير المنبثقة (نوع invoice في الواجهة)
                'key' => 'purchase_invoice',
                'label' => 'فاتورة الشراء',
                'type' => 'invoice',
                'source' => 'purchaseInvoices',
                'col' => 'col-md-2',
            ],
            [
                'key' => 'date_from',
                'required' => true,
                'label' => 'من تاريخ',
                'type' => 'date',
                'col' => 'col-md-2',
            ],
            [
                'key' => 'date_to',
                'required' => true,
                'label' => 'إلى تاريخ',
                'type' => 'date',
                'col' => 'col-md-2',
            ],
            [
                'key' => 'type_id',
                'label' => 'نوع القات',
                'type' => 'select',
                'source' => 'types',
                'col' => 'col-md-2',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'date',             'label' => 'التاريخ',           'type' => 'date'],
            ['key' => 'customer_name',    'label' => 'العميل',            'type' => 'text'],
            ['key' => 'purchase_invoice', 'label' => 'فاتورة الشراء',      'type' => 'text'],
            ['key' => 'type_name',        'label' => 'النوع',             'type' => 'text'],
            ['key' => 'unit_name',        'label' => 'وحدة الكمية',        'type' => 'text'],
            ['key' => 'lines_count',      'label' => 'عدد السطور',        'type' => 'number', 'footer' => 'sum'],
            ['key' => 'quantity',         'label' => 'الكمية',            'type' => 'number'],
            ['key' => 'total_base',       'label' => 'الإجمالي (' . Money::systemCode() . ')',  'type' => 'money',  'footer' => 'sum'],
            ['key' => 'total_sar',        'label' => 'الإجمالي (سعودي)',   'type' => 'money',  'footer' => 'sum', 'color' => 'green'],
            ['key' => 'weight_kg',        'label' => 'الوزن (كجم)',        'type' => 'number'],
            ['key' => 'invoiced_lines',   'label' => 'سطور مفوترة',       'type' => 'number'],
            ['key' => 'avg_price',        'label' => 'متوسط السعر',       'type' => 'money'],
        ];
    }

    /**
     * شروط الفلاتر المشتركة (تاريخ/صنف/عميل/فاتورة) — تُطبق على كل الاستعلامات.
     *
     * @param  Builder  $q
     * @return Builder
     */
    private function applyFilters($q, int $itemId, int $customerId, string $invoice, string $dateFrom, string $dateTo, int $typeId = 0)
    {
        return $q
            ->when($itemId > 0, fn ($qq) => $qq
                ->join('inventory_movement_details as imd', 'imd.movement_detail_id', '=', 'dd.movement_detail_id')
                ->where('imd.item_id', $itemId))
            // فلتر العميل: القيمة accountID من نافذة الاختيار → customers.accountID
            ->when($customerId > 0, fn ($qq) => $qq
                ->join('customers as c', 'c.CustomersID', '=', 'dd.customer_id')
                ->where('c.accountID', $customerId))
            // فلتر الفاتورة: القيمة invoice_number الكاملة من نافذة الاختيار
            ->when($invoice !== '', fn ($qq) => $qq->where('pi.invoice_number', $invoice))
            ->when($typeId > 0, fn ($qq) => $qq->where('dd.type_id', $typeId))
            ->when($dateFrom !== '', fn ($qq) => $qq->where('d.distribution_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($qq) => $qq->where('d.distribution_date', '<=', $dateTo));
    }

    public function run(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $itemId = (int) ($filters['item_id'] ?? 0);
        // الفلتر الآن بحساب العميل (accountID من نافذة الاختيار) —
        // التحويل لـ CustomersID يتم داخل applyFilters عبر جدول customers.
        $customerId = (int) ($filters['customer_account'] ?? 0);
        $invoice = trim((string) ($filters['purchase_invoice'] ?? ''));
        $typeId = (int) ($filters['type_id'] ?? 0);
        $dateFrom = (string) ($filters['date_from'] ?? '');
        $dateTo = (string) ($filters['date_to'] ?? '');

        $sarRate = $this->sarExchangeRate();

        // ── 1) مفاتيح التجميع (يوم × عميل × فاتورة × نوع × وحدة) ────────
        // استعلام مجمّع واحد خفيف — تفاصيل الدفعات تُحل فقط لصفحات العرض.
        $grouped = DB::table('distribution_details as dd')
            ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
            ->leftJoin('purchase_invoices as pi', 'pi.purchase_invoice_id', '=', 'dd.purchase_invoice_id')
            ->leftJoin('type as t', 't.id', '=', 'dd.type_id')
            ->leftJoin('units as u', 'u.UnitID', '=', 'dd.unit_id');

        $grouped = $this->applyFilters($grouped, $itemId, $customerId, $invoice, $dateFrom, $dateTo, $typeId);

        $grouped = $grouped
            ->groupByRaw("d.distribution_date, dd.customer_id, COALESCE(pi.invoice_number, ''), dd.type_id, dd.unit_id, COALESCE(t.name, '—'), COALESCE(u.UnitName, '—')")
            ->orderByDesc('d.distribution_date')
            ->orderBy('dd.customer_id')
            ->selectRaw('d.distribution_date as dist_date, dd.customer_id')
            ->selectRaw("COALESCE(pi.invoice_number, '') as invoice_number")
            ->selectRaw("COALESCE(t.name, '—') as type_name")
            ->selectRaw("COALESCE(u.UnitName, '—') as unit_name")
            ->selectRaw('COALESCE(dd.type_id, 0) as type_id')
            ->selectRaw('COALESCE(dd.unit_id, 0) as unit_id')
            ->selectRaw('COUNT(*) as lines_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN dd.quantity_base > 0 THEN dd.quantity_base ELSE dd.quantity END), 0) as qty_sum')
            ->selectRaw('COALESCE(SUM(CASE WHEN dd.total > 0 THEN dd.total ELSE dd.quantity * dd.sale_price END), 0) as fc_sum')
            ->selectRaw('SUM(CASE WHEN dd.sales_invoice_id IS NOT NULL THEN 1 ELSE 0 END) as invoiced_lines');

        $totalCount = (int) (DB::query()
            ->fromSub(clone $grouped, 'g')
            ->selectRaw('COUNT(*) as c')
            ->first()->c ?? 0);

        // ── 2) الإجمالي الكلي (كل النتائج المطابقة — ليس الصفحة فقط) ────
        $grand = DB::query()
            ->fromSub(clone $grouped, 'g')
            ->selectRaw('COALESCE(SUM(lines_count), 0) as total_lines')
            ->selectRaw('COALESCE(SUM(invoiced_lines), 0) as invoiced')
            ->first();

        // إجمالي العملة المحلية لكل الصفوف المطابقة (وليس الصفحة الحالية فقط)
        $grandBaseQuery = DB::table('distribution_details as dd')
            ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
            ->leftJoin('purchase_invoices as pi', 'pi.purchase_invoice_id', '=', 'dd.purchase_invoice_id');
        $grandBaseQuery = $this->applyFilters($grandBaseQuery, $itemId, $customerId, $invoice, $dateFrom, $dateTo);
        $grandBaseRow = $grandBaseQuery
            ->selectRaw('COALESCE(SUM((CASE WHEN dd.total > 0 THEN dd.total ELSE dd.quantity * dd.sale_price END) * COALESCE(pi.exchange_rate, 1)), 0) as base_sum')
            ->first();
        $grandBase = (float) ($grandBaseRow->base_sum ?? 0);

        $perPage = ! empty($filters['_all'])
            ? max(1, min($totalCount ?: 1, (int) config('reports.export_max_rows', 50000)))
            : self::PER_PAGE;
        $lastPage = max(1, (int) ceil($totalCount / $perPage));
        $page = min($page, $lastPage);

        $groups = $grouped
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        // ── 3) أسماء العملاء لهذه الصفحة ────────────────────────────────
        $customerIds = $groups->pluck('customer_id')->unique()->filter()->values()->all();
        $customerNames = $customerIds === [] ? collect() : DB::table('customers')
            ->whereIn('CustomersID', $customerIds)
            ->pluck('CustomersName2', 'CustomersID');

        // ── 3-ب) إجماليات (الأساس + العملة الأصلية) لكل مجموعة في استعلام واحد ──
        $baseSums = [];
        if ($groups->isNotEmpty()) {
            $bq = DB::table('distribution_details as dd')
                ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
                ->leftJoin('purchase_invoices as pi', 'pi.purchase_invoice_id', '=', 'dd.purchase_invoice_id');

            $bq = $this->applyFilters($bq, $itemId, $customerId, $invoice, $dateFrom, $dateTo, $typeId);

            $bq->groupByRaw("d.distribution_date, dd.customer_id, COALESCE(pi.invoice_number, ''), COALESCE(dd.type_id, 0), COALESCE(dd.unit_id, 0)")
                ->selectRaw('d.distribution_date as dist_date, dd.customer_id')
                ->selectRaw("COALESCE(pi.invoice_number, '') as invoice_number")
                ->selectRaw('COALESCE(dd.type_id, 0) as type_id')
                ->selectRaw('COALESCE(dd.unit_id, 0) as unit_id')
                ->selectRaw('COALESCE(SUM((CASE WHEN dd.total > 0 THEN dd.total ELSE dd.quantity * dd.sale_price END) * COALESCE(pi.exchange_rate, 1)), 0) as base_sum')
                ->selectRaw('COALESCE(SUM(CASE WHEN dd.total > 0 THEN dd.total ELSE dd.quantity * dd.sale_price END), 0) as fc_sum');

            foreach ($bq->get() as $b) {
                $baseSums[$this->groupKey(
                    (string) $b->dist_date,
                    (int) $b->customer_id,
                    (string) $b->invoice_number,
                    (int) $b->type_id,
                    (int) $b->unit_id
                )] = [(float) $b->base_sum, (float) $b->fc_sum];
            }
        }

        // ── 4) صفوف العرض (الأساس + الوزن لكل مجموعة على حدة) ───────────
        $rows = [];
        $pageBaseSum = 0.0;
        $this->detailRows = [];
        $this->batchKgMemo = [];

        foreach ($groups as $g) {
            $groupDate = (string) $g->dist_date;

            $key = $this->groupKey(
                $groupDate,
                (int) $g->customer_id,
                (string) ($g->invoice_number ?? ''),
                (int) $g->type_id,
                (int) $g->unit_id
            );

            [$baseSum, $fcSum] = $baseSums[$key] ?? [0.0, 0.0];

            $pageBaseSum += $baseSum;

            $qtySum = (float) $g->qty_sum;
            $linesCnt = (int) $g->lines_count;
            $totalSar = $sarRate > 0 ? $baseSum / $sarRate : 0.0;
            $avgPrice = $qtySum > 0 ? $fcSum / $qtySum : 0.0;

            $kg = $this->weightKgForGroup(
                $groupDate,
                (int) $g->customer_id,
                (string) ($g->invoice_number ?? ''),
                (int) $g->type_id,
                (int) $g->unit_id,
                $itemId, $customerId, $invoice, $dateFrom, $dateTo
            );

            $rows[] = [
                'id' => $groupDate.'-'.(int) $g->customer_id.'-'.($g->invoice_number ?? '').'-'.(int) $g->type_id.'-'.(int) $g->unit_id,
                'date' => Carbon::parse($groupDate)->format('Y-m-d'),
                'customer_name' => (string) ($customerNames[(int) $g->customer_id] ?? '—'),
                'purchase_invoice' => ($g->invoice_number ?? '') !== '' ? $g->invoice_number : '—',
                'type_name' => (string) ($g->type_name ?? '—'),
                'unit_name' => (string) ($g->unit_name ?? '—'),
                'lines_count' => $linesCnt,
                'quantity' => round($qtySum, 3),
                'total_base' => round($baseSum, 2),
                'total_sar' => round($totalSar, 2),
                'weight_kg' => $kg !== null ? round($kg, 3) : null,
                'invoiced_lines' => (int) $g->invoiced_lines,
                'avg_price' => round($avgPrice, 4),
            ];
        }

        return [
            'rows' => $rows,
            'totals' => [
                'lines_count' => (int) ($grand->total_lines ?? 0),
                'total_base' => round($grandBase, 2),
                'total_sar' => round($sarRate > 0 ? $grandBase / $sarRate : 0.0, 2),
                // ملاحظة: الكمية/الوزن عمداً ليست في totals — لا يصح جمع
                // وحدات مختلفة (حبة/كيلو/جرام) في رقم واحد، والوحدة ظاهرة
                // في عمودها بكل صف (وقيم null تظهر 0.00 في شرائح KPI).
            ],
            'meta' => [
                'sar_rate' => $sarRate,
                'pagination' => [
                    'current_page' => $page,
                    'last_page' => $lastPage,
                    'per_page' => $perPage,
                    'total' => $totalCount,
                ],
            ],
        ];
    }

    // ════════════
    //  أدوات المعادلات الموثقة (منهج DashboardService)
    // ════════════

    /**
     * سعر صرف الريال السعودي (coinsCode = 'SAR' مع توافق خلفي 'RSA') — نفس DashboardService::sarExchangeRate().
     */
    private function sarExchangeRate(): float
    {
        return (float) (Coin::query()
            ->whereIn('coinsCode', ['SAR', 'RSA'])
            ->orderByRaw("CASE WHEN coinsCode = 'SAR' THEN 0 ELSE 1 END")
            ->value('coinsExchangeRate') ?: 0);
    }

    /**
     * قيود هوية المجموعة (يوم × عميل × فاتورة × نوع × وحدة) — null-safe
     * عبر COALESCE لنفس تعبير التجميع.
     */
    private function groupIdentity(
        $q,
        string $date,
        int $customerId,
        string $invoice,
        int $typeId,
        int $unitId
    ) {
        return $q
            ->whereDate('d.distribution_date', $date)
            ->where('dd.customer_id', $customerId)
            ->whereRaw('COALESCE(dd.type_id, 0) = ?', [$typeId])
            ->whereRaw('COALESCE(dd.unit_id, 0) = ?', [$unitId])
            ->whereRaw("COALESCE(pi.invoice_number, '') = ?", [$invoice]);
    }

    /**
     * مجموع (بالأساس + بالعملة الأجنبية) لمجموعة واحدة.
     *
     * الأساس لكل صف = (total أو quantity×sale_price) × exchange_rate لفاتورة الشراء.
     *
     * @return array{0: float, 1: float} [baseSum, fcSum]
     */
    private function baseSumForGroup(
        string $date,
        int $customerId,
        string $invoice,
        int $typeId,
        int $unitId,
        int $itemId,
        int $customerIdFilter,
        string $invoiceFilter,
        string $dateFrom,
        string $dateTo
    ): array {
        $q = DB::table('distribution_details as dd')
            ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
            ->leftJoin('purchase_invoices as pi', 'pi.purchase_invoice_id', '=', 'dd.purchase_invoice_id');

        $q = $this->applyFilters($q, $itemId, $customerIdFilter, $invoiceFilter, $dateFrom, $dateTo);
        $q = $this->groupIdentity($q, $date, $customerId, $invoice, $typeId, $unitId);

        $rows = $q
            ->selectRaw('CASE WHEN dd.total > 0 THEN dd.total ELSE dd.quantity * dd.sale_price END as line_fc')
            ->selectRaw('COALESCE(pi.exchange_rate, 1) as rate')
            ->get();

        $base = 0.0;
        $fc = 0.0;

        foreach ($rows as $r) {
            $lineFc = (float) $r->line_fc;
            $fc += $lineFc;
            $base += $lineFc * (float) $r->rate;
        }

        return [$base, $fc];
    }

    /**
     * الوزن بالكيلو لمجموعة — يجمع حصص الصفوف عبر سلسلة
     * lot_source_detail_id (نفس منطق DashboardService).
     *
     * @return float|null null = بعض الصفوف بلا أساس كيلو
     */
    private function weightKgForGroup(
        string $date,
        int $customerId,
        string $invoice,
        int $typeId,
        int $unitId,
        int $itemId,
        int $customerIdFilter,
        string $invoiceFilter,
        string $dateFrom,
        string $dateTo
    ): ?float {
        $q = DB::table('distribution_details as dd')
            ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
            ->leftJoin('purchase_invoices as pi', 'pi.purchase_invoice_id', '=', 'dd.purchase_invoice_id')
            ->join('inventory_movement_details as md', 'md.movement_detail_id', '=', 'dd.movement_detail_id')
            ->leftJoin('units as mu', 'mu.UnitID', '=', 'md.unit_id');

        $q = $this->applyFilters($q, $itemId, $customerIdFilter, $invoiceFilter, $dateFrom, $dateTo);
        $q = $this->groupIdentity($q, $date, $customerId, $invoice, $typeId, $unitId);

        $rows = $q
            ->select(
                'dd.quantity as dist_qty',
                'md.quantity as batch_qty',
                'md.movement_detail_id',
                'mu.UnitName as batch_unit'
            )
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $total = 0.0;
        $hasUnknown = false;

        foreach ($rows as $r) {
            $batchQty = (float) $r->batch_qty;
            $distQty = (float) $r->dist_qty;

            $batchKg = $this->batchKg((int) $r->movement_detail_id);

            if ($batchKg === null) {
                $hasUnknown = true;

                continue;
            }

            // حصة صف التوزيع من وزن الدفعة الكاملة (تصحيح التضاعف الموثق)
            $share = $batchQty > 0 ? $distQty / $batchQty : 0.0;
            $total += $batchKg * $share;
        }

        return $hasUnknown ? null : $total;
    }

    /**
     * صف تفاصيل حركة المخزون (مع كاش لكل تنفيذ) — استعلام واحد لكل دفعة فريدة.
     */
    private function detailRow(int $movementDetailId): ?object
    {
        if (! array_key_exists($movementDetailId, $this->detailRows)) {
            $this->detailRows[$movementDetailId] = DB::table('inventory_movement_details as d')
                ->leftJoin('units as u', 'u.UnitID', '=', 'd.unit_id')
                ->where('d.movement_detail_id', $movementDetailId)
                ->first(['d.quantity as qty', 'd.lot_source_detail_id as src_id', 'u.UnitName as unit']);
        }

        return $this->detailRows[$movementDetailId];
    }

    /**
     * وزن الدفعة بالكيلو عبر سلسلة lot_source_detail_id
     * — نفس منطق DashboardService::weightInKg() بحد أقصى 20 مستوى،
     * مع كاش للدفعات المتكررة (لا استعلامات متكررة لنفس الدفعة).
     *
     * @return float|null null = لا أساس كيلو
     */
    private function batchKg(int $movementDetailId, int $depth = 0): ?float
    {
        if (array_key_exists($movementDetailId, $this->batchKgMemo)) {
            return $this->batchKgMemo[$movementDetailId];
        }

        if ($depth > self::MAX_LOT_DEPTH) {
            return null;
        }

        $row = $this->detailRow($movementDetailId);

        if (! $row) {
            return $this->batchKgMemo[$movementDetailId] = null;
        }

        $qty = (float) ($row->qty ?? 0);
        $unitName = (string) ($row->unit ?? '');

        if ($this->isKiloUnit($unitName)) {
            return $this->batchKgMemo[$movementDetailId] = $qty;
        }

        if ($this->isGramUnit($unitName)) {
            return $this->batchKgMemo[$movementDetailId] = $qty / 1000;
        }

        $srcId = (int) ($row->src_id ?? 0);

        if ($srcId <= 0) {
            return $this->batchKgMemo[$movementDetailId] = null;
        }

        $src = $this->detailRow($srcId);
        $srcQty = (float) ($src->qty ?? 0);

        if ($srcQty <= 0) {
            return $this->batchKgMemo[$movementDetailId] = null;
        }

        $upstream = $this->batchKg($srcId, $depth + 1);

        if ($upstream === null) {
            return $this->batchKgMemo[$movementDetailId] = null;
        }

        // معامل هذه الخطوة = كمية الدفعة الناتجة ÷ كمية أصلها
        return $this->batchKgMemo[$movementDetailId] = $upstream * ($qty / $srcQty);
    }

    /**
     * تعرف الوحدة الوزنية نصياً — نفس منهج DashboardService::isKiloUnit/isGramUnit
     * (لا عمود رسمي للوحدات الوزنية).
     */
    private function isKiloUnit(string $unitName): bool
    {
        $n = mb_strtolower(trim($unitName));

        return $n !== '' && (
            str_contains($n, 'كيلو') || str_contains($n, 'كجم')
            || $n === 'kg' || str_contains($n, 'kilogram')
        );
    }

    private function isGramUnit(string $unitName): bool
    {
        $n = mb_strtolower(trim($unitName));

        return $n !== '' && (
            str_contains($n, 'جرام') || str_contains($n, 'جم')
            || $n === 'g' || str_contains($n, 'gram')
        );
    }
}
