<?php

namespace App\Reports\Purchases;

use App\Models\Inventory\InventoryMovement;
use App\Reports\Contracts\Report;
use Illuminate\Support\Facades\DB;

/**
 * تقرير الكميات المتبقية للتوزيع.
 *
 * يعرض كل دفعة شراء مرحّلة لا يزال فيها رصيد متاح للتوزيع:
 *   المتاح = كمية الدفعة − الموزّع − المفرز
 * (نفس معادلة شاشة التوزيع items() حتى تتطابق الأرقام في الشاشتين).
 */
class DistributionRemainingReport implements Report
{
    private const PER_PAGE = 50;

    public function key(): string
    {
        return 'distribution-remaining';
    }

    public function title(): string
    {
        return 'الكميات المتبقية للتوزيع';
    }

    public function description(): string
    {
        return 'رصيد كل دفعة شراء بعد خصم الموزّع والمفرز: الكمية المتاحة وقيمتها للتوزيع';
    }

    public function icon(): string
    {
        return 'box-seam';
    }

    public function category(): string
    {
        return 'purchases';
    }

    public function filters(): array
    {
        return [
            [
                'key'    => 'item_id',
                'label'  => 'الصنف',
                'type'   => 'item',
                'source' => 'items',
                'col'    => 'col-md-4',
            ],
            [
                'key'         => 'supplier_account',
                'label'       => 'المورد',
                'type'        => 'account',
                'mode'        => 'all',
                'source'      => 'accounts',
                'restrict'    => 'suppliers',
                'placeholder' => 'اكتب أو اضغط Enter لاختيار المورد...',
                'col'         => 'col-md-3',
            ],
            [
                'key'   => 'date_from',
                'label' => 'من تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-2',
            ],
            [
                'key'   => 'date_to',
                'label' => 'إلى تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-2',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'purchase_invoice', 'label' => 'فاتورة الشراء',    'type' => 'text'],
            ['key' => 'invoice_date',     'label' => 'التاريخ',          'type' => 'date'],
            ['key' => 'supplier',         'label' => 'المورد',           'type' => 'text'],
            ['key' => 'warehouse',        'label' => 'المستودع',         'type' => 'text'],
            ['key' => 'item_name',        'label' => 'الصنف',            'type' => 'text'],
            ['key' => 'item_code',        'label' => 'الرمز',            'type' => 'text'],
            ['key' => 'unit_name',        'label' => 'الوحدة',           'type' => 'text'],
            ['key' => 'purchased_qty',    'label' => 'المشترى',          'type' => 'number'],
            ['key' => 'distributed_qty',  'label' => 'الموزّع',          'type' => 'number'],
            ['key' => 'sorted_qty',       'label' => 'المفرز',           'type' => 'number'],
            ['key' => 'available_qty',    'label' => 'المتاح للتوزيع',   'type' => 'number', 'footer' => 'sum', 'color' => 'green'],
            ['key' => 'unit_cost',        'label' => 'تكلفة الوحدة',     'type' => 'money'],
            ['key' => 'available_value',  'label' => 'قيمة المتاح',      'type' => 'money',  'footer' => 'sum'],
        ];
    }

