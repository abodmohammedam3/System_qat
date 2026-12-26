<?php

namespace App\Reports\Sales;

use App\Models\Sales\SalesInvoice;
use App\Reports\Contracts\Report;
use Illuminate\Support\Facades\DB;

/**
 * تقرير فواتير العملاء الصادرة من التوزيع.
 *
 * يعرض فواتير البيع التي أنشئت من صفوف التوزيع، مع أرقام التوزيعات
 * التي جاءت منها، وعدد الصفوف، والإجمالي بعملة الفاتورة وبعملة الأساس.
 */
class DistributionInvoicesReport implements Report
{
    private const PER_PAGE = 50;

    public function key(): string
    {
        return 'distribution-invoices';
    }

    public function title(): string
    {
        return 'فواتير العملاء من التوزيع';
    }

    public function description(): string
    {
        return 'فواتير البيع الصادرة من التوزيعات مع رقم التوزيع والعميل وطريقة الدفع والإجماليات';
    }

    public function icon(): string
    {
        return 'receipt-cutoff';
    }

    public function category(): string
    {
        return 'sales';
    }

    public function filters(): array
    {
        return [
            [
                'key'         => 'customer_id',
                'label'       => 'العميل',
                'type'        => 'account',
                'mode'        => 'all',
                'source'      => 'accounts',
                'restrict'    => 'customers',
                'placeholder' => 'اكتب أو اضغط Enter لاختيار العميل...',
                'col'         => 'col-md-3',
            ],
            [
                'key'   => 'date_from',
                'required' => true,
                'label' => 'من تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
            [
                'key'   => 'date_to',
                'required' => true,
                'label' => 'إلى تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
            [
                'key'    => 'payment_method',
                'label'  => 'طريقة الدفع',
                'type'   => 'select',
                'source' => 'paymentMethodsSales',
                'col'    => 'col-md-3',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'invoice_number',      'label' => 'رقم الفاتورة',       'type' => 'text'],
            ['key' => 'invoice_date',        'label' => 'التاريخ',            'type' => 'date'],
            ['key' => 'customer',            'label' => 'العميل',             'type' => 'text'],
            ['key' => 'payment_method',      'label' => 'طريقة الدفع',        'type' => 'text'],
            ['key' => 'currency',            'label' => 'العملة',             'type' => 'text'],
            ['key' => 'distribution_codes',  'label' => 'التوزيعات',          'type' => 'text'],
            ['key' => 'total',               'label' => 'الإجمالي',           'type' => 'money', 'footer' => 'sum', 'color' => 'green'],
            ['key' => 'total_base',          'label' => 'الإجمالي (' . \App\Support\Money::systemCode() . ')',   'type' => 'money', 'footer' => 'sum'],
        ];
    }

    public function run(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $customerId = (int) ($filters['customer_id'] ?? 0);
        $paymentMethod = (int) ($filters['payment_method'] ?? 0);
        $dateFrom = (string) ($filters['date_from'] ?? '');
        $dateTo = (string) ($filters['date_to'] ?? '');

        $query = SalesInvoice::query()
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('distribution_details as dd')
                    ->whereColumn('dd.sales_invoice_id', 'sales_invoices.sales_invoice_id');
            })
            ->when($customerId > 0, fn ($q) => $q->where('account_id', $customerId))
            ->when($paymentMethod > 0, fn ($q) => $q->where('payment_method', $paymentMethod))
            ->when($dateFrom !== '', fn ($q) => $q->where('invoice_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('invoice_date', '<=', $dateTo));

        $totalsRow = (clone $query)->toBase()
            ->cloneWithout(['columns'])
            ->selectRaw('COALESCE(SUM(COALESCE(items_total, 0) - COALESCE(discount_total, 0)), 0) as total_sum')
            ->selectRaw('COALESCE(SUM((COALESCE(items_total, 0) - COALESCE(discount_total, 0)) * COALESCE(exchange_rate, 1)), 0) as base_sum')
            ->first();

        $totalCount = (clone $query)->count();

        $perPage = ! empty($filters['_all'])
            ? max(1, min($totalCount ?: 1, (int) config('reports.export_max_rows', 50000)))
            : self::PER_PAGE;

        $lastPage = max(1, (int) ceil($totalCount / $perPage));
        $page = min($page, $lastPage);

        $invoices = $query
            ->with([
                'customerAccount:accountID,accCode,accName',
                'coin:coinsID,coinsCode,coinsName',
            ])
            ->orderByDesc('invoice_date')
            ->orderByDesc('sales_invoice_id')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        $ids = $invoices->pluck('sales_invoice_id')->all();

        $distCodes = $ids === [] ? collect() : DB::table('distribution_details as dd')
            ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
            ->whereIn('dd.sales_invoice_id', $ids)
            ->get(['dd.sales_invoice_id', 'd.code'])
            ->groupBy('sales_invoice_id')
            ->map(fn ($rows) => $rows->pluck('code')->unique()->implode('، '));

        $itemsCounts = $ids === [] ? collect() : DB::table('distribution_details')
            ->whereIn('sales_invoice_id', $ids)
            ->selectRaw('sales_invoice_id, COUNT(*) as c')
            ->groupBy('sales_invoice_id')
            ->pluck('c', 'sales_invoice_id');

        $paymentLabels = [
            SalesInvoice::PAYMENT_CREDIT  => 'آجل',
            SalesInvoice::PAYMENT_CASH    => 'نقد',
            SalesInvoice::PAYMENT_BANK    => 'بنك / محفظة / صراف',
            SalesInvoice::PAYMENT_NETWORK => 'شبكة',
        ];

        $rows = [];
        foreach ($invoices as $invoice) {
            $total = (float) $invoice->total_in_invoice_currency;

            $rows[] = [
                'id'               => (int) $invoice->sales_invoice_id,
                'invoice_number'   => $invoice->invoice_number ?? '',
                'invoice_date'     => $invoice->invoice_date?->format('Y-m-d') ?? '',
                'customer'         => (string) ($invoice->customerAccount?->accName ?? '—'),
                'payment_method'   => $paymentLabels[(int) $invoice->payment_method] ?? '—',
                'currency'         => (string) ($invoice->coin?->coinsName ?? '—'),
                'distribution_codes' => (string) ($distCodes[$invoice->sales_invoice_id] ?? '—'),
                'items_count'      => (int) ($itemsCounts[$invoice->sales_invoice_id] ?? 0),
                'total'            => round($total, 2),
                'total_base'       => round($total * (float) ($invoice->exchange_rate ?: 1), 2),
            ];
        }

        return [
            'rows'   => $rows,
            'totals' => [
                'total'      => round((float) ($totalsRow->total_sum ?? 0), 2),
                'total_base' => round((float) ($totalsRow->base_sum ?? 0), 2),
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
