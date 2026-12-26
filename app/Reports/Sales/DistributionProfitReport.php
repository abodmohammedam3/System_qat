<?php

namespace App\Reports\Sales;

use App\Reports\Contracts\Report;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * تقرير أرباح التوزيع حسب العميل.
 *
 * لكل عميل: إجمالي البيع والتكلفة والربح بعملة الأساس (كل مبلغ × سعر صرف
 * فاتورة الشراء الخاصة به)، مع تفصيل البيع المفوتر وغير المفوتر.
 * الربح = البيع − التكلفة.
 */
class DistributionProfitReport implements Report
{
    private const PER_PAGE = 50;

    public function key(): string
    {
        return 'distribution-profit';
    }

    public function title(): string
    {
        return 'أرباح التوزيع حسب العميل';
    }

    public function description(): string
    {
        return 'إجمالي البيع والتكلفة والربح لكل عميل من التوزيعات، مع المفوتر وغير المفوتر';
    }

    public function icon(): string
    {
        return 'graph-up-arrow';
    }

    public function category(): string
    {
        return 'sales';
    }

    public function filters(): array
    {
        return [
            [
                'key'         => 'customer_account',
                'label'       => 'العميل',
                'type'        => 'account',
                'mode'        => 'all',
                'source'      => 'accounts',
                'restrict'    => 'customers',
                'placeholder' => 'اكتب أو اضغط Enter لاختيار العميل...',
                'col'         => 'col-md-4',
            ],
            [
                'key'   => 'date_from',
                'required' => true,
                'label' => 'من تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-4',
            ],
            [
                'key'   => 'date_to',
                'required' => true,
                'label' => 'إلى تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-4',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'customer_name',         'label' => 'العميل',                 'type' => 'text'],
            ['key' => 'lines_count',           'label' => 'عدد السطور',             'type' => 'number'],
            ['key' => 'invoiced_lines',        'label' => 'سطور مفوترة',            'type' => 'number'],
            ['key' => 'sale_base',             'label' => 'إجمالي البيع (' . Money::systemCode() . ')',    'type' => 'money', 'footer' => 'sum', 'color' => 'green'],
            ['key' => 'cost_base',             'label' => 'إجمالي التكلفة (' . Money::systemCode() . ')',  'type' => 'money', 'footer' => 'sum'],
            ['key' => 'profit_base',           'label' => 'الربح (' . Money::systemCode() . ')',           'type' => 'money', 'footer' => 'sum', 'color' => 'green'],
            ['key' => 'invoiced_sale_base',    'label' => 'بيع مفوتر (' . Money::systemCode() . ')',       'type' => 'money', 'footer' => 'sum'],
            ['key' => 'uninvoiced_sale_base',  'label' => 'بيع غير مفوتر (' . Money::systemCode() . ')',   'type' => 'money', 'footer' => 'sum'],
        ];
    }

    public function run(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $customerAccount = (int) ($filters['customer_account'] ?? 0);
        $dateFrom = (string) ($filters['date_from'] ?? '');
        $dateTo = (string) ($filters['date_to'] ?? '');

        $saleExpr = 'CASE WHEN dd.total > 0 THEN dd.total ELSE dd.quantity * dd.sale_price END';
        $qtyBaseExpr = 'CASE WHEN dd.quantity_base > 0 THEN dd.quantity_base ELSE dd.quantity END';
        $rateExpr = 'COALESCE(pi.exchange_rate, 1)';

        $inner = DB::table('distribution_details as dd')
            ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
            ->join('customers as c', 'c.CustomersID', '=', 'dd.customer_id')
            ->leftJoin('purchase_invoices as pi', 'pi.purchase_invoice_id', '=', 'dd.purchase_invoice_id')
            ->when($customerAccount > 0, fn ($q) => $q->where('c.accountID', $customerAccount))
            ->when($dateFrom !== '', fn ($q) => $q->where('d.distribution_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('d.distribution_date', '<=', $dateTo))
            ->groupBy('dd.customer_id', 'c.CustomersName2')
            ->selectRaw('dd.customer_id')
            ->selectRaw('c.CustomersName2 as customer_name')
            ->selectRaw('COUNT(*) as lines_count')
            ->selectRaw('SUM(CASE WHEN dd.sales_invoice_id IS NOT NULL THEN 1 ELSE 0 END) as invoiced_lines')
            ->selectRaw("SUM(($saleExpr) * $rateExpr) as sale_base")
            ->selectRaw("SUM(($qtyBaseExpr) * dd.unit_cost * $rateExpr) as cost_base")
            ->selectRaw("SUM(CASE WHEN dd.sales_invoice_id IS NOT NULL THEN ($saleExpr) * $rateExpr ELSE 0 END) as invoiced_sale_base");

        $outer = DB::query()
            ->fromSub($inner, 'g')
            ->selectRaw('g.*, (g.sale_base - g.cost_base) as profit_base')
            ->selectRaw('(g.sale_base - g.invoiced_sale_base) as uninvoiced_sale_base');

        $totalCount = (int) (DB::query()->fromSub(clone $outer, 'x')->selectRaw('COUNT(*) as c')->first()->c ?? 0);

        $grand = DB::query()->fromSub(clone $outer, 'x')
            ->selectRaw('COALESCE(SUM(sale_base), 0) as sale_sum')
            ->selectRaw('COALESCE(SUM(cost_base), 0) as cost_sum')
            ->selectRaw('COALESCE(SUM(profit_base), 0) as profit_sum')
            ->selectRaw('COALESCE(SUM(invoiced_sale_base), 0) as inv_sum')
            ->selectRaw('COALESCE(SUM(uninvoiced_sale_base), 0) as uninv_sum')
            ->first();

        $perPage = ! empty($filters['_all'])
            ? max(1, min($totalCount ?: 1, (int) config('reports.export_max_rows', 50000)))
            : self::PER_PAGE;

        $lastPage = max(1, (int) ceil($totalCount / $perPage));
        $page = min($page, $lastPage);

        $records = (clone $outer)
            ->orderByDesc('g.sale_base')
            ->orderBy('g.customer_name')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        $rows = [];
        foreach ($records as $r) {
            $rows[] = [
                'id'                    => (int) $r->customer_id,
                'customer_name'         => (string) $r->customer_name,
                'lines_count'           => (int) $r->lines_count,
                'invoiced_lines'        => (int) $r->invoiced_lines,
                'sale_base'             => round((float) $r->sale_base, 2),
                'cost_base'             => round((float) $r->cost_base, 2),
                'profit_base'           => round((float) $r->profit_base, 2),
                'invoiced_sale_base'    => round((float) $r->invoiced_sale_base, 2),
                'uninvoiced_sale_base'  => round((float) $r->uninvoiced_sale_base, 2),
            ];
        }

        return [
            'rows'   => $rows,
            'totals' => [
                'sale_base'            => round((float) ($grand->sale_sum ?? 0), 2),
                'cost_base'            => round((float) ($grand->cost_sum ?? 0), 2),
                'profit_base'          => round((float) ($grand->profit_sum ?? 0), 2),
                'invoiced_sale_base'   => round((float) ($grand->inv_sum ?? 0), 2),
                'uninvoiced_sale_base' => round((float) ($grand->uninv_sum ?? 0), 2),
            ],
            'meta'   => [
                'pagination' => [
                    'current_page' => $page,
                    'last_page'    => $lastPage,
                    'per_page'     => $perPage,
                    'total'        => $totalCount,
                ],
            ],
        ];
    }
}
