<?php

namespace App\Reports\Accounting;

use App\Models\Accounting\PaymentVoucher;
use App\Models\Accounting\ReceiptVoucher;
use App\Models\Purchases\PurchaseReturn;
use App\Models\Sales\SalesInvoice;
use App\Models\Sales\SalesReturn;
use App\Reports\Contracts\Report;
use Illuminate\Support\Facades\DB;

/**
 * تقرير الأرباح والخسائر — قائمة الدخل لفترة محددة.
 *
 * مصادر البيانات (من الـ Schema الفعلي — لا جداول جديدة ولا migrations):
 *
 *  1) الإيرادات: sales_invoices — ومعادلة العملة الأساسية هي نفسها
 *     الموثقة في DashboardService::salesGrandTotal():
 *       COALESCE(total_in_base_currency, (items_total - discount_total) * COALESCE(exchange_rate, 1))
 *     (COALESCE على مستوى الصف ثم SUM — لأن العمود nullable والـ SUM يتجاهل NULL بصمت).
 *
 *  2) مرتجعات البيع (تخفيض الإيراد): sales_returns بنفس المعادلة
 *     (total_in_base_currency أُضيف لاحقاً بنفس طريقة البيع — 2026_10_13).
 *
 *  3) تكلفة المبيعات (COGS): sales_invoice_details.cost_price × quantity
 *     — العمود محفوظ لحظة البيع بالعملة الأساسية للفاتورة، فنضرب في
 *     exchange_rate ليصبح بالعملة الأساسية (نفس منهج recalculateTotals).
 *
 *  4) مرتجعات الشراء (تخفيض التكلفة): purchase_returns بنفس المعادلة.
 *
 *  5) المصروفات: payment_vouchers.localAmount (محفوظ بالعملة الأساسية).
 *
 *  6) الإيرادات الأخرى: receipt_vouchers.localAmount (محفوظ بالعملة الأساسية).
 *
 * إضافة التقرير = هذا الـ class + سطر واحد في ReportRegistry::REGISTRY.
 * لا تعديل على Routes ولا Views ولا JavaScript.
 */
class ProfitLossReport implements Report
{
    public function key(): string
    {
        return 'profit-loss';
    }

    public function title(): string
    {
        return 'الأرباح والخسائر';
    }

    public function description(): string
    {
        return 'قائمة الدخل: الإيرادات، تكلفة المبيعات، مجمل الربح، المصروفات وصافي الربح للفترة';
    }

    public function icon(): string
    {
        return 'graph-up-arrow';
    }

    public function category(): string
    {
        return 'accounting';
    }

