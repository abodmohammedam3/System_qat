<?php

namespace App\Http\Controllers\Operation\PurchaseDistribution;

use App\Http\Controllers\Controller;
use App\Models\Accounting\CharAccount;
use App\Models\Customer;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Inventory\Item;
use App\Models\Inventory\Unit;
use App\Models\Purchases\Distribution;
use App\Models\Purchases\DistributionDetail;
use App\Models\Purchases\PurchaseInvoice;
use App\Models\Sales\SalesInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PurchaseDistributionController extends Controller
{
    /* حدّ قائمة فواتير الشراء في نافذة الاختيار */
    private const INVOICES_LIST_LIMIT = 500;

    // ============================================================
    // الشاشات
    // ============================================================
    public function index()
    {
        $warehouses = \App\Models\Inventory\Stock::query()
            ->where('is_active', 1)
            ->orderBy('StockName')
            ->get(['StockID', 'StockName']);

        return view('operation.purchase-distribution.index', compact('warehouses'));
    }

    public function customerInvoicesPage()
    {
        return redirect('/operation/purchases/distribution?tab=issue');
    }

    public function historyPage()
    {
        return redirect('/operation/purchases/distribution?tab=history');
    }

    // ============================================================
    // فواتير الشراء القابلة للتوزيع (مع أهلية محسوبة على الخادم)
    // ============================================================
    public function invoices(Request $request)
    {
        $status = (string) $request->input('status', 'posted');

        if (! in_array($status, ['posted', 'draft', 'all'], true)) {
            $status = 'posted';
        }

        $q = PurchaseInvoice::query()
            ->with([
                'supplierAccount:accountID,accName',
                'coin:coinsID,coinsCode',
                'warehouse:StockID,StockName',
            ]);

        if ($status === 'posted') {
            $q->where('is_posted', 1);
        } elseif ($status === 'draft') {
            $q->where('is_posted', 0);
        }

        if ($request->filled('date')) {
            $q->whereDate('invoice_date', $request->input('date'));
        }

        if ($request->filled('date_from')) {
            $q->whereDate('invoice_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $q->whereDate('invoice_date', '<=', $request->input('date_to'));
        }

        if ($request->filled('invoice_number')) {
            $number = trim((string) $request->input('invoice_number'));

            if ($number !== '') {
                $q->where('invoice_number', 'like', "%{$number}%");
            }
        }

        if ($request->filled('supplier')) {
            $term = trim((string) $request->input('supplier'));
            $q->whereHas('supplierAccount', fn ($s) => $s->where('accName', 'like', "%{$term}%"));
        }

        if ($request->filled('warehouse_id')) {
            $q->where('warehouse_id', (int) $request->input('warehouse_id'));
        }

        $invoices = $q->orderByDesc('invoice_date')
            ->orderByDesc('purchase_invoice_id')
            ->limit(self::INVOICES_LIST_LIMIT)
            ->get();

        $availability = $this->invoiceAvailabilityMap(
            $invoices->pluck('purchase_invoice_id')->all()
        );

        $rows = $invoices->map(function (PurchaseInvoice $inv) use ($availability) {
            $info        = $availability[(int) $inv->purchase_invoice_id] ?? null;
            $available   = (float) ($info['available_quantity'] ?? 0);
            $hasMovement = (bool) ($info['has_movement'] ?? false);

            $eligible = (bool) $inv->is_posted && $hasMovement && $available > 0.000001;

            $reason = null;

            if (! $inv->is_posted) {
                $reason = 'غير مرحّلة';
            } elseif (! $hasMovement) {
                $reason = 'لا توجد حركة مخزون';
            } elseif ($available <= 0.000001) {
                $reason = 'مستهلكة بالكامل';
            }

            return [
                'id'                 => $inv->purchase_invoice_id,
                'invoice_number'     => $inv->invoice_number,
                'invoice_date'       => optional($inv->invoice_date)->format('Y-m-d'),
                'supplier'           => $inv->supplierAccount?->accName ?? '—',
                'warehouse_id'       => (int) $inv->warehouse_id,
                'warehouse'          => $inv->warehouse?->StockName ?? '—',
                'coin_id'            => (int) $inv->coin_id,
                'currency_code'      => $inv->coin?->coinsCode ?? '',
                'exchange_rate'      => (float) ($inv->exchange_rate ?: 1),
                'total'              => (float) $inv->total_in_invoice_currency,
                'is_posted'          => (bool) $inv->is_posted,
                'items_count'        => (int) ($info['items_count'] ?? 0),
                'total_quantity'     => round((float) ($info['total_quantity'] ?? 0), 6),
                'available_quantity' => round($available, 6),
                'eligible'           => $eligible,
                'ineligible_reason'  => $reason,
            ];
        });

        if ($request->boolean('eligible_only')) {
            $rows = $rows->filter(fn ($row) => $row['eligible'])->values();
        }

        return response()->json([
            'success' => true,
            'data'    => $rows,
            'meta'    => [
                'count'          => $rows->count(),
                'eligible_count' => $rows->where('eligible', true)->count(),
                'limit'          => self::INVOICES_LIST_LIMIT,
            ],
        ]);
    }

    /**
     * المتاح للتوزيع لكل فاتورة شراء — استعلامات مجمّعة لكل الفواتير
     * المعروضة (بدون استعلام لكل فاتورة). نفس معادلة items():
     * لكل دفعة (أصلية + مفرزات متعددة المستويات)
     * المتاح = الكمية − الموزّع − المفرز.
     *
     * @param  array<int, int|string>  $invoiceIds
     * @return array<int, array{has_movement: bool, items_count: int, total_quantity: float, available_quantity: float}>
     */
    protected function invoiceAvailabilityMap(array $invoiceIds): array
    {
        $invoiceIds = array_values(array_unique(array_map('intval', $invoiceIds)));

        if (empty($invoiceIds)) {
            return [];
        }

        $result = [];

        foreach ($invoiceIds as $invoiceId) {
            $result[$invoiceId] = [
                'has_movement'       => false,
                'items_count'        => 0,
                'total_quantity'     => 0.0,
                'available_quantity' => 0.0,
            ];
        }

        $movements = InventoryMovement::query()
            ->where('source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
            ->whereIn('source_id', $invoiceIds)
            ->get(['movement_id', 'source_id']);

        $movementOwner = [];

        foreach ($movements as $movement) {
            $movementOwner[(int) $movement->movement_id] = (int) $movement->source_id;
        }

        if (empty($movementOwner)) {
            return $result;
        }

        $originalDetails = InventoryMovementDetail::query()
            ->whereIn('movement_id', array_keys($movementOwner))
            ->get(['movement_detail_id', 'movement_id', 'quantity']);

        // movement_detail_id => [invoice_id, quantity]
        $detailOwner = [];

        foreach ($originalDetails as $detail) {
            $owner = $movementOwner[(int) $detail->movement_id] ?? null;

            if ($owner === null) {
                continue;
            }

            $detailOwner[(int) $detail->movement_detail_id] = [
                'invoice_id' => $owner,
                'quantity'   => (float) $detail->quantity,
            ];

            $result[$owner]['has_movement'] = true;
        }

        if (empty($detailOwner)) {
            return $result;
        }

        // مفرزات متعددة المستويات (نفس منطق items())
        $visited  = array_keys($detailOwner);
        $frontier = $visited;
        $maxDepth = 10;
        $depth    = 0;

        while (! empty($frontier) && $depth++ < $maxDepth) {
            $sortedRows = DB::table('inventory_movement_details as imd')
                ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
                ->whereIn('imd.lot_source_detail_id', $frontier)
                ->where('im.movement_type', InventoryMovement::TYPE_SORTING_IN)
                ->whereNotIn('imd.movement_detail_id', $visited)
                ->get(['imd.movement_detail_id', 'imd.lot_source_detail_id', 'imd.quantity']);

            $nextFrontier = [];

            foreach ($sortedRows as $row) {
                $mdId   = (int) $row->movement_detail_id;
                $parent = (int) $row->lot_source_detail_id;

                if (isset($detailOwner[$mdId]) || ! isset($detailOwner[$parent])) {
                    continue;
                }

                $detailOwner[$mdId] = [
                    'invoice_id' => $detailOwner[$parent]['invoice_id'],
                    'quantity'   => (float) $row->quantity,
                ];

                $visited[]      = $mdId;
                $nextFrontier[] = $mdId;
            }

            $frontier = $nextFrontier;
        }

        $detailIds = array_keys($detailOwner);

        $distributed = DistributionDetail::query()
            ->select('movement_detail_id', DB::raw('SUM(CASE WHEN quantity_base > 0 THEN quantity_base ELSE quantity END) as total'))
            ->whereIn('movement_detail_id', $detailIds)
            ->whereNotNull('distribution_id')
            ->whereHas('distribution')
            ->groupBy('movement_detail_id')
            ->pluck('total', 'movement_detail_id');

        $sortedOut = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->whereIn('imd.lot_source_detail_id', $detailIds)
            ->where('im.movement_type', InventoryMovement::TYPE_SORTING_OUT)
            ->select('imd.lot_source_detail_id', DB::raw('SUM(imd.quantity) as total'))
            ->groupBy('imd.lot_source_detail_id')
            ->pluck('total', 'lot_source_detail_id');

        foreach ($detailOwner as $mdId => $info) {
            $invoiceId = $info['invoice_id'];
            $quantity  = $info['quantity'];
            $dist      = (float) ($distributed[$mdId] ?? 0);
            $sort      = (float) ($sortedOut[$mdId] ?? 0);
            $avail     = max(0.0, $quantity - $dist - $sort);

            $result[$invoiceId]['total_quantity']     += $quantity;
            $result[$invoiceId]['available_quantity'] += $avail;

            if ($avail > 0.000001) {
                $result[$invoiceId]['items_count']++;
            }
        }

        return $result;
    }

    // ============================================================
    // أصناف فاتورة محددة + المفرزات + المتبقي الفعلي للتوزيع
    // ============================================================
    public function items(Request $request, int $id)
    {
        $excludeId = $request->filled('exclude_distribution_id')
            ? (int) $request->input('exclude_distribution_id')
            : null;

        $invoice = PurchaseInvoice::query()
            ->with(['supplierAccount', 'warehouse:StockID,StockName'])
            ->find($id);

        if (! $invoice) {
            return response()->json([
                'success' => false,
                'message' => 'فاتورة الشراء غير موجودة.',
                'data'    => [],
            ], 404);
        }

        if (! $invoice->is_posted) {
            return response()->json([
                'success' => false,
                'message' => 'فاتورة الشراء رقم ' . $invoice->invoice_number . ' غير مرحّلة ولا يمكن التوزيع منها.',
                'data'    => [],
            ], 422);
        }

        $movement = InventoryMovement::query()
            ->where('source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
            ->where('source_id', $invoice->purchase_invoice_id)
            ->where('movement_type', InventoryMovement::TYPE_PURCHASE)
            ->first();

        if (! $movement) {
            return response()->json([
                'success' => false,
                'message' => 'لا توجد حركة مخزون مرتبطة بهذه الفاتورة.',
                'data'    => [],
            ]);
        }

        // 1) دفعات الفاتورة الأصلية
        $originalDetails = InventoryMovementDetail::query()
            ->with(['item', 'type', 'unit'])
            ->where('movement_id', $movement->movement_id)
            ->get();

        // 2) كل المفرزات المرتبطة (متعدد المستويات)
        $allIds    = $originalDetails->pluck('movement_detail_id')->toArray();
        $visited   = $allIds;
        $sortedIds = [];
        $maxDepth  = 10;
        $depth     = 0;

        do {
            if ($depth++ > $maxDepth) {
                throw new \RuntimeException(
                    'تجاوز عمق تتبع الفرزات الحد الأقصى (' . $maxDepth . '). '
                    . 'قد تكون هناك حلقة دائرية في البيانات.'
                );
            }

            $newIds = DB::table('inventory_movement_details as imd')
                ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
                ->whereIn('imd.lot_source_detail_id', $allIds)
                ->where('im.movement_type', InventoryMovement::TYPE_SORTING_IN)
                ->whereNotIn('imd.movement_detail_id', $visited)
                ->pluck('imd.movement_detail_id')
                ->toArray();

            if (! empty($newIds)) {
                $sortedIds = array_merge($sortedIds, $newIds);
                $allIds    = array_merge($allIds, $newIds);
                $visited   = array_merge($visited, $newIds);
            }
        } while (! empty($newIds));

        // 3) جلب المفرزات
        $sortedDetails = ! empty($sortedIds)
            ? InventoryMovementDetail::query()
                ->with(['item', 'type', 'unit'])
                ->whereIn('movement_detail_id', $sortedIds)
                ->get()
            : collect();

        // 4) دمج الدفعات الأصلية + المفرزات
        $allDetails = $originalDetails->merge($sortedDetails);
        $detailIds  = $allDetails->pluck('movement_detail_id')->all();

        // 5) الموزّع الفعلي من كل دفعة (بوحدة الدفعة: quantity_base، مع استثناء التوزيع الحالي إن وجد)
        $distributedQuery = DistributionDetail::query()
            ->select('movement_detail_id', DB::raw('SUM(CASE WHEN quantity_base > 0 THEN quantity_base ELSE quantity END) as total'))
            ->whereIn('movement_detail_id', $detailIds)
            ->whereNotNull('distribution_id')
            ->whereHas('distribution');

        if ($excludeId !== null) {
            $distributedQuery->where('distribution_id', '!=', $excludeId);
        }

        $distributed = $distributedQuery
            ->groupBy('movement_detail_id')
            ->pluck('total', 'movement_detail_id');

        // 6) المصروف من كل دفعة (sorting_out)
        $sortedOut = ! empty($detailIds)
            ? DB::table('inventory_movement_details as imd')
                ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
                ->whereIn('imd.lot_source_detail_id', $detailIds)
                ->where('im.movement_type', InventoryMovement::TYPE_SORTING_OUT)
                ->select('imd.lot_source_detail_id', DB::raw('SUM(imd.quantity) as total'))
                ->groupBy('imd.lot_source_detail_id')
                ->pluck('total', 'lot_source_detail_id')
            : collect();

        // 7) بناء الصفوف
        $rows = $allDetails->map(function ($d) use ($distributed, $sortedOut, $invoice, $sortedIds) {
            $mdId  = $d->movement_detail_id;
            $dist  = (float) ($distributed[$mdId] ?? 0);
            $sort  = (float) ($sortedOut[$mdId] ?? 0);
            $avail = max(0.0, (float) $d->quantity - $dist - $sort);

            return [
                'id'                  => $mdId,
                'movement_id'         => $d->movement_id,
                'purchase_invoice_id' => $invoice->purchase_invoice_id,
                'item_name'           => $d->item?->itemName2 ?? '—',
                'type_name'           => $d->type?->name ?? '—',
                'unit_id'             => $d->unit_id,
                'unit_name'           => $d->unit?->UnitName ?? '—',
                'code'                => $d->code ?? '—',
                'quantity'            => (float) $d->quantity,
                'distributed'         => $dist,
                'sorted_out'          => $sort,
                'available'           => $avail,
                'unit_cost'           => (float) $d->unit_cost,
                'sale_price'          => (float) $d->sale_price,
                'is_sorted'           => in_array($mdId, $sortedIds, true),
            ];
        })->filter(fn ($r) => $r['available'] > 0.000001)->values();

        return response()->json([
            'success' => true,
            'invoice' => [
                'id'             => $invoice->purchase_invoice_id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date'   => optional($invoice->invoice_date)->format('Y-m-d'),
                'supplier'       => $invoice->supplierAccount?->accName ?? '—',
                'warehouse'      => $invoice->warehouse?->StockName ?? '—',
                'currency_code'  => $invoice->coin?->coinsCode ?? null,
            ],
            'data' => $rows,
        ]);
    }

    // ============================================================
    // بحث العملاء
    // ============================================================
    public function customers(Request $request)
    {
        $term = trim((string) $request->input('q', ''));

        $query = Customer::query()
            ->with('account')
            ->where('is_active', 1);

        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('CustomersName2', 'like', "%{$term}%")
                    ->orWhere('CusPhone', 'like', "%{$term}%");
            });
        }

        $rows = $query->orderBy('CustomersName2')
            ->limit(50)
            ->get()
            ->map(fn ($c) => [
                'id'    => $c->CustomersID,
                'code'  => $c->account?->accCode ?? '',
                'name'  => $c->CustomersName2,
                'phone' => $c->CusPhone ?? '',
            ]);

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // ============================================================
    // بحث حسابات الدفع
    // ============================================================
    public function paymentAccounts(Request $request)
    {
        $term   = trim((string) $request->input('q', ''));
        $method = (int) $request->input('method', 0);

        $query = CharAccount::query();

        if ($method === 1) {
            $query->where('accCode', 'like', '1101%');
        } elseif ($method === 2) {
            $query->where('accCode', 'like', '1102%');
        }

        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('accName', 'like', "%{$term}%")
                    ->orWhere('accCode', 'like', "%{$term}%");
            });
        }

        $rows = $query->orderBy('accCode')
            ->orderBy('accName')
            ->limit(50)
            ->get()
            ->map(fn ($a) => [
                'id'   => $a->accountID,
                'code' => $a->accCode ?? '',
                'name' => $a->accName ?? '',
            ]);

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // ============================================================
    // حفظ / تحديث توزيع كامل
    // ============================================================
    public function save(Request $request)
    {
        $validated = $request->validate([
            'id'                           => ['nullable', 'integer', 'exists:distributions,id'],
            'distribution_date'            => ['required', 'date_format:Y-m-d'],
            'notes'                        => ['nullable', 'string', 'max:2000'],
            'details'                      => ['required', 'array', 'min:1'],
            'details.*.movement_detail_id' => ['required', 'integer', 'exists:inventory_movement_details,movement_detail_id'],
            'details.*.customer_id'        => ['required', 'integer', 'exists:customers,CustomersID'],
            'details.*.quantity'           => ['required', 'numeric', 'min:0.000001'],
            'details.*.sale_price'         => ['required', 'numeric', 'min:0'],
            'details.*.type_id'            => ['required', 'integer', 'exists:type,id'],
            'details.*.unit_id'            => ['required', 'integer', 'exists:units,UnitID'],
            'details.*.unit_weight'        => ['nullable', 'numeric', 'gt:0'],
        ]);

        $isUpdate = ! empty($validated['id']);
        $existing = $isUpdate ? Distribution::findOrFail($validated['id']) : null;

        if ($existing && $existing->status === Distribution::STATUS_INVOICED) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن تعديل هذا التوزيع لأنه مفوتر بالكامل.',
            ], 422);
        }

        $lock = Cache::lock('distribution_save_lock', 15);
        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'عملية حفظ أخرى لتوزيع قيد التنفيذ، يرجى المحاولة بعد قليل.',
            ], 409);
        }

        try {
            $requested = [];
            foreach ($validated['details'] as $row) {
                $mdId = (int) $row['movement_detail_id'];
                $requested[$mdId] = true;
            }

            $notesToStore = $validated['notes'] ?? null;

            return DB::transaction(function () use ($validated, $existing, $isUpdate, $requested, $notesToStore) {
                $movementDetails = InventoryMovementDetail::with(['movement', 'item'])
                    ->whereIn('movement_detail_id', array_keys($requested))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('movement_detail_id');

                $rootMap = $this->resolveRootPurchaseInvoiceIds(array_keys($requested));
                $rootInvoices = [];
                foreach (array_keys($requested) as $mdId) {
                    $rootId = $rootMap[$mdId] ?? null;
                    if ($rootId === null) {
                        $md = $movementDetails->get($mdId);
                        $itemName = $md?->item?->itemName2 ?? "#{$mdId}";
                        throw ValidationException::withMessages([
                            'details' => "الصنف «{$itemName}» ليس من فاتورة شراء (ولا من فرز مرتبط بفاتورة).",
                        ]);
                    }
                    $rootInvoices[$mdId] = $rootId;
                }

                // تحقق خادمي: لا توزيع من فاتورة شراء غير مرحّلة
                $rootIds = array_values(array_unique(array_filter($rootInvoices)));

                if (! empty($rootIds)) {
                    $unpostedNumbers = PurchaseInvoice::query()
                        ->whereIn('purchase_invoice_id', $rootIds)
                        ->where('is_posted', 0)
                        ->pluck('invoice_number');

                    if ($unpostedNumbers->isNotEmpty()) {
                        throw ValidationException::withMessages([
                            'details' => 'لا يمكن التوزيع من فاتورة شراء غير مرحّلة: '
                                . $unpostedNumbers->implode('، '),
                        ]);
                    }
                }

                $unitIds = collect($validated['details'])->pluck('unit_id')
                    ->merge($movementDetails->pluck('unit_id'))
                    ->filter()->unique()->values();
                $unitsById = Unit::whereIn('UnitID', $unitIds)->get()->keyBy('UnitID');

                $rowsPrepared = [];
                $requestedBase = [];
                foreach ($validated['details'] as $row) {
                    $source = $movementDetails->get((int) $row['movement_detail_id']);
                    $conv = $this->convertRowQuantity($source, $row, $unitsById);
                    $conv['row'] = $row;
                    $conv['source'] = $source;
                    $rowsPrepared[] = $conv;
                    $mdId = (int) $row['movement_detail_id'];
                    $requestedBase[$mdId] = ($requestedBase[$mdId] ?? 0.0) + (float) $conv['quantity_base'];
                }

                /* F-3: المتاح للحجز = الرصيد الفعلي بعد كل الحركات
                   (بيع/فرز/مرتجع شراء — يُحسب عبر batchRemainingMap)
                   − الحجوزات النشطة لتوزيعات أخرى.
                   لا يُخصم صف التوزيع نفسه مرتين: هذه الشاشة لا تُنشئ حركة. */
                $actualRemaining = $this->actualRemainingByBatch(array_keys($requested));

                $reservedQuery = DistributionDetail::query()
                    ->select('movement_detail_id', DB::raw('SUM(quantity_base) as total'))
                    ->whereIn('movement_detail_id', array_keys($requested))
                    ->whereNull('sales_invoice_id')
                    ->whereNull('invoiced_at')
                    ->whereHas('distribution', fn ($q) => $q->where('status', '!=', Distribution::STATUS_CANCELLED))
                    ->lockForUpdate();

                if ($existing) {
                    $reservedQuery->where('distribution_id', '!=', $existing->getKey());
                }

                $reservedByBatch = $reservedQuery->groupBy('movement_detail_id')->pluck('total', 'movement_detail_id');

                foreach ($requestedBase as $mdId => $qtyBaseTotal) {
                    $source = $movementDetails->get($mdId);
                    if (! $source) {
                        throw ValidationException::withMessages([
                            'details' => "الصنف رقم {$mdId} غير موجود.",
                        ]);
                    }

                    $available = max(
                        0.0,
                        (float) ($actualRemaining[$mdId] ?? 0.0)
                            - (float) ($reservedByBatch[$mdId] ?? 0.0)
                    );

                    if ($qtyBaseTotal > $available + 0.000001) {
                        $itemName = $source->item?->itemName2 ?? 'الصنف';
                        throw ValidationException::withMessages([
                            'details' => "الكمية المتاحة لـ «{$itemName}» هي {$available} فقط (المطلوب {$qtyBaseTotal} بوحدة الدفعة).",
                        ]);
                    }
                }

                if ($existing) {
                    $distribution = $existing;

                    $distribution->update([
                        'distribution_date' => $validated['distribution_date'],
                        'notes'             => $notesToStore,
                    ]);

                    $distribution->details()->whereNull('sales_invoice_id')->delete();
                } else {
                    $distribution = Distribution::create([
                        'code'              => Distribution::nextCode(),
                        'distribution_date' => $validated['distribution_date'],
                        'status'            => Distribution::STATUS_DRAFT,
                        'notes'             => $notesToStore,
                        'created_by'        => Auth::id(),
                    ]);
                }

                $distributionKey = $distribution->getKey();

                foreach ($rowsPrepared as $p) {
                    $row    = $p['row'];
                    $source = $p['source'];
                    $mdId   = (int) $row['movement_detail_id'];
                    $salePrice = (float) ($row['sale_price'] ?? $source->sale_price ?? 0);

                    DistributionDetail::create([
                        'distribution_id'     => $distributionKey,
                        'purchase_invoice_id' => $rootInvoices[$mdId],
                        'movement_id'         => $source->movement_id,
                        'movement_detail_id'  => $mdId,
                        'customer_id'         => (int) $row['customer_id'],
                        'type_id'             => (int) $row['type_id'],
                        'unit_id'             => (int) $row['unit_id'],
                        'unit_weight'         => $p['unit_weight'] !== null ? (float) $p['unit_weight'] : null,
                        'quantity'            => (float) $p['quantity'],
                        'quantity_base'       => (float) $p['quantity_base'],
                        'unit_cost'           => (float) $p['unit_cost'],
                        'sale_price'          => $salePrice,
                        'total'               => round((float) $p['quantity'] * $salePrice, 6),
                    ]);
                }

                $this->syncDistributionMovement($distribution);

                $distribution->log(
                    $isUpdate ? 'updated' : 'created',
                    $isUpdate ? "تم تحديث التوزيع {$distribution->code}" : "تم إنشاء التوزيع {$distribution->code}",
                    ['details_count' => count($validated['details'])]
                );

                return response()->json([
                    'success' => true,
                    'message' => $isUpdate ? 'تم تحديث التوزيع.' : 'تم حفظ التوزيع.',
                    'id'      => $distributionKey,
                    'code'    => $distribution->code,
                ]);
            });
        } finally {
            $lock->release();
        }
    }

    // ============================================================
    // التحويل الخادمي للوحدات (bcmath بدقة 6 منازل)
    // ============================================================
    private function unitFactorGrams(?Unit $unit, ?string $pieceWeightGrams): ?string
    {
        if (! $unit) {
            return null;
        }

        if ($unit->isCounting()) {
            return ($pieceWeightGrams !== null && bccomp($pieceWeightGrams, '0', 6) > 0)
                ? $pieceWeightGrams
                : null;
        }

        if ($unit->isWeight()) {
            $f = $unit->factor();
            return $f > 0 ? number_format($f, 4, '.', '') : null;
        }

        return null;
    }

    /**
     * @param  Collection<int|string, Unit>  $unitsById
     * @return array{quantity:string, quantity_base:string, unit_cost:string, unit_weight:?string}
     */
    private function convertRowQuantity(InventoryMovementDetail $source, array $row, Collection $unitsById): array
    {
        $qty      = (float) $row['quantity'];
        $qtyStr   = number_format($qty, 6, '.', '');
        $chosenId = (int) $row['unit_id'];
        $batchId  = $source->unit_id !== null ? (int) $source->unit_id : null;
        $pieceW   = isset($row['unit_weight']) && $row['unit_weight'] !== null && (float) $row['unit_weight'] > 0
            ? number_format((float) $row['unit_weight'], 6, '.', '')
            : null;

        $chosenUnit = $unitsById->get($chosenId);
        $storedWeight = ($chosenUnit && $chosenUnit->isCounting())
            ? $pieceW
            : null;

        if ($batchId === null || $chosenId === $batchId) {
            return [
                'quantity'      => $qtyStr,
                'quantity_base' => $qtyStr,
                'unit_cost'     => number_format((float) ($source->unit_cost ?? 0), 6, '.', ''),
                'unit_weight'   => $storedWeight,
            ];
        }

        $itemName = $source->item?->itemName2 ?? "#{$source->movement_detail_id}";

        $gramsChosen = $this->unitFactorGrams($chosenUnit, $pieceW);
        if ($gramsChosen === null) {
            $chosenName = $chosenUnit?->UnitName ?? "#{$chosenId}";
            $reason = ($chosenUnit && $chosenUnit->isUnclassified())
                ? "الوحدة «{$chosenName}» غير مصنفة في شاشة الوحدات ولا يمكن التحويل منها/إليها — راجع المدير لتصنيفها"
                : "وزن الحبة بالجرام إلزامي عندما تكون وحدة التوزيع وحدة عدّ";
            throw ValidationException::withMessages([
                'details' => "الصنف «{$itemName}»: {$reason}.",
            ]);
        }

        $batchUnit = $unitsById->get($batchId);
        $gramsBatch = $this->unitFactorGrams($batchUnit, $pieceW);
        if ($gramsBatch === null || bccomp($gramsBatch, '0', 6) === 0) {
            $batchName = $batchUnit?->UnitName ?? "#{$batchId}";
            $reason = ($batchUnit && $batchUnit->isUnclassified())
                ? "وحدة الدفعة «{$batchName}» غير مصنفة في شاشة الوحدات ولا يمكن التحويل إليها — راجع المدير لتصنيفها"
                : "لا يمكن التحويل إلى وحدة الدفعة — أدخل وزن الحبة أو اضبط معامل التحويل في شاشة الوحدات";
            throw ValidationException::withMessages([
                'details' => "الصنف «{$itemName}»: {$reason}.",
            ]);
        }

        $qtyBase = bcdiv(bcmul($qtyStr, $gramsChosen, 6), $gramsBatch, 6);

        if (bccomp($qtyBase, '0.000001', 6) < 0) {
            throw ValidationException::withMessages([
                'details' => "الصنف «{$itemName}»: الكمية المحوّلة إلى وحدة الدفعة غير صحيحة.",
            ]);
        }

        $unitCostBase = (float) ($source->unit_cost ?? 0);
        $unitCostChosen = '0';
        if ($unitCostBase > 0 && bccomp($qtyStr, '0', 6) > 0) {
            $unitCostChosen = bcmul(
                bcdiv($qtyBase, $qtyStr, 6),
                number_format($unitCostBase, 6, '.', ''),
                6
            );
        }

        return [
            'quantity'      => $qtyStr,
            'quantity_base' => $qtyBase,
            'unit_cost'     => $unitCostChosen,
            'unit_weight'   => $storedWeight,
        ];
    }

    private function recomputeBaseForDetail(DistributionDetail $detail, float $newQty): float
    {
        $md = $detail->movementDetail;
        if (! $md) {
            return round($newQty, 6);
        }

        $batchUnitId  = $md->unit_id !== null ? (int) $md->unit_id : null;
        $chosenUnitId = $detail->unit_id !== null ? (int) $detail->unit_id : $batchUnitId;

        if ($batchUnitId === null || $chosenUnitId === $batchUnitId) {
            return round($newQty, 6);
        }

        $units = Unit::whereIn('UnitID', [$chosenUnitId, $batchUnitId])->get()->keyBy('UnitID');
        $pieceW = ($detail->unit_weight !== null && (float) $detail->unit_weight > 0)
            ? number_format((float) $detail->unit_weight, 6, '.', '')
            : null;

        $gramsChosen = $this->unitFactorGrams($units->get($chosenUnitId), $pieceW);
        $gramsBatch  = $this->unitFactorGrams($units->get($batchUnitId), $pieceW);

        if ($gramsChosen === null || $gramsBatch === null || bccomp($gramsBatch, '0', 6) === 0) {
            return (float) $detail->quantity_base > 0
                ? (float) $detail->quantity_base
                : round($newQty, 6);
        }

        return (float) bcdiv(
            bcmul(number_format($newQty, 6, '.', ''), $gramsChosen, 6),
            $gramsBatch,
            6
        );
    }

    // ============================================================
    // التوزيع حجز مخزون فقط (F-2)
    // ============================================================
    /**
     * شاشة التوزيع تحجز كمية ولا تنقل الملكية ولا تخصم المخزون:
     *  - لا حركة خروج مخزون عند الحفظ.
     *  - لا قيد محاسبي، ولا إيراد، ولا COGS.
     *  - الرصيد الفعلي لا يتغير، والمتاح للحجز/البيع هو ما ينخفض.
     *
     * تُحذف فقط حركة "توزيع" قديمة (من إصدار سابق) لهذا التوزيع غير
     * المفوتر، لأن الخصم صار يحدث مرة واحدة عند البيع الفعلي.
     */
    protected function syncDistributionMovement(Distribution $distribution): void
    {
        if ($distribution->status === Distribution::STATUS_INVOICED) {
            return;
        }

        $this->deleteDistributionMovement((int) $distribution->getKey());
    }

    protected function deleteDistributionMovement(int $distributionId): void
    {
        $movements = InventoryMovement::query()
            ->where('source_type', InventoryMovement::SOURCE_DISTRIBUTION)
            ->where('source_id', $distributionId)
            ->get();

        foreach ($movements as $movement) {
            $movement->details()->delete();
            $movement->delete();
        }
    }

    /**
     * الرصيد الفعلي المتبقي لكل دفعة (بدون خصم الحجوزات).
     *
     * يعتمد على المعادلة الموحّدة في InventoryService::batchRemainingMap:
     * كل الصادر المرتبط بالدفعة (بيع/فرز/مرتجع) + الصادر التاريخي غير
     * المرتبط موزّعاً FIFO في الذاكرة.
     *
     * @param  array<int, int|string>  $mdIds
     * @return array<int, float>
     */
    protected function actualRemainingByBatch(array $mdIds): array
    {
        $mdIds = array_values(array_unique(array_map('intval', $mdIds)));

        if (empty($mdIds)) {
            return [];
        }

        $rows = InventoryMovementDetail::query()
            ->whereIn('movement_detail_id', $mdIds)
            ->get(['movement_detail_id', 'item_id', 'warehouse_id', 'unit_id', 'supplier_account_id']);

        $inventory = app(\App\Services\Inventory\InventoryService::class);
        $groups = [];

        foreach ($rows as $row) {
            $key = $row->item_id . '|' . $row->warehouse_id . '|'
                . ($row->unit_id ?? 'null') . '|' . ($row->supplier_account_id ?? 'null');

            $groups[$key] = [
                'item_id'             => (int) $row->item_id,
                'warehouse_id'        => (int) $row->warehouse_id,
                'unit_id'             => $row->unit_id !== null ? (int) $row->unit_id : null,
                'supplier_account_id' => $row->supplier_account_id !== null ? (int) $row->supplier_account_id : null,
            ];
        }

        $result = [];

        foreach ($groups as $group) {
            $result += $inventory->batchRemainingMap(
                $group['item_id'],
                $group['warehouse_id'],
                $group['unit_id'],
                $group['supplier_account_id'],
                true
            );
        }

        return $result;
    }

    /**
     * @param  array<int, int|string>  $mdIds
     * @return array<int, int|null>
     */
    private function resolveRootPurchaseInvoiceIds(array $mdIds): array
    {
        $result     = [];
        $pendingMap = [];
        foreach ($mdIds as $id) {
            $id = (int) $id;
            $pendingMap[$id][] = $id;
        }

        $loaded = InventoryMovementDetail::query()
            ->with('movement:movement_id,source_type,source_id')
            ->whereIn('movement_detail_id', array_keys($pendingMap))
            ->get()
            ->keyBy('movement_detail_id');

        $maxDepth = 25;

        while ($pendingMap && $maxDepth-- > 0) {
            $nextLevel = [];

            foreach ($pendingMap as $nodeId => $origIds) {
                $current = $loaded->get($nodeId);

                if (! $current) {
                    foreach ($origIds as $origId) {
                        $result[$origId] = null;
                    }
                    continue;
                }

                $movement = $current->movement;

                if ($movement && $movement->source_type === InventoryMovement::SOURCE_PURCHASE_INVOICE) {
                    foreach ($origIds as $origId) {
                        $result[$origId] = (int) $movement->source_id;
                    }
                    continue;
                }

                if (! $current->lot_source_detail_id) {
                    foreach ($origIds as $origId) {
                        $result[$origId] = null;
                    }
                    continue;
                }

                $parentId = (int) $current->lot_source_detail_id;
                foreach ($origIds as $origId) {
                    $nextLevel[$parentId][] = $origId;
                }
            }

            if (! $nextLevel) {
                $pendingMap = [];
                break;
            }

            $parents = InventoryMovementDetail::query()
                ->with('movement:movement_id,source_type,source_id')
                ->whereIn('movement_detail_id', array_keys($nextLevel))
                ->get()
                ->keyBy('movement_detail_id');

            foreach ($parents as $pid => $parent) {
                $loaded->put($pid, $parent);
            }

            $pendingMap = $nextLevel;
        }

        foreach ($pendingMap as $origIds) {
            foreach ($origIds as $origId) {
                $result[$origId] = null;
            }
        }

        return $result;
    }

    // ============================================================
    // عرض توزيع (كامل)
    // ============================================================
    public function show(int $id)
    {
        $dist = Distribution::with([
            'details.customer',
            'details.type',
            'details.unit',
            'details.purchaseInvoice.coin',
            'details.purchaseInvoice.supplierAccount:accountID,accName',
            'details.movementDetail.item',
            'details.movementDetail.type',
            'details.movementDetail.unit',
        ])->findOrFail($id);

        $detailsSuppliers = $dist->details
            ->mapWithKeys(fn ($d) => [
                $d->purchase_invoice_id => $d->purchaseInvoice?->supplierAccount?->accName,
            ])
            ->filter()
            ->all();

        $rows = $dist->details->map(fn ($d) => [
            'id'                  => $d->getKey(),
            'movement_detail_id'  => $d->movement_detail_id,
            'movement_id'         => $d->movement_id,
            'purchase_invoice_id' => $d->purchase_invoice_id,
            'invoice_number'      => $d->purchaseInvoice?->invoice_number,
            'customer_id'         => $d->customer_id,
            'customer_name'       => $d->customer?->CustomersName2,
            'customer_phone'      => $d->customer?->CusPhone,
            'item_name'           => $d->movementDetail?->item?->itemName2 ?? '—',
            'type_id'             => $d->type_id,
            'type_name'           => $d->type?->name ?? $d->movementDetail?->type?->name ?? '—',
            'unit_id'             => $d->unit_id,
            'unit_name'           => $d->unit?->UnitName ?? $d->movementDetail?->unit?->UnitName ?? '—',
            'unit_weight'         => $d->unit_weight !== null ? (float) $d->unit_weight : null,
            'quantity_base'       => (float) $d->quantity_base > 0 ? (float) $d->quantity_base : (float) $d->quantity,
            'code'                => $d->movementDetail?->code ?? '—',
            'quantity'            => (float) $d->quantity,
            'unit_cost'           => (float) $d->unit_cost,
            'sale_price'          => (float) $d->sale_price,
            'total'               => (float) $d->total > 0 ? (float) $d->total : round((float) $d->quantity * (float) $d->sale_price, 6),
            'total_cost'          => round((float) $d->unit_cost * (float) $d->quantity, 6),
            'total_sale'          => round((float) $d->quantity * (float) $d->sale_price, 6),
            'sales_invoice_id'    => $d->sales_invoice_id,
            'invoiced_at'         => optional($d->invoiced_at)->format('Y-m-d H:i'),
            'is_invoiced'         => $d->invoiced_at !== null || $d->sales_invoice_id !== null,
        ]);

        $customersSet = $rows->pluck('customer_id')->unique()->count();
        $qtyByUnit    = [];
        $totalCost    = 0.0;
        $totalSale    = 0.0;
        foreach ($rows as $r) {
            $u = $r['unit_name'] ?: '—';
            $qtyByUnit[$u] = ($qtyByUnit[$u] ?? 0) + $r['quantity'];
            $totalCost += $r['total_cost'];
            $totalSale += $r['total_sale'];
        }

        $cleanNotes = $dist->notes;
        if (! empty($cleanNotes) && str_starts_with(trim($cleanNotes), '{')) {
            $decoded = json_decode($cleanNotes, true);
            if (is_array($decoded) && isset($decoded['_unit_meta'])) {
                $cleanNotes = $decoded['text'] ?? null;
            }
        }

        // أسماء الرعوي المرتبطة بتوزيعات هذه العملية — تُعرض مع تاريخ التوزيع الفعلي
        // (ولا يُستخدم تاريخ فاتورة الشراء بدلاً منه).
        $supplierNames = $rows
            ->map(fn ($r) => $detailsSuppliers[$r['purchase_invoice_id']] ?? null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'header'  => [
                'id'                => $dist->getKey(),
                'code'              => $dist->code,
                'distribution_date' => optional($dist->distribution_date)->format('Y-m-d'),
                'suppliers'         => $supplierNames,
                'supplier_label'    => $supplierNames ? implode('، ', $supplierNames) : '—',
                'status'            => $dist->status,
                'status_label'      => $dist->isDraft() ? 'مسودة' : 'مفوتر',
                'notes'             => $cleanNotes,
                'is_draft'          => $dist->isDraft(),
            ],
            'summary' => [
                'details_count'   => $rows->count(),
                'customers_count' => $customersSet,
                'qty_by_unit'     => $qtyByUnit,
                'total_cost'      => $totalCost,
                'total_sale'      => $totalSale,
            ],
            'details' => $rows,
        ]);
    }

    // ============================================================
    // حذف توزيع بالكامل (يمنع الحذف إذا كان يحتوي على صفوف مفوترة)
    // ============================================================
    public function destroy(int $id)
    {
        $dist = Distribution::with('details')->findOrFail($id);
        $distId = (int) $dist->getKey();

        if ($dist->status === Distribution::STATUS_INVOICED || $dist->details()->whereNotNull('sales_invoice_id')->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف هذا التوزيع لأنه يحتوي على بنود مفوترة بالفعل. يجب إلغاء/حذف فواتير المبيعات أولاً.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $this->deleteDistributionMovement($distId);
            $dist->details()->delete();
            $dist->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'تم حذف التوزيع بنجاح.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'تعذر حذف التوزيع: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * إلغاء الحجز (F-2) — لا حركة مخزون ولا قيد محاسبي:
     *  - تُغيّر الحالة إلى cancelled فتُحرَّر الكمية المحجوزة.
     *  - الصفوف تبقى للسجل، ولا تُحذف.
     *  - لا يمكن إلغاء الحجز مرتين (الحالة هي الحارس داخل قفل الصف).
     *  - لا يُلغى حجز بدأت فواتيره.
     */
    public function cancel(int $id)
    {
        $dist = Distribution::findOrFail($id);

        if ($dist->status === Distribution::STATUS_CANCELLED) {
            return response()->json([
                'success' => false,
                'message' => 'هذا الحجز ملغى مسبقاً.',
            ], 422);
        }

        if ($dist->status === Distribution::STATUS_INVOICED
            || $dist->details()->whereNotNull('sales_invoice_id')->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن إلغاء حجز صدرت له فواتير بيع. ألغِ الفواتير أولاً.',
            ], 422);
        }

        return DB::transaction(function () use ($id) {
            $locked = Distribution::lockForUpdate()->findOrFail($id);

            if ($locked->status === Distribution::STATUS_CANCELLED) {
                return response()->json([
                    'success' => false,
                    'message' => 'هذا الحجز ملغى مسبقاً.',
                ], 422);
            }

            $locked->update(['status' => Distribution::STATUS_CANCELLED]);

            $locked->log(
                'cancelled',
                "تم إلغاء الحجز {$locked->code} — أُفرجت الكمية المحجوزة",
                ['released' => true]
            );

            return response()->json([
                'success' => true,
                'message' => 'تم إلغاء الحجز وتحرير الكمية المحجوزة.',
            ]);
        });
    }

    // ============================================================
    // قائمة التوزيعات (سجل)
    // ============================================================
    public function list(Request $request)
    {
        $q = Distribution::query()
            ->with([
                'details:id,distribution_id,customer_id,purchase_invoice_id,quantity,unit_cost,sale_price,sales_invoice_id,invoiced_at',
                'details.purchaseInvoice:purchase_invoice_id,account_id',
                'details.purchaseInvoice.supplierAccount:accountID,accName',
            ]);

        if ($request->filled('status')) {
            $q->where('status', $request->input('status'));
        }

        if ($request->filled('date_from')) {
            $q->whereDate('distribution_date', '>=', $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $q->whereDate('distribution_date', '<=', $request->input('date_to'));
        }
        if ($request->filled('search')) {
            $q->where('code', 'like', '%' . $request->input('search') . '%');
        }
        if ($request->filled('customer_id')) {
            $q->whereHas('details', fn ($d) => $d->where('customer_id', (int) $request->input('customer_id')));
        }

        $rows = $q->orderByDesc('id')
            ->limit(300)
            ->get()
            ->map(function ($d) {
                $customersCount = $d->details->pluck('customer_id')->unique()->count();
                $totalCost = 0.0;
                $totalSale = 0.0;
                $invoicedCount = 0;

                foreach ($d->details as $r) {
                    $totalCost += (float) $r->quantity * (float) $r->unit_cost;
                    $totalSale += (float) $r->quantity * (float) $r->sale_price;
                    if ($r->sales_invoice_id !== null || $r->invoiced_at !== null) {
                        $invoicedCount++;
                    }
                }

                $suppliers = $d->details
                    ->map(fn ($r) => $r->purchaseInvoice?->supplierAccount?->accName)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                return [
                    'id'                => $d->getKey(),
                    'code'              => $d->code,
                    'distribution_date' => optional($d->distribution_date)->format('Y-m-d'),
                    'suppliers'         => $suppliers,
                    'supplier_label'    => $suppliers ? implode('، ', $suppliers) : '—',
                    'status'            => $d->status,
                    'status_label'      => $d->isDraft() ? 'مسودة' : 'مفوتر',
                    'details_count'     => $d->details->count(),
                    'customers_count'   => $customersCount,
                    'invoiced_count'    => $invoicedCount,
                    'has_invoiced'      => $invoicedCount > 0 || $d->status === Distribution::STATUS_INVOICED,
                    'total_cost'        => $totalCost,
                    'total_sale'        => $totalSale,
                ];
            });

        $stats = [
            'total'    => Distribution::count(),
            'draft'    => Distribution::where('status', 'draft')->count(),
            'invoiced' => Distribution::where('status', 'invoiced')->count(),
        ];

        return response()->json([
            'success' => true,
            'data'    => $rows,
            'stats'   => $stats,
        ]);
    }

    // ============================================================
    // إحصائيات
    // ============================================================
    public function stats()
    {
        return response()->json([
            'success' => true,
            'data'    => [
                'total'    => Distribution::count(),
                'draft'    => Distribution::where('status', 'draft')->count(),
                'invoiced' => Distribution::where('status', 'invoiced')->count(),
            ],
        ]);
    }

    // ============================================================
    // توزيعات عميل (غير مفوترة)
    // ============================================================
    public function customerDistributions(int $customerId)
    {
        $customer = Customer::with('account')->findOrFail($customerId);

        $distributions = Distribution::query()
            ->with(['details' => function ($q) use ($customerId) {
                $q->where('customer_id', $customerId)
                    ->whereNull('sales_invoice_id')
                    ->with([
                        'type',
                        'unit',
                        'purchaseInvoice.coin',
                        'movementDetail.item',
                        'movementDetail.type',
                        'movementDetail.unit',
                    ]);
            }])
            ->whereHas('details', function ($q) use ($customerId) {
                $q->where('customer_id', $customerId)->whereNull('sales_invoice_id');
            })
            ->orderByDesc('id')
            ->get();

        $firstInvoice = $distributions->first()?->details->first()?->purchaseInvoice;
        $coinCode     = $firstInvoice?->coin?->coinsCode ?? $this->systemCoinCode();
        $exchangeRate = (float) ($firstInvoice?->exchange_rate ?: 1);

        return response()->json([
            'success'  => true,
            'customer' => [
                'id'    => $customer->CustomersID,
                'name'  => $customer->CustomersName2,
                'phone' => $customer->CusPhone,
                'code'  => $customer->account?->accCode ?? '',
            ],
            'currency' => [
                'code'          => $coinCode,
                'exchange_rate' => $exchangeRate,
            ],
            'data' => $distributions->map(fn ($d) => [
                'id'                => $d->getKey(),
                'code'              => $d->code,
                'distribution_date' => optional($d->distribution_date)->format('Y-m-d'),
                'details'           => $d->details->map(fn ($row) => [
                    'id'             => $row->getKey(),
                    'invoice_number' => $row->purchaseInvoice?->invoice_number,
                    'item_name'      => $row->movementDetail?->item?->itemName2 ?? '—',
                    'type_name'      => $row->type?->name ?? $row->movementDetail?->type?->name ?? '—',
                    'unit_name'      => $row->unit?->UnitName ?? $row->movementDetail?->unit?->UnitName ?? '—',
                    'code'           => $row->movementDetail?->code ?? '—',
                    'quantity'       => (float) $row->quantity,
                    'unit_cost'      => (float) $row->unit_cost,
                    'sale_price'     => (float) $row->sale_price,
                ]),
            ]),
        ]);
    }

    // ============================================================
    // ملخص العميل
    // ============================================================
    public function customerSummary(Request $request)
    {
        $validated = $request->validate([
            'customer_id'     => ['required', 'integer', 'exists:customers,CustomersID'],
            'invoiced_filter' => ['nullable', 'in:all,invoiced,not_invoiced'],
        ]);

        $customerId = (int) $validated['customer_id'];
        $filter     = $validated['invoiced_filter'] ?? 'all';

        $customer = Customer::with('account')->findOrFail($customerId);

        $q = DistributionDetail::query()
            ->with([
                'distribution:id,code,distribution_date,status',
                'type:id,name',
                'unit:UnitID,UnitName',
                'purchaseInvoice:purchase_invoice_id,invoice_number',
                'movementDetail.item:itemID,itemName2',
                'movementDetail.type:id,name',
                'movementDetail.unit:UnitID,UnitName',
            ])
            ->where('customer_id', $customerId);

        if ($filter === 'invoiced') {
            $q->whereNotNull('sales_invoice_id');
        }
        if ($filter === 'not_invoiced') {
            $q->whereNull('sales_invoice_id');
        }

        $rows = $q->orderByDesc('id')->get()->map(fn ($d) => [
            'id'             => $d->getKey(),
            'distribution'   => $d->distribution?->code,
            'dist_date'      => optional($d->distribution?->distribution_date)->format('Y-m-d'),
            'dist_status'    => $d->distribution?->status,
            'invoice_number' => $d->purchaseInvoice?->invoice_number,
            'item_name'      => $d->movementDetail?->item?->itemName2 ?? '—',
            'type_name'      => $d->type?->name ?? $d->movementDetail?->type?->name ?? '—',
            'unit_name'      => $d->unit?->UnitName ?? $d->movementDetail?->unit?->UnitName ?? '—',
            'code'           => $d->movementDetail?->code ?? '—',
            'quantity'       => (float) $d->quantity,
            'unit_cost'      => (float) $d->unit_cost,
            'sale_price'     => (float) $d->sale_price,
            'total_cost'     => (float) $d->quantity * (float) $d->unit_cost,
            'total_sale'     => (float) $d->quantity * (float) $d->sale_price,
            'is_invoiced'    => $d->sales_invoice_id !== null,
        ]);

        $qtyByUnit = [];
        $totalCost = 0.0;
        $totalSale = 0.0;
        $notInvoicedCost = 0.0;
        $notInvoicedQtyByUnit = [];

        foreach ($rows as $r) {
            $u = $r['unit_name'] ?: '—';
            $qtyByUnit[$u] = ($qtyByUnit[$u] ?? 0) + $r['quantity'];
            $totalCost += $r['total_cost'];
            $totalSale += $r['total_sale'];

            if (! $r['is_invoiced']) {
                $notInvoicedQtyByUnit[$u] = ($notInvoicedQtyByUnit[$u] ?? 0) + $r['quantity'];
                $notInvoicedCost += $r['total_cost'];
            }
        }

        return response()->json([
            'success'  => true,
            'customer' => [
                'id'    => $customer->CustomersID,
                'name'  => $customer->CustomersName2,
                'phone' => $customer->CusPhone,
                'code'  => $customer->account?->accCode ?? '',
            ],
            'summary' => [
                'rows_count'         => $rows->count(),
                'qty_by_unit'        => $qtyByUnit,
                'total_cost'         => $totalCost,
                'total_sale'         => $totalSale,
                'not_invoiced_count' => $rows->where('is_invoiced', false)->count(),
                'not_invoiced_qty'   => $notInvoicedQtyByUnit,
                'not_invoiced_cost'  => $notInvoicedCost,
            ],
            'data' => $rows,
        ]);
    }

    // ============================================================
    // بحث فواتير الشراء (سجل التوزيعات)
    // ============================================================
    public function searchInvoices(Request $request)
    {
        $date     = trim((string) $request->input('date', ''));
        $supplier = trim((string) $request->input('supplier', ''));
        $q        = trim((string) $request->input('q', ''));

        $query = PurchaseInvoice::query()
            ->with('supplierAccount')
            ->where('is_posted', 1);

        if ($date !== '') {
            $query->whereDate('invoice_date', $date);
        }

        if ($supplier !== '') {
            $query->whereHas('supplierAccount', fn ($s) => $s->where('accName', 'like', "%{$supplier}%"));
        }

        if ($q !== '') {
            $query->where(function ($sub) use ($q) {
                $sub->where('invoice_number', 'like', "%{$q}%")
                    ->orWhereHas('supplierAccount', fn ($s) => $s->where('accName', 'like', "%{$q}%"));
            });
        }

        $rows = $query->orderByDesc('purchase_invoice_id')
            ->limit(100)
            ->get()
            ->map(fn ($i) => [
                'id'       => $i->purchase_invoice_id,
                'number'   => $i->invoice_number,
                'date'     => optional($i->invoice_date)->format('Y-m-d'),
                'supplier' => $i->supplierAccount?->accName ?? '—',
                'total'    => (float) $i->total_in_invoice_currency,
            ]);

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // ============================================================
    // ملخص الفاتورة
    // ============================================================
    public function invoiceSummary(Request $request)
    {
        $validated = $request->validate([
            'invoice_id' => ['required', 'integer', 'exists:purchase_invoices,purchase_invoice_id'],
        ]);

        $invoiceId = (int) $validated['invoice_id'];
        $invoice   = PurchaseInvoice::with('supplierAccount')->findOrFail($invoiceId);

        $rows = DistributionDetail::query()
            ->with([
                'distribution:id,code,distribution_date,status',
                'customer:CustomersID,CustomersName2,CusPhone',
                'type:id,name',
                'unit:UnitID,UnitName',
                'movementDetail.item:itemID,itemName2',
                'movementDetail.type:id,name',
                'movementDetail.unit:UnitID,UnitName',
            ])
            ->where('purchase_invoice_id', $invoiceId)
            ->orderByDesc('id')
            ->get()
            ->map(fn ($d) => [
                'id'             => $d->getKey(),
                'distribution'   => $d->distribution?->code,
                'dist_date'      => optional($d->distribution?->distribution_date)->format('Y-m-d'),
                'dist_status'    => $d->distribution?->status,
                'customer_id'    => $d->customer_id,
                'customer_name'  => $d->customer?->CustomersName2 ?? '—',
                'customer_phone' => $d->customer?->CusPhone,
                'item_name'      => $d->movementDetail?->item?->itemName2 ?? '—',
                'type_name'      => $d->type?->name ?? $d->movementDetail?->type?->name ?? '—',
                'unit_name'      => $d->unit?->UnitName ?? $d->movementDetail?->unit?->UnitName ?? '—',
                'code'           => $d->movementDetail?->code ?? '—',
                'quantity'       => (float) $d->quantity,
                'unit_cost'      => (float) $d->unit_cost,
                'sale_price'     => (float) $d->sale_price,
                'total_cost'     => (float) $d->quantity * (float) $d->unit_cost,
                'total_sale'     => (float) $d->quantity * (float) $d->sale_price,
                'is_invoiced'    => $d->sales_invoice_id !== null,
            ]);

        $qtyByUnit        = [];
        $totalCost        = 0.0;
        $totalSale        = 0.0;
        $itemsSet         = collect();
        $customersSet     = collect();
        $notInvoicedCount = 0;

        foreach ($rows as $r) {
            $u = $r['unit_name'] ?: '—';
            $qtyByUnit[$u]   = ($qtyByUnit[$u] ?? 0) + $r['quantity'];
            $totalCost      += $r['total_cost'];
            $totalSale      += $r['total_sale'];
            $itemsSet->push($r['item_name']);
            $customersSet->push($r['customer_id']);
            if (! $r['is_invoiced']) {
                $notInvoicedCount++;
            }
        }

        // قائمة العملاء الفريدة الذين تم التوزيع لهم من هذه الفاتورة (عرض قراءة فقط)
        $customersSummary = [];

        foreach ($rows as $r) {
            $cid = (int) $r['customer_id'];

            if (! isset($customersSummary[$cid])) {
                $customersSummary[$cid] = [
                    'id'                  => $cid,
                    'name'                => $r['customer_name'],
                    'phone'               => $r['customer_phone'],
                    'rows_count'          => 0,
                    'qty_by_unit'         => [],
                    'total_cost'          => 0.0,
                    'total_sale'          => 0.0,
                    'not_invoiced_count'  => 0,
                ];
            }

            $unit = $r['unit_name'] ?: '—';
            $customersSummary[$cid]['rows_count']++;
            $customersSummary[$cid]['qty_by_unit'][$unit] = ($customersSummary[$cid]['qty_by_unit'][$unit] ?? 0) + $r['quantity'];
            $customersSummary[$cid]['total_cost'] += $r['total_cost'];
            $customersSummary[$cid]['total_sale'] += $r['total_sale'];

            if (! $r['is_invoiced']) {
                $customersSummary[$cid]['not_invoiced_count']++;
            }
        }

        return response()->json([
            'success' => true,
            'invoice' => [
                'id'       => $invoice->purchase_invoice_id,
                'number'   => $invoice->invoice_number,
                'date'     => optional($invoice->invoice_date)->format('Y-m-d'),
                'supplier' => $invoice->supplierAccount?->accName ?? '—',
                'total'    => (float) $invoice->total_in_invoice_currency,
            ],
            'summary' => [
                'rows_count'         => $rows->count(),
                'items_count'        => $itemsSet->unique()->count(),
                'customers_count'    => $customersSet->unique()->count(),
                'qty_by_unit'        => $qtyByUnit,
                'total_cost'         => $totalCost,
                'total_sale'         => $totalSale,
                'not_invoiced_count' => $notInvoicedCount,
            ],
            'customers' => array_values($customersSummary),
            'data' => $rows,
        ]);
    }

    // ============================================================
    // إصدار فاتورة مبيعات
    // ============================================================
    public function issueInvoice(Request $request)
    {
        $validated = $request->validate([
            'customer_id'        => ['required', 'integer', 'exists:customers,CustomersID'],
            'distribution_ids'   => ['required', 'array', 'min:1'],
            'distribution_ids.*' => ['integer', 'exists:distributions,id'],
            'detail_ids'         => ['nullable', 'array'],
            'detail_ids.*'       => ['integer', 'exists:distribution_details,id'],
            'payment_method'     => ['required', 'integer', 'in:1,2,3'],
            'payment_account_id' => ['nullable', 'integer'],
            'statement'          => ['nullable', 'string', 'max:500'],
            'reference'          => ['nullable', 'string', 'max:100'],
            'invoice_date'       => ['nullable', 'date_format:Y-m-d'],
        ]);

        $customerId      = (int) $validated['customer_id'];
        $distributionIds = $validated['distribution_ids'];
        $paymentMethod   = (int) $validated['payment_method'];

        try {
            /** @var SalesInvoice $invoice */
            $invoice = app(\App\Services\Purchases\DistributionService::class)->issueInvoice(
                $customerId,
                $distributionIds,
                [
                    'detail_ids'         => $validated['detail_ids'] ?? null,
                    'payment_method'     => $paymentMethod,
                    'payment_account_id' => $validated['payment_account_id'] ?? null,
                    'statement'          => $validated['statement'] ?? null,
                    'reference'          => $validated['reference'] ?? null,
                    'invoice_date'       => $validated['invoice_date'] ?? null,
                ]
            );

            return response()->json([
                'success'          => true,
                'message'          => 'تم إصدار فاتورة المبيعات وترحيلها بنجاح.',
                'sales_invoice_id' => $invoice->sales_invoice_id,
                'invoice_number'   => $invoice->invoice_number,
            ]);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $firstMessage = collect($errors)->flatten()->first() ?: 'بيانات غير صحيحة';

            return response()->json([
                'success' => false,
                'message' => $firstMessage,
                'errors'  => $errors,
            ], 422);
        } catch (\RuntimeException $e) {
            $status = $e->getCode() === 409 ? 409 : 422;

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $status);
        } catch (\Throwable $e) {
            Log::error('issueInvoice failed', [
                'message'          => $e->getMessage(),
                'file'             => $e->getFile(),
                'line'             => $e->getLine(),
                'customer_id'      => $customerId,
                'distribution_ids' => $distributionIds,
                'payment_method'   => $paymentMethod,
                'user_id'          => Auth::id(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'فشل إصدار الفاتورة: ' . $e->getMessage(),
            ], 500);
        }
    }

    // ============================================================
    // إصدار جماعي: فاتورة مستقلة لكل عميل محدد من التوزيع
    // ============================================================
    public function issueBulkInvoices(Request $request)
    {
        $validated = $request->validate([
            'distribution_ids'   => ['required', 'array', 'min:1'],
            'distribution_ids.*' => ['integer', 'exists:distributions,id'],
            'customer_ids'       => ['required', 'array', 'min:1'],
            'customer_ids.*'     => ['integer', 'exists:customers,CustomersID'],
            'payment_method'     => ['required', 'integer', 'in:1,2,3'],
            'payment_account_id' => ['nullable', 'integer'],
            'statement'          => ['nullable', 'string', 'max:500'],
            'reference'          => ['nullable', 'string', 'max:100'],
            'invoice_date'       => ['nullable', 'date_format:Y-m-d'],
        ]);

        try {
            $results = app(\App\Services\Purchases\DistributionService::class)->issueBulkInvoices(
                $validated['distribution_ids'],
                $validated['customer_ids'],
                [
                    'payment_method'     => (int) $validated['payment_method'],
                    'payment_account_id' => $validated['payment_account_id'] ?? null,
                    'statement'          => $validated['statement'] ?? null,
                    'reference'          => $validated['reference'] ?? null,
                    'invoice_date'       => $validated['invoice_date'] ?? null,
                ]
            );

            $issued = collect($results)->where('success', true)->count();
            $failed = count($results) - $issued;

            $message = $failed === 0
                ? "تم إصدار {$issued} فاتورة بنجاح."
                : "تم إصدار {$issued} فاتورة، وفشل {$failed}.";

            return response()->json([
                'success' => true,
                'message' => $message,
                'results' => $results,
                'summary' => [
                    'total'  => count($results),
                    'issued' => $issued,
                    'failed' => $failed,
                ],
            ]);
        } catch (ValidationException $e) {
            $errors = $e->errors();

            return response()->json([
                'success' => false,
                'message' => collect($errors)->flatten()->first() ?: 'بيانات غير صحيحة',
                'errors'  => $errors,
            ], 422);
        } catch (\Throwable $e) {
            Log::error('issueBulkInvoices failed', [
                'message'          => $e->getMessage(),
                'distribution_ids' => $validated['distribution_ids'],
                'customer_ids'     => $validated['customer_ids'],
                'user_id'          => Auth::id(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'فشل الإصدار الجماعي: ' . $e->getMessage(),
            ], 500);
        }
    }

    // ============================================================
    // تحديث بيانات عميل داخل توزيع (كمية، سعر بيع، حذف صفوف)
    // يمنع تعديل أو حذف الصفوف المفوترة
    // ============================================================
    public function updateDistributionCustomer(Request $request, int $distributionId, int $customerId)
    {
        $validated = $request->validate([
            'items'              => ['nullable', 'array'],
            'items.*.id'         => ['required', 'integer', 'exists:distribution_details,id'],
            'items.*.quantity'   => ['required', 'numeric', 'min:0.000001'],
            'items.*.sale_price' => ['required', 'numeric', 'min:0.000001'],
            'deleted_ids'        => ['nullable', 'array'],
            'deleted_ids.*'      => ['integer', 'exists:distribution_details,id'],
        ]);

        $distribution = Distribution::findOrFail($distributionId);
        Customer::findOrFail($customerId);

        $deletedIds = collect($validated['deleted_ids'] ?? [])
            ->map(fn ($v) => (int) $v)
            ->unique()
            ->values();

        $updatedItems = collect($validated['items'] ?? [])
            ->reject(fn ($row) => $deletedIds->contains((int) $row['id']))
            ->values();

        $allTargetIds = $updatedItems->pluck('id')
            ->merge($deletedIds)
            ->unique()
            ->values();

        $existingDetails = DistributionDetail::query()
            ->where('distribution_id', $distributionId)
            ->where('customer_id', $customerId)
            ->whereIn('id', $allTargetIds)
            ->with(['movementDetail.item'])
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($existingDetails->count() !== $allTargetIds->count()) {
            return response()->json([
                'success' => false,
                'message' => 'بعض الصفوف المحددة لا تتبع هذا التوزيع أو هذا العميل.',
            ], 422);
        }

        $invoicedDetails = $existingDetails->filter(fn ($d) => $d->sales_invoice_id !== null || $d->invoiced_at !== null);
        if ($invoicedDetails->isNotEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن تعديل أو حذف بنود مفوترة بالفعل. يرجى إلغاء ترحيل أو حذف فاتورة المبيعات أولاً.',
            ], 422);
        }

        $involvedMdIds = $existingDetails->pluck('movement_detail_id')->unique()->values()->all();

        $baseExpr = 'CASE WHEN quantity_base > 0 THEN quantity_base ELSE quantity END';

        $currentInThisDistByMd = DistributionDetail::query()
            ->where('distribution_id', $distributionId)
            ->whereIn('movement_detail_id', $involvedMdIds)
            ->select('movement_detail_id', DB::raw("SUM({$baseExpr}) as total"))
            ->groupBy('movement_detail_id')
            ->pluck('total', 'movement_detail_id')
            ->map(fn ($v) => (float) $v)
            ->toArray();

        $otherDistByMd = DistributionDetail::query()
            ->where('distribution_id', '!=', $distributionId)
            ->whereIn('movement_detail_id', $involvedMdIds)
            ->whereNull('sales_invoice_id')
            ->whereNull('invoiced_at')
            ->whereHas('distribution', fn ($q) => $q->where('status', '!=', Distribution::STATUS_CANCELLED))
            ->select('movement_detail_id', DB::raw("SUM({$baseExpr}) as total"))
            ->groupBy('movement_detail_id')
            ->pluck('total', 'movement_detail_id')
            ->map(fn ($v) => (float) $v)
            ->toArray();

        $sortedOutByMd = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->whereIn('imd.lot_source_detail_id', $involvedMdIds)
            ->where('im.movement_type', InventoryMovement::TYPE_SORTING_OUT)
            ->select('imd.lot_source_detail_id', DB::raw('SUM(imd.quantity) as total'))
            ->groupBy('imd.lot_source_detail_id')
            ->pluck('total', 'lot_source_detail_id')
            ->map(fn ($v) => (float) $v)
            ->toArray();

        $newInThisDistByMd = $currentInThisDistByMd;

        foreach ($deletedIds as $delId) {
            $detail = $existingDetails->get($delId);
            if ($detail) {
                $mdId = (int) $detail->movement_detail_id;
                $baseQty = (float) $detail->quantity_base > 0
                    ? (float) $detail->quantity_base
                    : (float) $detail->quantity;
                $newInThisDistByMd[$mdId] = max(0.0, ($newInThisDistByMd[$mdId] ?? 0.0) - $baseQty);
            }
        }

        $newBaseByDetailId = [];
        foreach ($updatedItems as $row) {
            $detail = $existingDetails->get((int) $row['id']);
            if ($detail) {
                $newBaseByDetailId[(int) $row['id']] = $this->recomputeBaseForDetail(
                    $detail,
                    (float) $row['quantity']
                );
                $mdId = (int) $detail->movement_detail_id;
                $storedBase = (float) $detail->quantity_base > 0
                    ? (float) $detail->quantity_base
                    : (float) $detail->quantity;
                $diff = $newBaseByDetailId[(int) $row['id']] - $storedBase;
                $newInThisDistByMd[$mdId] = max(0.0, ($newInThisDistByMd[$mdId] ?? 0.0) + $diff);
            }
        }

        $movementDetails = InventoryMovementDetail::with('item')
            ->whereIn('movement_detail_id', $involvedMdIds)
            ->get()
            ->keyBy('movement_detail_id');

        $actualRemaining = $this->actualRemainingByBatch($involvedMdIds);

        foreach ($newInThisDistByMd as $mdId => $newQtyInDist) {
            $md = $movementDetails->get($mdId);
            if (! $md) {
                continue;
            }

            /* F-3: الرصيد الفعلي المتبقي (بعد البيع/الفرز/المرتجع) − الحجوزات النشطة */
            $batchQty       = (float) ($actualRemaining[$mdId] ?? 0.0);
            $otherDistQty   = (float) ($otherDistByMd[$mdId] ?? 0.0);
            $maxAllowedDist = max(0.0, $batchQty - $otherDistQty);

            if ($newQtyInDist > $maxAllowedDist + 0.000001) {
                $itemName = $md->item?->itemName2 ?? "الدفعة #{$mdId}";
                $availableForThisDist = max(0.0, $maxAllowedDist - ($currentInThisDistByMd[$mdId] ?? 0.0));
                throw ValidationException::withMessages([
                    'items' => "الكمية المطلوبة للصنف «{$itemName}» تتجاوز المتاح في الدفعة. المتاح الإضافي لهذا التوزيع هو: "
                        . number_format($availableForThisDist, 3, '.', ''),
                ]);
            }
        }

        DB::beginTransaction();
        try {
            if ($deletedIds->isNotEmpty()) {
                DistributionDetail::query()
                    ->where('distribution_id', $distributionId)
                    ->where('customer_id', $customerId)
                    ->whereIn('id', $deletedIds)
                    ->delete();
            }

            foreach ($updatedItems as $row) {
                $detail = $existingDetails->get((int) $row['id']);
                if ($detail) {
                    $newQty = (float) $row['quantity'];
                    $newBase = $newBaseByDetailId[(int) $row['id']] ?? (float) $detail->quantity_base;
                    $newPrice = (float) $row['sale_price'];

                    $detail->update([
                        'quantity'      => $newQty,
                        'quantity_base' => $newBase,
                        'sale_price'    => $newPrice,
                        'total'         => round($newQty * $newPrice, 6),
                    ]);
                }
            }

            $this->syncDistributionMovement($distribution);

            $remainingDetailsCount = DistributionDetail::where('distribution_id', $distributionId)->count();
            if ($remainingDetailsCount === 0) {
                $distribution->update([
                    'status'      => Distribution::STATUS_DRAFT,
                    'invoiced_at' => null,
                    'invoiced_by' => null,
                ]);
            } else {
                $unInvoicedCount = DistributionDetail::where('distribution_id', $distributionId)
                    ->whereNull('sales_invoice_id')
                    ->whereNull('invoiced_at')
                    ->count();

                if ($unInvoicedCount === 0 && $distribution->status !== Distribution::STATUS_INVOICED) {
                    $distribution->update([
                        'status'      => Distribution::STATUS_INVOICED,
                        'invoiced_at' => $distribution->invoiced_at ?? now(),
                        'invoiced_by' => $distribution->invoiced_by ?? Auth::id(),
                    ]);
                } elseif ($unInvoicedCount > 0 && $distribution->status === Distribution::STATUS_INVOICED) {
                    $distribution->update([
                        'status'      => Distribution::STATUS_DRAFT,
                        'invoiced_at' => null,
                        'invoiced_by' => null,
                    ]);
                }
            }

            $distribution->log(
                'updated',
                "تم تحديث بيانات العميل #{$customerId} في التوزيع {$distribution->code}",
                ['customer_id' => $customerId, 'updated_count' => $updatedItems->count(), 'deleted_count' => $deletedIds->count()]
            );

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث بيانات العميل في التوزيع بنجاح.',
        ]);
    }

    // ============================================================
    // قائمة التوزيعات التي لها تفاصيل غير مفوترة
    // ============================================================
    public function distributionsForInvoice()
    {
        $distributions = Distribution::query()
            ->with(['details' => fn ($q) => $q->whereNull('sales_invoice_id')])
            ->whereHas('details', fn ($q) => $q->whereNull('sales_invoice_id'))
            ->orderByDesc('id')
            ->get()
            ->map(function ($d) {
                $totalCost = 0.0;
                $totalSale = 0.0;
                foreach ($d->details as $r) {
                    $totalCost += (float) $r->quantity * (float) $r->unit_cost;
                    $totalSale += (float) $r->quantity * (float) $r->sale_price;
                }
                return [
                    'id'              => $d->getKey(),
                    'code'            => $d->code,
                    'date'            => optional($d->distribution_date)->format('Y-m-d'),
                    'status'          => $d->status,
                    'details_count'   => $d->details->count(),
                    'customers_count' => $d->details->pluck('customer_id')->unique()->count(),
                    'total_cost'      => $totalCost,
                    'total_sale'      => $totalSale,
                ];
            });

        return response()->json(['success' => true, 'data' => $distributions]);
    }

    // ============================================================
    // عملاء توزيع معين (الذين لهم تفاصيل غير مفوترة)
    // ============================================================
    public function distributionCustomers(int $id)
    {
        $dist = Distribution::with([
            'details' => function ($q) {
                $q->whereNull('sales_invoice_id')
                    ->with([
                        'customer.account',
                        'movementDetail.unit',
                    ]);
            },
        ])->findOrFail($id);

        $byCustomer = $dist->details->groupBy('customer_id');

        $customers = $byCustomer->map(function ($details, $cid) {
            $first    = $details->first();
            $customer = $first->customer;

            $qtyByUnit = [];
            $totalCost = 0.0;
            $totalSale = 0.0;

            foreach ($details as $r) {
                $u = $r->movementDetail?->unit?->UnitName ?? '—';
                $qtyByUnit[$u] = ($qtyByUnit[$u] ?? 0) + (float) $r->quantity;
                $totalCost    += (float) $r->quantity * (float) $r->unit_cost;
                $totalSale    += (float) $r->quantity * (float) $r->sale_price;
            }

            return [
                'customer_id'    => (int) $cid,
                'customer_name'  => $customer?->CustomersName2 ?? '—',
                'customer_phone' => $customer?->CusPhone,
                'customer_code'  => $customer?->account?->accCode ?? '',
                'details_count'  => $details->count(),
                'qty_by_unit'    => $qtyByUnit,
                'total_cost'     => $totalCost,
                'total_sale'     => $totalSale,
            ];
        })->values();

        return response()->json([
            'success'      => true,
            'distribution' => [
                'id'   => $dist->getKey(),
                'code' => $dist->code,
                'date' => optional($dist->distribution_date)->format('Y-m-d'),
            ],
            'data' => $customers,
        ]);
    }

    // ============================================================
    // تفاصيل عميل معين داخل توزيع معين (مفوتر وغير مفوتر) + المتاح بالدفعة
    // ============================================================
    public function distributionCustomerDetails(int $distributionId, int $customerId)
    {
        $details = DistributionDetail::query()
            ->where('distribution_id', $distributionId)
            ->where('customer_id', $customerId)
            ->with([
                'type',
                'unit',
                'movementDetail.item',
                'movementDetail.type',
                'movementDetail.unit',
                'purchaseInvoice.coin',
            ])
            ->get();

        if ($details->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'لا توجد تفاصيل لهذا العميل في هذا التوزيع.',
                'data'    => [],
            ]);
        }

        $movementDetailIds = $details->pluck('movement_detail_id')->unique()->values()->all();

        $otherDistByMD = DistributionDetail::query()
            ->select('movement_detail_id', DB::raw('SUM(CASE WHEN quantity_base > 0 THEN quantity_base ELSE quantity END) as total'))
            ->where('distribution_id', '!=', $distributionId)
            ->whereIn('movement_detail_id', $movementDetailIds)
            ->whereHas('distribution')
            ->groupBy('movement_detail_id')
            ->pluck('total', 'movement_detail_id');

        $sortedOutByMD = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->whereIn('imd.lot_source_detail_id', $movementDetailIds)
            ->where('im.movement_type', InventoryMovement::TYPE_SORTING_OUT)
            ->select('imd.lot_source_detail_id', DB::raw('SUM(imd.quantity) as total'))
            ->groupBy('imd.lot_source_detail_id')
            ->pluck('total', 'lot_source_detail_id');

        $convertedByMD = InventoryMovementDetail::query()
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->select(
                'inventory_movement_details.lot_source_detail_id',
                DB::raw('SUM(inventory_movement_details.quantity) as total')
            )
            ->whereIn('inventory_movement_details.lot_source_detail_id', $movementDetailIds)
            ->where('inventory_movements.movement_type', InventoryMovement::TYPE_SORTING_IN)
            ->groupBy('inventory_movement_details.lot_source_detail_id')
            ->pluck('total', 'lot_source_detail_id');

        $rows = $details->map(function ($d) use ($otherDistByMD, $sortedOutByMD, $convertedByMD) {
            $md = $d->movementDetail;

            $batchQty     = (float) ($md?->quantity ?? 0);
            $otherDistQty = (float) ($otherDistByMD[$d->movement_detail_id] ?? 0);
            $sortedOutQty = (float) ($sortedOutByMD[$d->movement_detail_id] ?? 0);
            $convertedQty = (float) ($convertedByMD[$d->movement_detail_id] ?? 0);

            $selfBaseQty = (float) ($d->quantity_base > 0 ? $d->quantity_base : $d->quantity);
            $extraAvailableInBatch = max(0.0, $batchQty - $otherDistQty - $sortedOutQty - $selfBaseQty);
            $isInvoiced = $d->sales_invoice_id !== null || $d->invoiced_at !== null;

            return [
                'id'                 => $d->getKey(),
                'movement_detail_id' => $d->movement_detail_id,
                'invoice_number'     => $d->purchaseInvoice?->invoice_number,
                'coin_id'            => $d->purchaseInvoice?->coin_id,
                'coin_code'          => $d->purchaseInvoice?->coin?->coinsCode ?? $this->systemCoinCode(),
                'item_name'          => $md?->item?->itemName2 ?? '—',
                'type_name'          => $d->type?->name ?? $md?->type?->name ?? '—',
                'unit_name'          => $d->unit?->UnitName ?? $md?->unit?->UnitName ?? '—',
                'code'               => $md?->code ?? '—',
                'batch_quantity'     => $batchQty,
                'sorted_out_qty'     => $sortedOutQty,
                'converted_quantity' => $convertedQty,
                'remaining_quantity' => $extraAvailableInBatch,
                'quantity'           => (float) $d->quantity,
                'unit_cost'          => (float) $d->unit_cost,
                'sale_price'         => (float) $d->sale_price,
                'total_cost'         => (float) $d->quantity * (float) $d->unit_cost,
                'total_sale'         => (float) $d->quantity * (float) $d->sale_price,
                'is_invoiced'        => $isInvoiced,
            ];
        });

        $qtyByUnit = [];
        $totalCost = 0.0;
        $totalSale = 0.0;
        foreach ($rows as $r) {
            $u = $r['unit_name'] ?: '—';
            $qtyByUnit[$u] = ($qtyByUnit[$u] ?? 0) + $r['quantity'];
            $totalCost += $r['total_cost'];
            $totalSale += $r['total_sale'];
        }

        return response()->json([
            'success' => true,
            'summary' => [
                'rows_count'  => $rows->count(),
                'qty_by_unit' => $qtyByUnit,
                'total_cost'  => $totalCost,
                'total_sale'  => $totalSale,
            ],
            'data' => $rows,
        ]);
    }

    // ============================================================
    // سجل تتبع التوزيع (Audit Log)
    // ============================================================
    public function logs(int $id)
    {
        $dist = Distribution::findOrFail($id);
        $logs = $dist->logs()
            ->with('user:id,name')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($l) => [
                'id'          => $l->getKey(),
                'action'      => $l->action,
                'description' => $l->description,
                'user'        => $l->user?->name ?? '—',
                'created_at'  => optional($l->created_at)->format('Y-m-d H:i'),
                'meta'        => $l->meta,
            ]);

        return response()->json(['success' => true, 'data' => $logs]);
    }

    // ============================================================
    // ملخص صنف معين عبر التوزيعات
    // ============================================================
    public function itemSummary(Request $request)
    {
        $itemId = (int) $request->input('item_id');
        if ($itemId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'يرجى تحديد صنف صحيح.',
                'data'    => [],
            ], 422);
        }

        $item = Item::find($itemId);

        $details = DistributionDetail::query()
            ->with(['distribution', 'customer', 'movementDetail.unit', 'purchaseInvoice'])
            ->whereHas('movementDetail', fn ($q) => $q->where('item_id', $itemId))
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($d) => [
                'id'           => $d->getKey(),
                'distribution' => $d->distribution?->code,
                'dist_date'    => optional($d->distribution?->distribution_date)->format('Y-m-d'),
                'customer'     => $d->customer?->CustomersName2 ?? '—',
                'quantity'     => (float) $d->quantity,
                'unit'         => $d->movementDetail?->unit?->UnitName ?? '—',
                'sale_price'   => (float) $d->sale_price,
                'is_invoiced'  => $d->sales_invoice_id !== null,
            ]);

        return response()->json([
            'success' => true,
            'item'    => $item ? ['id' => $item->itemID, 'name' => $item->itemName2] : null,
            'data'    => $details,
        ]);
    }

    // ============================================================
    // بحث الأصناف
    // ============================================================
    public function searchItems(Request $request)
    {
        $term  = trim((string) $request->input('q', ''));
        $query = Item::query()->where('is_active', 1);

        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('itemName2', 'like', "%{$term}%")
                    ->orWhere('itemCode', 'like', "%{$term}%");
            });
        }

        $items = $query->orderBy('itemName2')->limit(50)->get()->map(fn ($it) => [
            'id'   => $it->itemID,
            'name' => $it->itemName2,
            'code' => $it->itemCode ?? '',
        ]);

        return response()->json(['success' => true, 'data' => $items]);
    }

    /**
     * رمز عملة النظام (بديل ثابت عن النص الافتراضي عند غياب عملة الفاتورة).
     */
    private function systemCoinCode(): string
    {
        return (string) (\App\Models\Accounting\Coin::query()
            ->where('coinsSystem', 1)
            ->value('coinsCode') ?: '');
    }
}