    public function run(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $itemId = (int) ($filters['item_id'] ?? 0);
        $supplierAccount = (int) ($filters['supplier_account'] ?? 0);
        $dateFrom = (string) ($filters['date_from'] ?? '');
        $dateTo = (string) ($filters['date_to'] ?? '');

        $inner = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->join('purchase_invoices as pi', 'pi.purchase_invoice_id', '=', 'im.source_id')
            ->leftJoin('stocks as w', 'w.StockID', '=', 'imd.warehouse_id')
            ->leftJoin('items as it', 'it.itemID', '=', 'imd.item_id')
            ->leftJoin('units as u', 'u.UnitID', '=', 'imd.unit_id')
            ->leftJoin('characcount as sa', 'sa.accountID', '=', 'imd.supplier_account_id')
            ->where('im.movement_type', InventoryMovement::TYPE_PURCHASE)
            ->where('im.source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
            ->when($itemId > 0, fn ($q) => $q->where('imd.item_id', $itemId))
            ->when($supplierAccount > 0, fn ($q) => $q->where('imd.supplier_account_id', $supplierAccount))
            ->when($dateFrom !== '', fn ($q) => $q->where('pi.invoice_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($q) => $q->where('pi.invoice_date', '<=', $dateTo))
            ->selectRaw('imd.movement_detail_id')
            ->selectRaw('COALESCE(pi.invoice_number, \'—\') as invoice_number')
            ->selectRaw('pi.invoice_date')
            ->selectRaw('COALESCE(sa.accName, \'—\') as supplier')
            ->selectRaw('COALESCE(w.StockName, \'—\') as warehouse')
            ->selectRaw('COALESCE(it.itemName2, \'—\') as item_name')
            ->selectRaw('COALESCE(imd.code, \'—\') as item_code')
            ->selectRaw('COALESCE(u.UnitName, \'—\') as unit_name')
            ->selectRaw('imd.unit_cost')
            ->selectRaw('imd.quantity as purchased_qty')
            ->selectRaw('(SELECT COALESCE(SUM(CASE WHEN dd.quantity_base > 0 THEN dd.quantity_base ELSE dd.quantity END), 0)
                          FROM distribution_details dd
                          INNER JOIN distributions d ON d.id = dd.distribution_id
                          WHERE dd.movement_detail_id = imd.movement_detail_id) as distributed_qty')
            ->selectRaw('(SELECT COALESCE(SUM(s.quantity), 0)
                          FROM inventory_movement_details s
                          INNER JOIN inventory_movements sm ON sm.movement_id = s.movement_id
                          WHERE s.lot_source_detail_id = imd.movement_detail_id
                            AND sm.movement_type = ?) as sorted_qty', [InventoryMovement::TYPE_SORTING_OUT]);

        $outer = DB::query()
            ->fromSub($inner, 'b')
            ->selectRaw('b.*, (b.purchased_qty - b.distributed_qty - b.sorted_qty) as available_qty')
            ->selectRaw('(b.purchased_qty - b.distributed_qty - b.sorted_qty) * b.unit_cost as available_value')
            ->whereRaw('(b.purchased_qty - b.distributed_qty - b.sorted_qty) > 0.000001');

        $totalCount = (int) (DB::query()->fromSub(clone $outer, 'r')->selectRaw('COUNT(*) as c')->first()->c ?? 0);

        $grand = DB::query()->fromSub(clone $outer, 'r')
            ->selectRaw('COALESCE(SUM(available_qty), 0) as qty_sum')
            ->selectRaw('COALESCE(SUM(available_value), 0) as value_sum')
            ->first();

        $perPage = ! empty($filters['_all'])
            ? max(1, min($totalCount ?: 1, (int) config('reports.export_max_rows', 50000)))
            : self::PER_PAGE;

        $lastPage = max(1, (int) ceil($totalCount / $perPage));
        $page = min($page, $lastPage);

        $records = (clone $outer)
            ->orderByDesc('b.invoice_date')
            ->orderByDesc('b.movement_detail_id')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        $rows = [];
        foreach ($records as $r) {
            $rows[] = [
                'id'               => (int) $r->movement_detail_id,
                'purchase_invoice' => (string) $r->invoice_number,
                'invoice_date'     => $r->invoice_date ? substr((string) $r->invoice_date, 0, 10) : '',
                'supplier'         => (string) $r->supplier,
                'warehouse'        => (string) $r->warehouse,
                'item_name'        => (string) $r->item_name,
                'item_code'        => (string) $r->item_code,
                'unit_name'        => (string) $r->unit_name,
                'purchased_qty'    => round((float) $r->purchased_qty, 3),
                'distributed_qty'  => round((float) $r->distributed_qty, 3),
                'sorted_qty'       => round((float) $r->sorted_qty, 3),
                'available_qty'    => round((float) $r->available_qty, 3),
                'unit_cost'        => round((float) $r->unit_cost, 2),
                'available_value'  => round((float) $r->available_value, 2),
            ];
        }

        return [
            'rows'   => $rows,
            'totals' => [
                'available_qty'   => round((float) ($grand->qty_sum ?? 0), 3),
                'available_value' => round((float) ($grand->value_sum ?? 0), 2),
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