    public function filters(): array
    {
        return [
            [
                'key'   => 'date_from',
                'label' => 'من تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
            [
                'key'   => 'date_to',
                'label' => 'إلى تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'line',        'label' => 'البند',           'type' => 'text'],
            ['key' => 'section',     'label' => 'القسم',           'type' => 'text'],
            ['key' => 'amount',      'label' => 'المبلغ (الأساس)', 'type' => 'money', 'footer' => 'none', 'color' => 'green'],
            ['key' => 'percentage',  'label' => 'النسبة من الإيراد', 'type' => 'text'],
        ];
    }

    public function run(array $filters): array
    {
        $dateFrom = (string) ($filters['date_from'] ?? '');
        $dateTo   = (string) ($filters['date_to'] ?? '');

        // ── 1) صافي المبيعات (بالعملة الأساسية) ───────────────────────
        $salesGross = $this->invoiceBaseSum('sales_invoices', 'invoice_date', 'sales_invoice_id', $dateFrom, $dateTo);

        // ── 2) مرتجعات البيع (تخفيض الإيراد) ──────────────────────────
        $salesReturns = $this->invoiceBaseSum('sales_returns', 'return_date', 'sales_return_id', $dateFrom, $dateTo);

        // صافي الإيراد
        $netRevenue = round($salesGross - $salesReturns, 2);

        // ── 3) تكلفة المبيعات (COGS) — من تفاصيل فواتير البيع ─────────
        // cost_price بالعملة الأساسية للفاتورة → × exchange_rate للأساس
        $cogsQuery = DB::table('sales_invoice_details as d')
            ->join('sales_invoices as si', 'si.sales_invoice_id', '=', 'd.sales_invoice_id')
            ->selectRaw(
                'COALESCE(SUM(d.quantity * COALESCE(d.cost_price, 0) * COALESCE(si.exchange_rate, 1)), 0) AS value'
            )
            ->when($dateFrom !== '', fn ($q) => $q->where('si.invoice_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('si.invoice_date', '<=', $dateTo));

        $cogs = round((float) ($cogsQuery->first()->value ?? 0), 2);

        // ── 4) مرتجعات الشراء (تخفيض التكلفة) ─────────────────────────
        $purchaseReturns = $this->invoiceBaseSum('purchase_returns', 'return_date', 'purchase_return_id', $dateFrom, $dateTo);

        // صافي تكلفة المبيعات
        $netCogs = round($cogs - $purchaseReturns, 2);

        // ── 5) المصروفات (سندات الصرف) — localAmount بالعملة الأساسية ──
        $expenses = round((float) DB::table('payment_vouchers')
            ->selectRaw('COALESCE(SUM(COALESCE(localAmount, amount * COALESCE(exchangeRate, 1))), 0) AS value')
            ->when($dateFrom !== '', fn ($q) => $q->where('voucherDate', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('voucherDate', '<=', $dateTo))
            ->first()->value ?? 0, 2);

        // ── 6) الإيرادات الأخرى (سندات القبض) ─────────────────────────
        // سندات القبض على العملاء (تسديد) ليست إيراداً — لكن نعرضها في الملاحظات
        // لأنها تدفق نقدي وليست تحققاً للدخل. الإيراد الأخرى = صفر حتى يوجد دليل.
        $receipts = round((float) DB::table('receipt_vouchers')
            ->selectRaw('COALESCE(SUM(COALESCE(localAmount, amount * COALESCE(exchangeRate, 1))), 0) AS value')
            ->when($dateFrom !== '', fn ($q) => $q->where('voucherDate', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('voucherDate', '<=', $dateTo))
            ->first()->value ?? 0, 2);

        // ── الحسابات ──────────────────────────────────────────────────
        $grossProfit = round($netRevenue - $netCogs, 2);
        $netProfit   = round($grossProfit - $expenses, 2);

        // نسبة كل بند من صافي الإيراد (احترازياً من القسمة على صفر)
        $pct = fn (float $v): string => $netRevenue != 0.0
            ? round(($v / $netRevenue) * 100, 1) . '%'
            : '—';

        $rows = [
            ['id' => 1, 'line' => 'إجمالي المبيعات',          'section' => 'الإيرادات',     'amount' => $salesGross,   'percentage' => $pct($salesGross)],
            ['id' => 2, 'line' => 'مرتجعات البيع',            'section' => 'الإيرادات',     'amount' => -$salesReturns, 'percentage' => $pct($salesReturns)],
            ['id' => 3, 'line' => 'صافي الإيرادات',           'section' => 'الإيرادات',     'amount' => $netRevenue,   'percentage' => '100%'],
            ['id' => 4, 'line' => 'تكلفة المبيعات (COGS)',    'section' => 'التكلفة',        'amount' => -$netCogs,     'percentage' => $pct($netCogs)],
            ['id' => 5, 'line' => 'مجمل الربح',               'section' => 'النتيجة',        'amount' => $grossProfit,  'percentage' => $pct($grossProfit)],
            ['id' => 6, 'line' => 'المصروفات (سندات الصرف)',  'section' => 'المصروفات',     'amount' => -$expenses,    'percentage' => $pct($expenses)],
            ['id' => 7, 'line' => 'صافي الربح / الخسارة',     'section' => 'النتيجة',        'amount' => $netProfit,    'percentage' => $pct($netProfit)],
        ];

        return [
            'rows'   => $rows,
            'totals' => [
                'net_revenue'   => $netRevenue,
                'net_cogs'      => $netCogs,
                'gross_profit'  => $grossProfit,
                'expenses'      => $expenses,
                'net_profit'    => $netProfit,
            ],
            'meta'   => [
                // تسمية عربية لرقائق الإجماليات (KPI) في مركز التقارير —
                // مفاتيح totals لا تقابل أعمدة هنا، والواجهة تعرض المفتاح
                // الإنجليزي إن لم يجد تسمية — نمررها عبر meta (عقد متوافق).
                'totals_labels' => [
                    'net_revenue'  => 'صافي الإيرادات',
                    'net_cogs'     => 'تكلفة المبيعات',
                    'gross_profit' => 'مجمل الربح',
                    'expenses'     => 'المصروفات',
                    'net_profit'   => 'صافي الربح / الخسارة',
                ],
                'period'   => [
                    'from' => $dateFrom !== '' ? $dateFrom : null,
                    'to'   => $dateTo !== '' ? $dateTo : null,
                ],
                'currency' => 'العملة الأساسية',
                // تدفق نقدي (لعرض فقط — لا يدخل في قائمة الدخل)
                'cash_flow_note' => [
                    'receipt_vouchers_total' => $receipts,
                    'note' => 'سندات القبض تدفق نقدي (تحصيل) وليست إيراداً محققاً — لا تُدخل في قائمة الدخل',
                ],
            ],
        ];
    }

    /**
     * مجموع إجمالي الفواتير بالعملة الأساسية لجدول فواتير/مرتجعات.
     *
     * المعادلة الموثقة (نفس DashboardService):
     *   SUM(COALESCE(total_in_base_currency, (items_total - discount_total) * COALESCE(exchange_rate, 1)))
     *
     * @return float
     */
    private function invoiceBaseSum(
        string $table,
        string $dateColumn,
        string $pkColumn,
        string $dateFrom,
        string $dateTo
    ): float {
        // قد لا يوجد العمود total_in_base_currency في بعض الجداول — نتحقق آمناً
        $hasBase = \Illuminate\Support\Facades\Schema::hasColumn($table, 'total_in_base_currency');

        $expression = $hasBase
            ? 'COALESCE(SUM(COALESCE(total_in_base_currency, (items_total - discount_total) * COALESCE(exchange_rate, 1))), 0) AS value'
            : 'COALESCE(SUM((items_total - discount_total) * COALESCE(exchange_rate, 1)), 0) AS value';

        $row = DB::table($table)
            ->selectRaw($expression)
            ->when($dateFrom !== '', fn ($q) => $q->where($dateColumn, '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where($dateColumn, '<=', $dateTo))
            ->first();

        return round((float) ($row->value ?? 0), 2);
    }
}
