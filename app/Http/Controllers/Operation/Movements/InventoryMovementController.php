<?php

namespace App\Http\Controllers\Operation\Movements;

use App\Http\Controllers\Controller;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Services\Inventory\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class InventoryMovementController extends Controller
{
    protected InventoryService $inventoryService;

    public function __construct(InventoryService $inventoryService)
    {
        $this->inventoryService = $inventoryService;
    }

    public function index()
    {
        return view('operation.movements.index');
    }

    public function list(Request $request)
    {
        $search         = trim($request->input('search', ''));
        $warehouseId    = $request->input('warehouse_id');
        $movementType   = $request->input('movement_type');
        $dateFrom       = $request->input('date_from');
        $dateTo         = $request->input('date_to');

        $query = InventoryMovement::query()
            ->with('warehouse')
            ->orderByDesc('movement_id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('display_id', 'like', "%{$search}%")
                  ->orWhere('document_number', 'like', "%{$search}%")
                  ->orWhere('statement', 'like', "%{$search}%");
            });
        }

        if (!empty($warehouseId))     $query->where('warehouse_id', $warehouseId);
        if (!empty($movementType))    $query->where('movement_type', $movementType);
        if (!empty($dateFrom))        $query->where('movement_date', '>=', $dateFrom);
        if (!empty($dateTo))          $query->where('movement_date', '<=', $dateTo);

        $movements = $query->limit(200)->get()->map(function ($m) {
            return [
                'movement_id'      => $m->movement_id,
                'display_id'       => $m->display_id,
                'movement_type'    => $m->movement_type,
                'movement_label'   => InventoryMovement::labelForType($m->movement_type),
                'direction'        => $m->direction,
                'movement_date'    => optional($m->movement_date)->format('Y-m-d'),
                'document_number'  => $m->document_number,
                'warehouse_id'     => $m->warehouse_id,
                'warehouse_name'   => $m->warehouse->StockName ?? '',
                'statement'        => $m->statement,
                'total'            => (float) $m->total,
            ];
        });

        return response()->json(['data' => $movements]);
    }

    public function show($id)
    {
        $movement = InventoryMovement::with([
            'warehouse',
            'details.item',
            'details.type',
            'details.unit',
            'details.warehouse',
        ])->find($id);

        if (!$movement) {
            return response()->json(['message' => 'الحركة غير موجودة'], 404);
        }

        return response()->json([
            'header' => [
                'movement_id'      => $movement->movement_id,
                'display_id'       => $movement->display_id,
                'movement_type'    => $movement->movement_type,
                'movement_label'   => InventoryMovement::labelForType($movement->movement_type),
                'direction'        => $movement->direction,
                'movement_date'    => optional($movement->movement_date)->format('Y-m-d'),
                'document_number'  => $movement->document_number,
                'warehouse_id'     => $movement->warehouse_id,
                'warehouse_name'   => $movement->warehouse->StockName ?? '',
                'statement'        => $movement->statement,
                'source_type'      => $movement->source_type,
                'source_id'        => $movement->source_id,
                'total'            => (float) $movement->total,
            ],
            'details' => $movement->details->map(function ($d) {
                return [
                    'movement_detail_id' => $d->movement_detail_id,
                    'item_id'            => $d->item_id,
                    'item_name'          => $d->item->itemName2 ?? '',
                    'type_id'            => $d->type_id,
                    'type_name'          => $d->type->name ?? '',
                    'unit_id'            => $d->unit_id,
                    'unit_name'          => $d->unit->UnitName ?? '',
                    'code'               => $d->code,
                    'warehouse_id'       => $d->warehouse_id,
                    'warehouse_name'     => $d->warehouse->StockName ?? '',
                    'quantity'           => (float) $d->quantity,
                    'unit_cost'          => (float) $d->unit_cost,
                    'min_price'          => $d->min_price !== null ? (float) $d->min_price : null,
                    'max_price'          => $d->max_price !== null ? (float) $d->max_price : null,
                    'sale_price'         => $d->sale_price !== null ? (float) $d->sale_price : null,
                    'total'              => (float) $d->total,
                ];
            }),
        ]);
    }

    public function nextNumber()
    {
        $last = InventoryMovement::orderBy('movement_id', 'desc')->first();
        $next = $last ? ((int) $last->display_id + 1) : 1;

        return response()->json(['next_number' => (string) $next]);
    }

    public function store(Request $request)
    {
        $validator = $this->validateMovement($request);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'بيانات غير صحيحة',
                'errors'  => $validator->errors(),
            ], 422);
        }

        if ($request->filled('source_type') && $request->filled('source_id')) {
            $exists = InventoryMovement::where('source_type', $request->input('source_type'))
                ->where('source_id', $request->input('source_id'))
                ->exists();

            if ($exists) {
                return response()->json(['message' => 'توجد حركة مرتبطة بنفس المصدر مسبقًا'], 409);
            }
        }

        try {
            DB::beginTransaction();

            $last = InventoryMovement::lockForUpdate()->orderBy('movement_id', 'desc')->first();
            $nextNumber = $last ? ((int) $last->display_id + 1) : 1;

            $type      = $request->input('movement_type');
            $direction = InventoryMovement::directionForType($type);
            $statement = $this->buildMovementStatement($request, $nextNumber);

            $movement = InventoryMovement::create([
                'display_id'      => (string) $nextNumber,
                'movement_type'   => $type,
                'direction'       => $direction,
                'movement_date'   => $request->input('movement_date'),
                'document_number' => $request->input('document_number'),
                'warehouse_id'    => $request->input('warehouse_id'),
                'statement'       => $statement,
                'source_type'     => $request->input('source_type'),
                'source_id'       => $request->input('source_id'),
                'total'           => 0,
            ]);

            $this->saveDetails($movement, $request->input('details', []));
            $this->recalculateTotal($movement);

            DB::commit();

            return response()->json([
                'message'     => 'تم حفظ الحركة بنجاح',
                'movement_id' => $movement->movement_id,
                'display_id'  => $movement->display_id,
            ], 201);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'فشل حفظ الحركة',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // =====================================================
    // الفرز / التجهيز
    // =====================================================

    private function buildMovementStatement(Request $request, $displayId): string
    {
        $type      = (string) $request->input('movement_type');
        $typeLabel = InventoryMovement::labelForType($type);

        $parts = ['حركة ' . $typeLabel];

        $docNo = trim((string) $request->input('document_number'));
        if ($docNo !== '') {
            $parts[] = 'مستند رقم ' . $docNo;
        } else {
            $parts[] = 'رقم ' . $displayId;
        }

        $warehouseId = $request->input('warehouse_id');
        if ($warehouseId) {
            $warehouseName = \App\Models\Inventory\Stock::where('StockID', $warehouseId)->value('StockName');
            if ($warehouseName) $parts[] = 'المخزن: ' . $warehouseName;
        }

        $userStatement = trim((string) $request->input('statement'));
        if ($userStatement !== '') $parts[] = 'البيان: ' . $userStatement;

        return implode(' — ', $parts);
    }

    public function sort(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'item_id'         => ['required', 'exists:items,itemID'],
            'type_id'         => ['nullable', 'exists:type,id'],
            'warehouse_id'    => ['required', 'exists:stocks,StockID'],
            'input_unit_id'   => ['required', 'exists:units,UnitID'],
            'output_unit_id'  => ['required', 'exists:units,UnitID', 'different:input_unit_id'],
            'input_quantity'  => ['required', 'numeric', 'gt:0'],
            'output_quantity' => ['required', 'numeric', 'gt:0'],
            'code'            => ['nullable', 'string', 'max:50'],
            'supplier_account_id' => ['nullable', 'exists:characcount,accountID'],
            'sale_price'      => ['nullable', 'numeric', 'min:0'],
            'min_price'       => ['nullable', 'numeric', 'min:0'],
            'max_price'       => ['nullable', 'numeric', 'min:0'],
            'movement_date'   => ['nullable', 'date'],
            'batch_id'        => ['nullable', 'integer', 'exists:inventory_movement_details,movement_detail_id'],
        ], [
            'item_id.required'         => 'يجب اختيار الصنف',
            'item_id.exists'           => 'الصنف المحدد غير موجود',
            'warehouse_id.required'    => 'يجب اختيار المخزن',
            'warehouse_id.exists'      => 'المخزن المحدد غير موجود',
            'input_unit_id.required'   => 'يجب تحديد الوحدة الأصلية',
            'input_unit_id.exists'     => 'الوحدة الأصلية غير موجودة',
            'output_unit_id.required'  => 'يجب تحديد الوحدة الناتجة',
            'output_unit_id.exists'    => 'الوحدة الناتجة غير موجودة',
            'output_unit_id.different' => 'الوحدة الناتجة يجب أن تختلف عن الأصلية',
            'input_quantity.required'  => 'يجب إدخال الكمية المفرزة',
            'input_quantity.gt'        => 'الكمية المفرزة يجب أن تكون أكبر من صفر',
            'output_quantity.required' => 'يجب إدخال عدد الوحدات الناتجة',
            'output_quantity.gt'       => 'عدد الوحدات الناتجة يجب أن يكون أكبر من صفر',
        ]);

        $validator->after(function ($v) use ($request) {
            $sale = $request->input('sale_price');
            $min  = $request->input('min_price');
            $max  = $request->input('max_price');

            $saleF = ($sale !== null && $sale !== '') ? (float) $sale : null;
            $minF  = ($min  !== null && $min  !== '') ? (float) $min  : null;
            $maxF  = ($max  !== null && $max  !== '') ? (float) $max  : null;

            if ($saleF !== null && $minF !== null && $saleF < $minF)
                $v->errors()->add('sale_price', 'سعر البيع أقل من الحد الأدنى');
            if ($saleF !== null && $maxF !== null && $saleF > $maxF)
                $v->errors()->add('sale_price', 'سعر البيع أكبر من الحد الأعلى');
            if ($minF !== null && $maxF !== null && $minF > $maxF)
                $v->errors()->add('min_price', 'الحد الأدنى أكبر من الحد الأعلى');
        });

        if ($validator->fails()) {
            return response()->json([
                'message' => 'بيانات غير صحيحة',
                'errors'  => $validator->errors(),
            ], 422);
        }

        try {
            $result = $this->inventoryService->sortInventory([
                'item_id'         => (int) $request->input('item_id'),
                'type_id'         => $request->input('type_id') ? (int) $request->input('type_id') : null,
                'warehouse_id'    => (int) $request->input('warehouse_id'),
                'input_unit_id'   => (int) $request->input('input_unit_id'),
                'output_unit_id'  => (int) $request->input('output_unit_id'),
                'input_quantity'  => (float) $request->input('input_quantity'),
                'output_quantity' => (float) $request->input('output_quantity'),
                'code'            => $request->input('code'),
                'supplier_account_id' => $request->filled('supplier_account_id')
                    ? (int) $request->input('supplier_account_id') : null,
                'sale_price'      => $request->input('sale_price'),
                'min_price'       => $request->input('min_price'),
                'max_price'       => $request->input('max_price'),
                'movement_date'   => $request->input('movement_date') ?: now()->format('Y-m-d'),
                'batch_id'        => $request->filled('batch_id') ? (int) $request->input('batch_id') : null,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'تم الفرز بنجاح',
                'data'    => $result,
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => 'بيانات غير صحيحة', 'errors' => $e->errors()], 422);
        } catch (\Throwable $e) {
            Log::error('Inventory sort failed', ['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            return response()->json(['message' => 'فشل الفرز', 'error' => config('app.debug') ? $e->getMessage() : null], 500);
        }
    }

    public function reverseSort(Request $request, string $documentNumber)
    {
        try {
            return DB::transaction(function () use ($documentNumber) {

                $movements = InventoryMovement::with('details')
                    ->where('document_number', $documentNumber)
                    ->where('source_type', InventoryMovement::SOURCE_SORTING)
                    ->orderBy('movement_id')
                    ->get();

                if ($movements->count() < 2) {
                    return response()->json(['message' => 'لم يتم العثور على عملية فرز صالحة بهذا الرقم'], 404);
                }

                $reversalDoc = 'REV-' . $documentNumber;
                if (InventoryMovement::where('document_number', $reversalDoc)->exists()) {
                    return response()->json(['message' => 'تم عكس هذه العملية مسبقًا'], 409);
                }

                $outMovement = $movements->firstWhere('direction', 'out');
                $inMovement  = $movements->firstWhere('direction', 'in');
                if (!$outMovement || !$inMovement) {
                    return response()->json(['message' => 'بيانات عملية الفرز غير مكتملة'], 422);
                }

                $outDetail = $outMovement->details->first();
                $inDetail  = $inMovement->details->first();
                if (!$outDetail || !$inDetail) {
                    return response()->json(['message' => 'تفاصيل عملية الفرز غير مكتملة'], 422);
                }

                $reverseSupplierId = $inDetail->supplier_account_id ? (int) $inDetail->supplier_account_id : null;

                // ✅ فحص رصيد الوحدة الناتجة (لأنها ستُصرف عند العكس)
                $this->inventoryService->lockStockRows([[
                    'item_id'             => (int) $inDetail->item_id,
                    'warehouse_id'        => (int) $inDetail->warehouse_id,
                    'unit_id'             => (int) $inDetail->unit_id,
                    'supplier_account_id' => $reverseSupplierId,
                ]]);

                $availableOutput = $reverseSupplierId !== null
                    ? $this->inventoryService->availableQuantityForSupplier(
                        (int) $inDetail->item_id, (int) $inDetail->warehouse_id, (int) $inDetail->unit_id, $reverseSupplierId
                    )
                    : $this->inventoryService->availableQuantity(
                        (int) $inDetail->item_id, (int) $inDetail->warehouse_id, (int) $inDetail->unit_id
                    );

                if ($availableOutput < (float) $inDetail->quantity) {
                    return response()->json([
                        'message' => "لا يمكن عكس العملية — الرصيد الحالي ({$availableOutput}) أقل من المطلوب ({$inDetail->quantity})"
                    ], 422);
                }

                $lastMovement = InventoryMovement::lockForUpdate()->orderByDesc('movement_id')->first();
                $nextDisplayId = $lastMovement ? ((int) $lastMovement->display_id + 1) : 1;

                // ✅ 1) أنشئ حركة OUT معكوسة (لإخراج الوحدات الناتجة من المخزون)
                $reverseOutMovement = InventoryMovement::create([
                    'display_id'      => (string) $nextDisplayId,
                    'movement_type'   => InventoryMovement::TYPE_SORTING_OUT,
                    'direction'       => InventoryMovement::DIRECTION_OUT,
                    'movement_date'   => now()->format('Y-m-d'),
                    'document_number' => $reversalDoc,
                    'warehouse_id'    => $inDetail->warehouse_id,
                    'statement'       => "عكس فرز {$documentNumber} - إخراج الوحدات الناتجة",
                    'source_type'     => InventoryMovement::SOURCE_SORTING,
                    'source_id'       => $outMovement->movement_id,
                    'total'           => $inDetail->total,
                ]);

                InventoryMovementDetail::create([
                    'movement_id'         => $reverseOutMovement->movement_id,
                    'item_id'             => $inDetail->item_id,
                    'type_id'             => $inDetail->type_id,
                    'unit_id'             => $inDetail->unit_id,
                    'code'                => $inDetail->code,
                    'warehouse_id'        => $inDetail->warehouse_id,
                    'supplier_account_id' => $inDetail->supplier_account_id,
                    'quantity'            => $inDetail->quantity,
                    'unit_cost'           => $inDetail->unit_cost,
                    'total'               => $inDetail->total,
                ]);

                $nextDisplayId++;

                // ✅ 2) أنشئ حركة IN معكوسة (لإرجاع الكمية الأصلية)
                $reverseInMovement = InventoryMovement::create([
                    'display_id'      => (string) $nextDisplayId,
                    'movement_type'   => InventoryMovement::TYPE_SORTING_IN,
                    'direction'       => InventoryMovement::DIRECTION_IN,
                    'movement_date'   => now()->format('Y-m-d'),
                    'document_number' => $reversalDoc,
                    'warehouse_id'    => $outDetail->warehouse_id,
                    'statement'       => "عكس فرز {$documentNumber} - إرجاع الكمية الأصلية",
                    'source_type'     => InventoryMovement::SOURCE_SORTING,
                    'source_id'       => $outMovement->movement_id,
                    'total'           => $outDetail->total,
                ]);

                InventoryMovementDetail::create([
                    'movement_id'         => $reverseInMovement->movement_id,
                    'item_id'             => $outDetail->item_id,
                    'type_id'             => $outDetail->type_id,
                    'unit_id'             => $outDetail->unit_id,
                    'code'                => $outDetail->code,
                    'warehouse_id'        => $outDetail->warehouse_id,
                    'supplier_account_id' => $outDetail->supplier_account_id,
                    'quantity'            => $outDetail->quantity,
                    'unit_cost'           => $outDetail->unit_cost,
                    'total'               => $outDetail->total,
                ]);

                // ✅ 3) احذف الحركات الأصلية (بعد إنشاء المعكوسة)
                foreach ($movements as $mov) {
                    $mov->details()->delete();
                    $mov->delete();
                }

                return response()->json([
                    'success' => true,
                    'message' => 'تم عكس الفرز بنجاح — الحركات الأصلية حُذفت',
                    'data' => [
                        'reversal_document_number' => $reversalDoc,
                        'out_movement_id'          => $reverseOutMovement->movement_id,
                        'in_movement_id'           => $reverseInMovement->movement_id,
                    ],
                ], 201);
            });

        } catch (\Throwable $e) {
            Log::error('Reverse sort failed', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            return response()->json([
                'message' => 'فشل عكس الفرز',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function printSorting(string $documentNumber)
    {
        $movements = InventoryMovement::with(['details.item', 'details.type', 'details.unit', 'warehouse'])
            ->where('document_number', $documentNumber)
            ->where('source_type', InventoryMovement::SOURCE_SORTING)
            ->orderBy('movement_id')->get();

        if ($movements->count() < 2) abort(404, 'لم يتم العثور على عملية الفرز');

        $outMovement = $movements->firstWhere('direction', 'out');
        $inMovement  = $movements->firstWhere('direction', 'in');
        if (!$outMovement || !$inMovement) abort(404, 'بيانات عملية الفرز غير مكتملة');

        return view('print.sorting', compact('documentNumber', 'outMovement', 'inMovement'));
    }

    public function printMovementPage($id)
    {
        $movement = InventoryMovement::with(['details.item', 'details.type', 'details.unit', 'details.warehouse', 'warehouse'])->find($id);
        if (!$movement) abort(404, 'الحركة غير موجودة');
        return view('print.movement', compact('movement'));
    }

    // =====================================================
    // Helpers
    // =====================================================

    public function available(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'item_id'      => ['required', 'integer', 'exists:items,itemID'],
            'warehouse_id' => ['required', 'integer', 'exists:stocks,StockID'],
            'unit_id'      => ['nullable', 'integer', 'exists:units,UnitID'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'بيانات غير صحيحة', 'errors' => $validator->errors()], 422);
        }

        $itemId      = (int) $request->input('item_id');
        $warehouseId = (int) $request->input('warehouse_id');
        $unitId      = $request->input('unit_id') ? (int) $request->input('unit_id') : null;

        return response()->json([
            'success' => true,
            'data' => [
                'quantity' => $this->inventoryService->availableQuantity($itemId, $warehouseId, $unitId),
                'cost'     => $unitId !== null ? $this->inventoryService->lastCost($itemId, $warehouseId, $unitId) : 0,
            ],
        ]);
    }

    public function pricing(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'item_id'      => ['required', 'integer', 'exists:items,itemID'],
            'warehouse_id' => ['required', 'integer', 'exists:stocks,StockID'],
            'unit_id'      => ['nullable', 'integer', 'exists:units,UnitID'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'بيانات غير صحيحة', 'errors' => $validator->errors()], 422);
        }

        $itemId      = (int) $request->input('item_id');
        $warehouseId = (int) $request->input('warehouse_id');
        $unitId      = $request->input('unit_id') ? (int) $request->input('unit_id') : null;

        return response()->json([
            'success' => true,
            'data' => $this->inventoryService->lastPricing($itemId, $warehouseId, $unitId),
        ]);
    }

    public function stockPricing(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'item_id'      => ['required', 'integer', 'exists:items,itemID'],
            'warehouse_id' => ['required', 'integer', 'exists:stocks,StockID'],
            'unit_id'      => ['required', 'integer', 'exists:units,UnitID'],
            'type_id'      => ['nullable', 'integer', 'exists:type,id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'بيانات غير صحيحة', 'errors' => $validator->errors()], 422);
        }

        $itemId      = (int) $request->input('item_id');
        $warehouseId = (int) $request->input('warehouse_id');
        $unitId      = (int) $request->input('unit_id');
        $typeId      = $request->input('type_id') ? (int) $request->input('type_id') : null;

        $quantity = $this->inventoryService->availableQuantity($itemId, $warehouseId, $unitId);
        $cost     = $this->inventoryService->currentUnitCost($itemId, $typeId, $warehouseId, $unitId);
        $pricing  = $this->inventoryService->lastPricing($itemId, $warehouseId, $unitId);
        $unitName = \App\Models\Inventory\Unit::where('UnitID', $unitId)->value('UnitName') ?? '';

        return response()->json([
            'success' => true,
            'data' => [
                'quantity'   => $quantity,
                'cost'       => $cost,
                'unit_name'  => $unitName,
                'sale_price' => $pricing['sale_price'],
                'min_price'  => $pricing['min_price'],
                'max_price'  => $pricing['max_price'],
            ],
        ]);
    }

    // =========================================================
    // ✅ updatePricing — مع دعم scope (latest / all)
    // =========================================================
    public function updatePricing(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'item_id'      => ['required', 'integer', 'exists:items,itemID'],
            'warehouse_id' => ['required', 'integer', 'exists:stocks,StockID'],
            'unit_id'      => ['nullable', 'integer', 'exists:units,UnitID'],
            'sale_price'   => ['nullable', 'numeric', 'min:0'],
            'min_price'    => ['nullable', 'numeric', 'min:0'],
            'max_price'    => ['nullable', 'numeric', 'min:0'],
            'scope'        => ['nullable', 'in:latest,all'],
        ]);

        $toNullable = function ($v) {
            if ($v === null || $v === '') return null;
            $n = (float) $v;
            return $n > 0 ? $n : null;
        };

        $saleF = $toNullable($request->input('sale_price'));
        $minF  = $toNullable($request->input('min_price'));
        $maxF  = $toNullable($request->input('max_price'));

        $validator->after(function ($v) use ($saleF, $minF, $maxF) {
            if ($minF !== null && $maxF !== null && $minF > $maxF)
                $v->errors()->add('min_price', 'الحد الأدنى أكبر من الحد الأعلى');
            if ($saleF !== null && $minF !== null && $saleF < $minF)
                $v->errors()->add('sale_price', 'سعر البيع أقل من الحد الأدنى');
            if ($saleF !== null && $maxF !== null && $saleF > $maxF)
                $v->errors()->add('sale_price', 'سعر البيع أكبر من الحد الأعلى');
        });

        if ($validator->fails()) {
            return response()->json(['message' => 'بيانات غير صحيحة', 'errors' => $validator->errors()], 422);
        }

        $itemId      = (int) $request->input('item_id');
        $warehouseId = (int) $request->input('warehouse_id');
        $unitId      = $request->input('unit_id') ? (int) $request->input('unit_id') : null;
        $supplierId  = $request->filled('supplier_account_id') ? (int) $request->input('supplier_account_id') : null;
        $scope       = $request->input('scope', 'latest');

        $query = InventoryMovementDetail::query()
            ->whereHas('movement', fn($q) => $q->where('direction', 'in'))
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->when($unitId !== null, fn($q) => $q->where('unit_id', $unitId), fn($q) => $q->whereNull('unit_id'))
            ->when(
                $supplierId !== null,
                fn($q) => $q->where('supplier_account_id', $supplierId),
                fn($q) => $q->whereNull('supplier_account_id')
            );

        // ✅ scope=all → تعديل كل الدفعات
        if ($scope === 'all') {
            $updated = $query->update([
                'sale_price' => $saleF,
                'min_price'  => $minF,
                'max_price'  => $maxF,
            ]);

            return response()->json([
                'success' => true,
                'message' => "تم تحديث التسعير على {$updated} دفعة",
                'data' => [
                    'scope'         => 'all',
                    'updated_count' => $updated,
                    'sale_price'    => $saleF ?? 0,
                    'min_price'     => $minF ?? 0,
                    'max_price'     => $maxF ?? 0,
                ],
            ]);
        }

        // scope=latest → آخر دفعة فقط
        $detail = $query->orderByDesc('movement_detail_id')->first();

        if (!$detail) {
            return response()->json(['message' => 'لا يوجد سجل تسعير لهذا الصنف في الوحدة المحددة.'], 404);
        }

        $detail->sale_price = $saleF;
        $detail->min_price  = $minF;
        $detail->max_price  = $maxF;
        $detail->save();

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث التسعير بنجاح',
            'data' => [
                'movement_detail_id' => $detail->movement_detail_id,
                'supplier_account_id'=> $detail->supplier_account_id !== null ? (int) $detail->supplier_account_id : null,
                'sale_price'         => $detail->sale_price !== null ? (float) $detail->sale_price : 0,
                'min_price'          => $detail->min_price  !== null ? (float) $detail->min_price  : 0,
                'max_price'          => $detail->max_price  !== null ? (float) $detail->max_price  : 0,
                'scope'              => 'latest',
            ],
        ]);
    }

    // =====================================================
    // ✅ allStockBalances — مع فلترة اختيارية بـ purchase_invoice_id
    // =====================================================
    public function allStockBalances(Request $request)
    {
        $invoiceId = $request->input('purchase_invoice_id');

        if ($invoiceId) {
            return $this->batchesByInvoice((int) $invoiceId);
        }

        $inDetails = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->leftJoin('characcount as ca', 'ca.accountID', '=', 'imd.supplier_account_id')
            ->join('items as it', 'it.itemID', '=', 'imd.item_id')
            ->where('it.is_active', 1)
            ->where('im.direction', 'in')
            ->orderBy('imd.movement_detail_id')
            ->select(
                'imd.movement_detail_id',
                'imd.item_id', 'imd.type_id', 'imd.warehouse_id', 'imd.unit_id', 'imd.supplier_account_id',
                'ca.accName as supplier_name',
                'imd.code', 'imd.quantity', 'imd.unit_cost', 'imd.sale_price', 'imd.min_price', 'imd.max_price',
                'im.movement_type', 'im.document_number'
            )
            ->get();

        if ($inDetails->isEmpty()) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $outDetails = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->where('im.direction', 'out')
            ->where('im.movement_type', '!=', InventoryMovement::TYPE_SALE_DISTRIBUTION)
            ->select(
                'imd.item_id', 'imd.type_id', 'imd.warehouse_id', 'imd.unit_id', 'imd.supplier_account_id',
                'imd.lot_source_detail_id', 'imd.quantity'
            )
            ->get();

        $groupKeyOf = static function ($row): string {
            $t = $row->type_id !== null ? $row->type_id : 'null';
            $u = $row->unit_id !== null ? $row->unit_id : 'null';
            $s = $row->supplier_account_id !== null ? $row->supplier_account_id : 'null';
            return "{$row->item_id}:{$t}:{$row->warehouse_id}:{$u}:{$s}";
        };

        // 1) تجميع الصادر المرتبط بدفعة محددة (lot_source_detail_id) + الصادر العام للمجموعة
        $outBySource = [];
        $outByGroup  = [];
        foreach ($outDetails as $o) {
            $q = (float) $o->quantity;
            if ($o->lot_source_detail_id !== null) {
                $sid = (int) $o->lot_source_detail_id;
                $outBySource[$sid] = ($outBySource[$sid] ?? 0.0) + $q;
            } else {
                $gk = $groupKeyOf($o);
                $outByGroup[$gk] = ($outByGroup[$gk] ?? 0.0) + $q;
            }
        }

        // 2) احتساب المتبقي لكل دفعة دخول (خصم المرتبط أولاً ثم FIFO للصادر العام)
        $remainingById = [];
        $inByGroup     = [];
        $sortDocByGroup = [];

        foreach ($inDetails as $in) {
            $id  = (int) $in->movement_detail_id;
            $gk  = $groupKeyOf($in);
            $qty = (float) $in->quantity;

            if (isset($outBySource[$id])) {
                $deduct = min($qty, $outBySource[$id]);
                $qty   -= $deduct;
                $leftoverOut = $outBySource[$id] - $deduct;
                if ($leftoverOut > 0.000001) {
                    $outByGroup[$gk] = ($outByGroup[$gk] ?? 0.0) + $leftoverOut;
                }
            }

            $remainingById[$id] = $qty;
            $inByGroup[$gk][]   = $in;

            if ($in->movement_type === InventoryMovement::TYPE_SORTING_IN
                && $in->document_number !== null
                && !str_starts_with($in->document_number, 'REV-')) {
                $sortDocByGroup[$gk] = $in->document_number;
            }
        }

        foreach ($outByGroup as $gk => $outQty) {
            if ($outQty <= 0.000001 || empty($inByGroup[$gk])) {
                continue;
            }
            $remOut = $outQty;
            foreach ($inByGroup[$gk] as $in) {
                if ($remOut <= 0.000001) break;
                $id = (int) $in->movement_detail_id;
                $avail = $remainingById[$id] ?? 0.0;
                if ($avail <= 0.000001) continue;
                $take = min($avail, $remOut);
                $remainingById[$id] = $avail - $take;
                $remOut -= $take;
            }
        }

        // 3) دمج الدفعات المتبقية ذات السعر والتكلفة المتطابقين فقط، وفصل الدفعات مختلفة السعر
        $activeBuckets = [];
        foreach ($inDetails as $in) {
            $id  = (int) $in->movement_detail_id;
            $rem = $remainingById[$id] ?? 0.0;
            if ($rem <= 0.000001) continue;

            $gk       = $groupKeyOf($in);
            $costKey  = number_format((float) $in->unit_cost, 4, '.', '');
            $saleKey  = number_format((float) ($in->sale_price ?? 0), 4, '.', '');
            $bucketKey = "{$gk}|{$costKey}|{$saleKey}";

            if (!isset($activeBuckets[$bucketKey])) {
                $activeBuckets[$bucketKey] = [
                    'group_key'           => $gk,
                    'batch_ids'           => [$id],
                    'item_id'             => (int) $in->item_id,
                    'type_id'             => $in->type_id !== null ? (int) $in->type_id : null,
                    'warehouse_id'        => (int) $in->warehouse_id,
                    'unit_id'             => $in->unit_id !== null ? (int) $in->unit_id : null,
                    'supplier_account_id' => $in->supplier_account_id !== null ? (int) $in->supplier_account_id : null,
                    'supplier_name'       => $in->supplier_name ?? '',
                    'code'                => $in->code ?? '',
                    'quantity'            => $rem,
                    'unit_cost'           => (float) $in->unit_cost,
                    'sale_price'          => $in->sale_price !== null ? (float) $in->sale_price : 0.0,
                    'min_price'           => $in->min_price !== null ? (float) $in->min_price : 0.0,
                    'max_price'           => $in->max_price !== null ? (float) $in->max_price : 0.0,
                    'sort_document_number'=> $sortDocByGroup[$gk] ?? null,
                    '_order'              => $id,
                ];
            } else {
                $activeBuckets[$bucketKey]['batch_ids'][] = $id;
                $activeBuckets[$bucketKey]['quantity']   += $rem;
                $activeBuckets[$bucketKey]['code']        = $in->code ?? $activeBuckets[$bucketKey]['code'];
                $activeBuckets[$bucketKey]['_order']      = $id;
            }
        }

        if (empty($activeBuckets)) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $buckets      = array_values($activeBuckets);
        $itemIds      = collect($buckets)->pluck('item_id')->unique()->filter()->values()->toArray();
        $typeIds      = collect($buckets)->pluck('type_id')->unique()->filter()->values()->toArray();
        $warehouseIds = collect($buckets)->pluck('warehouse_id')->unique()->filter()->values()->toArray();
        $unitIds      = collect($buckets)->pluck('unit_id')->unique()->filter()->values()->toArray();

        $items      = \App\Models\Inventory\Item::whereIn('itemID', $itemIds)->pluck('itemName2', 'itemID')->toArray();
        $types      = \App\Models\Inventory\Type::whereIn('id', $typeIds)->pluck('name', 'id')->toArray();
        $warehouses = \App\Models\Inventory\Stock::whereIn('StockID', $warehouseIds)->pluck('StockName', 'StockID')->toArray();
        $units      = \App\Models\Inventory\Unit::whereIn('UnitID', $unitIds)->pluck('UnitName', 'UnitID')->toArray();

        $rows = [];
        foreach ($buckets as $b) {
            $sortDoc = $b['sort_document_number'];

            $rows[] = [
                'batch_id'            => count($b['batch_ids']) === 1 ? $b['batch_ids'][0] : null,
                'item_id'             => $b['item_id'],
                'item_name'           => $items[$b['item_id']] ?? '',
                'type_id'             => $b['type_id'],
                'type_name'           => $b['type_id'] !== null ? ($types[$b['type_id']] ?? '') : '',
                'warehouse_id'        => $b['warehouse_id'],
                'warehouse_name'      => $warehouses[$b['warehouse_id']] ?? '',
                'unit_id'             => $b['unit_id'],
                'unit_name'           => $b['unit_id'] !== null ? ($units[$b['unit_id']] ?? '') : '',
                'supplier_account_id' => $b['supplier_account_id'],
                'supplier_name'       => $b['supplier_name'],
                'code'                => $b['code'],
                'quantity'            => round($b['quantity'], 6),
                'unit_cost'           => $b['unit_cost'],
                'sale_price'          => $b['sale_price'],
                'min_price'           => $b['min_price'],
                'max_price'           => $b['max_price'],
                'is_sorted'           => $sortDoc !== null,
                'document_number'     => $sortDoc,
                '_order'              => $b['_order'],
            ];
        }

        usort($rows, fn($a, $b) => $b['_order'] <=> $a['_order']);
        foreach ($rows as &$row) unset($row['_order']);
        unset($row);

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // =========================================================
    // ✅ batchesByInvoice — مع maxDepth protection
    // =========================================================
    private function batchesByInvoice(int $invoiceId)
    {
        $originalBatchIds = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->where('im.source_type', 'purchase_invoice')
            ->where('im.source_id', $invoiceId)
            ->where('im.direction', 'in')
            ->pluck('imd.movement_detail_id')
            ->toArray();

        if (empty($originalBatchIds)) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $allBatchIds = $originalBatchIds;
        $visited     = $originalBatchIds;
        $maxDepth    = 10;
        $depth       = 0;

        do {
            if ($depth++ > $maxDepth) {
                throw new \RuntimeException('تجاوز عمق تتبع الفرزات الحد الأقصى (' . $maxDepth . ').');
            }

            $newIds = DB::table('inventory_movement_details as imd')
                ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
                ->whereIn('imd.lot_source_detail_id', $allBatchIds)
                ->where('im.movement_type', InventoryMovement::TYPE_SORTING_IN)
                ->whereNotIn('imd.movement_detail_id', $visited)
                ->pluck('imd.movement_detail_id')
                ->toArray();

            if (!empty($newIds)) {
                $allBatchIds = array_merge($allBatchIds, $newIds);
                $visited     = array_merge($visited, $newIds);
            }
        } while (!empty($newIds));

        $batches = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->join('items as it', 'it.itemID', '=', 'imd.item_id')
            ->leftJoin('characcount as ca', 'ca.accountID', '=', 'imd.supplier_account_id')
            ->whereIn('imd.movement_detail_id', $allBatchIds)
            ->where('it.is_active', 1)
            ->select(
                'imd.movement_detail_id as batch_id',
                'imd.item_id', 'imd.type_id', 'imd.warehouse_id', 'imd.unit_id', 'imd.supplier_account_id',
                'imd.quantity as batch_quantity',
                'imd.unit_cost', 'imd.sale_price', 'imd.min_price', 'imd.max_price', 'imd.code',
                'imd.lot_source_detail_id',
                'im.movement_type',
                'im.document_number',
                'ca.accName as supplier_name'
            )
            ->orderBy('imd.movement_detail_id')
            ->get();

        if ($batches->isEmpty()) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $distributed = DB::table('distribution_details')
            ->whereIn('movement_detail_id', $allBatchIds)
            ->select('movement_detail_id', DB::raw('SUM(CASE WHEN quantity_base > 0 THEN quantity_base ELSE quantity END) as total'))
            ->groupBy('movement_detail_id')
            ->pluck('total', 'movement_detail_id');

        $sortedOut = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->whereIn('imd.lot_source_detail_id', $allBatchIds)
            ->where('im.movement_type', InventoryMovement::TYPE_SORTING_OUT)
            ->select('imd.lot_source_detail_id', DB::raw('SUM(imd.quantity) as total'))
            ->groupBy('imd.lot_source_detail_id')
            ->pluck('total', 'lot_source_detail_id');

        $itemIds      = $batches->pluck('item_id')->unique()->filter()->values()->toArray();
        $typeIds      = $batches->pluck('type_id')->unique()->filter()->values()->toArray();
        $warehouseIds = $batches->pluck('warehouse_id')->unique()->filter()->values()->toArray();
        $unitIds      = $batches->pluck('unit_id')->unique()->filter()->values()->toArray();

        $items      = \App\Models\Inventory\Item::whereIn('itemID', $itemIds)->pluck('itemName2', 'itemID')->toArray();
        $types      = \App\Models\Inventory\Type::whereIn('id', $typeIds)->pluck('name', 'id')->toArray();
        $warehouses = \App\Models\Inventory\Stock::whereIn('StockID', $warehouseIds)->pluck('StockName', 'StockID')->toArray();
        $units      = \App\Models\Inventory\Unit::whereIn('UnitID', $unitIds)->pluck('UnitName', 'UnitID')->toArray();

        $rows = $batches->map(function ($b) use ($distributed, $sortedOut, $items, $types, $warehouses, $units) {
            $dist   = (float) ($distributed[$b->batch_id] ?? 0);
            $sorted = (float) ($sortedOut[$b->batch_id] ?? 0);
            $avail  = (float) $b->batch_quantity - $dist - $sorted;

            if ($avail <= 0.000001) return null;

            return [
                'batch_id'       => (int) $b->batch_id,
                'item_id'        => (int) $b->item_id,
                'item_name'      => $items[$b->item_id] ?? '',
                'type_id'        => $b->type_id !== null ? (int) $b->type_id : null,
                'type_name'      => $b->type_id !== null ? ($types[$b->type_id] ?? '') : '',
                'warehouse_id'   => (int) $b->warehouse_id,
                'warehouse_name' => $warehouses[$b->warehouse_id] ?? '',
                'unit_id'        => $b->unit_id !== null ? (int) $b->unit_id : null,
                'unit_name'      => $b->unit_id !== null ? ($units[$b->unit_id] ?? '') : '',
                'supplier_account_id' => $b->supplier_account_id !== null ? (int) $b->supplier_account_id : null,
                'supplier_name'  => $b->supplier_name ?? '',
                'code'           => $b->code ?? '',
                'quantity'       => $avail,
                'unit_cost'      => (float) $b->unit_cost,
                'sale_price'     => $b->sale_price !== null ? (float) $b->sale_price : 0,
                'min_price'      => $b->min_price !== null ? (float) $b->min_price : 0,
                'max_price'      => $b->max_price !== null ? (float) $b->max_price : 0,
                'is_sorted'      => $b->movement_type === InventoryMovement::TYPE_SORTING_IN,
                'source_batch_id'=> $b->lot_source_detail_id !== null ? (int) $b->lot_source_detail_id : null,
                'document_number'=> $b->document_number ?? null,
            ];
        })->filter()->values();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // =====================================================
    // دوال مساعدة
    // =====================================================
    private function validateMovement(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'movement_type'   => ['required', 'string', 'in:supply,issue,purchase,sale,purchase_return,sale_return,sorting_out,sorting_in'],
            'movement_date'   => ['required', 'date'],
            'warehouse_id'    => ['required', 'exists:stocks,StockID'],
            'document_number' => ['nullable', 'string', 'max:100'],
            'statement'       => ['nullable', 'string'],
            'source_type'     => ['nullable', 'string', 'max:50'],
            'source_id'       => ['nullable', 'integer'],
            'details'                   => ['required', 'array', 'min:1'],
            'details.*.item_id'         => ['required', 'exists:items,itemID'],
            'details.*.type_id'         => ['nullable', 'exists:type,id'],
            'details.*.unit_id'         => ['nullable', 'exists:units,UnitID'],
            'details.*.code'            => ['nullable', 'string', 'max:50'],
            'details.*.warehouse_id'    => ['required', 'exists:stocks,StockID'],
            'details.*.quantity'        => ['required', 'numeric', 'gt:0'],
            'details.*.unit_cost'       => ['required', 'numeric', 'min:0'],
            'details.*.min_price'       => ['nullable', 'numeric', 'min:0'],
            'details.*.max_price'       => ['nullable', 'numeric', 'min:0'],
            'details.*.sale_price'      => ['nullable', 'numeric', 'min:0'],
        ], [
            'movement_type.required'    => 'نوع الحركة مطلوب',
            'movement_type.in'          => 'نوع الحركة غير صالح',
            'movement_date.required'    => 'تاريخ الحركة مطلوب',
            'warehouse_id.required'     => 'يجب اختيار المخزن',
            'warehouse_id.exists'       => 'المخزن المحدد غير موجود',
            'details.required'          => 'يجب إضافة صنف واحد على الأقل',
            'details.min'               => 'يجب إضافة صنف واحد على الأقل',
            'details.*.item_id.required'=> 'يجب اختيار الصنف في كل الصفوف',
            'details.*.item_id.exists'  => 'أحد الأصناف المحددة غير موجود',
            'details.*.warehouse_id.required' => 'يجب اختيار المخزن في كل الصفوف',
            'details.*.warehouse_id.exists'   => 'أحد المخازن المحددة غير موجود',
            'details.*.quantity.gt'     => 'الكمية يجب أن تكون أكبر من صفر',
            'details.*.unit_cost.min'   => 'تكلفة الوحدة لا يمكن أن تكون سالبة',
        ]);

        $validator->after(function ($v) use ($request) {
            foreach ($request->input('details', []) as $i => $row) {
                $min  = isset($row['min_price']) && $row['min_price'] !== '' ? (float) $row['min_price'] : null;
                $max  = isset($row['max_price']) && $row['max_price'] !== '' ? (float) $row['max_price'] : null;
                $sale = isset($row['sale_price']) && $row['sale_price'] !== '' ? (float) $row['sale_price'] : null;

                if ($min !== null && $max !== null && $min > $max)
                    $v->errors()->add("details.{$i}.min_price", 'الحد الأدنى أكبر من الحد الأعلى');
                if ($sale !== null) {
                    if ($min !== null && $sale < $min)
                        $v->errors()->add("details.{$i}.sale_price", "سعر البيع أقل من الحد الأدنى ({$min})");
                    if ($max !== null && $sale > $max)
                        $v->errors()->add("details.{$i}.sale_price", "سعر البيع أكبر من الحد الأعلى ({$max})");
                }
            }
        });

        return $validator;
    }

    private function saveDetails(InventoryMovement $movement, array $details): void
    {
        foreach ($details as $row) {
            $quantity = (float) ($row['quantity'] ?? 0);
            $unitCost = (float) ($row['unit_cost'] ?? 0);
            $total    = $quantity * $unitCost;

            InventoryMovementDetail::create([
                'movement_id'  => $movement->movement_id,
                'item_id'      => $row['item_id'],
                'type_id'      => $row['type_id'] ?? null,
                'unit_id'      => $row['unit_id'] ?? null,
                'code'         => $row['code'] ?? null,
                'warehouse_id' => $row['warehouse_id'],
                'supplier_account_id'  => $row['supplier_account_id'] ?? null,
                'lot_source_detail_id' => $row['lot_source_detail_id'] ?? null,
                'quantity'     => $quantity,
                'unit_cost'    => $unitCost,
                'min_price'    => $row['min_price'] ?? null,
                'max_price'    => $row['max_price'] ?? null,
                'sale_price'   => $row['sale_price'] ?? null,
                'total'        => $total,
            ]);
        }
    }

    private function recalculateTotal(InventoryMovement $movement): void
    {
        $total = $movement->details()->sum('total');
        $movement->total = $total;
        $movement->save();
    }
}