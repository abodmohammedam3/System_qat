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
use Illuminate\Validation\ValidationException;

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

        // لا نتائج بلا فلتر بحث (حماية الأداء)
        if ($search === '' && empty($warehouseId) && empty($movementType) && empty($dateFrom) && empty($dateTo)) {
            return response()->json([
                'data' => [],
                'meta' => ['requires_filter' => true, 'message' => 'أدخل فلتر بحث واحدًا على الأقل (كلمة، مخزن، نوع حركة، أو تاريخ).'],
            ]);
        }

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

        $movements = $query->limit(100)->get()->map(function ($m) {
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

        return response()->json(['data' => $movements, 'meta' => ['limit' => 100]]);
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
        // معاينة الرقم التالي للواجهة: أعلى رقم رقمي + 1 (القيم غير الرقمية
        // تُتجاهل بأمان عبر CAST). الحجز الفعلي يتم عبر العداد الذرّي عند
        // الحفظ — قد يختلف الرقم النهائي عند التوازي وهذا سلوك مقصود.
        $max = DB::table('inventory_movements')
            ->selectRaw('CAST(MAX(CAST(display_id AS UNSIGNED)) AS UNSIGNED) as max_num')
            ->value('max_num');
        $next = ((int) $max) + 1;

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

        // الحركة اليدوية لا تُربط بمستند مصدر: مستندات البيع/الشراء/المرتجعات
        // تُنشئ حركاتها داخل خدماتها، والفرز له مساره المستقل.
        if ($request->filled('source_type') || $request->filled('source_id')) {
            return response()->json([
                'message' => 'الحركة اليدوية لا يمكن ربطها بمستند مصدر — استخدم شاشة المستند المختصة',
            ], 422);
        }

        try {
            DB::beginTransaction();

            // الرقم من العداد الذرّي المشترك (document_counters) — بديل نمط
            // قراءة آخر صف بقفل فجوة الذي كان يسبب Deadlock عند التوازي.
            $nextNumber = InventoryService::nextMovementNumber();

            $type      = $request->input('movement_type');
            $direction = InventoryMovement::directionForType($type);
            $statement = $this->buildMovementStatement($request, $nextNumber);

            // منع الصرف بأكثر من المتاح — داخل نفس المعاملة وبعد قفل صفوف المخزون
            if ($direction === InventoryMovement::DIRECTION_OUT) {
                $detailRows = $request->input('details', []);

                $this->inventoryService->lockStockRows(array_map(fn ($row) => [
                    'item_id'      => $row['item_id'] ?? null,
                    'warehouse_id' => $row['warehouse_id'] ?? null,
                    'unit_id'      => $row['unit_id'] ?? null,
                ], $detailRows));

                foreach ($detailRows as $index => $row) {
                    $requested = (float) ($row['quantity'] ?? 0);
                    $available = $this->inventoryService->availableQuantity(
                        (int) ($row['item_id'] ?? 0),
                        (int) ($row['warehouse_id'] ?? 0),
                        isset($row['unit_id']) && $row['unit_id'] !== '' ? (int) $row['unit_id'] : null
                    );

                    if ($requested - $available > 0.000001) {
                        throw ValidationException::withMessages([
                            "details.{$index}.quantity" => "الكمية المطلوبة ({$requested}) أكبر من المتاح ({$available})",
                        ]);
                    }
                }
            }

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

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'بيانات غير صحيحة',
                'errors'  => $e->errors(),
            ], 422);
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
            'output_quantity' => ['nullable', 'numeric', 'gt:0'],
            'piece_weight'    => ['nullable', 'numeric', 'gt:0'],
            'piece_weight_unit_id' => ['nullable', 'exists:units,UnitID'],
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
            'output_quantity.gt'       => 'عدد الوحدات الناتجة يجب أن يكون أكبر من صفر',
            'piece_weight.gt'          => 'وزن/مقدار الوحدة الواحدة يجب أن يكون أكبر من صفر',
            'piece_weight_unit_id.exists' => 'وحدة مقدار الوحدة غير موجودة',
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
                'output_quantity' => $request->filled('output_quantity')
                    ? (float) $request->input('output_quantity') : null,
                'piece_weight'    => $request->filled('piece_weight')
                    ? (float) $request->input('piece_weight') : null,
                'piece_weight_unit_id' => $request->filled('piece_weight_unit_id')
                    ? (int) $request->input('piece_weight_unit_id') : null,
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

    /**
     * عكس فرز — كل المنطق في InventoryService::reverseSorting
     * (معاملات + أقفال صفوف + قفل الحركة الأصلية لمنع العكس المزدوج).
     */
    public function reverseSort(Request $request, string $documentNumber)
    {
        try {
            $result = $this->inventoryService->reverseSorting($documentNumber);

            if (empty($result['ok'])) {
                return response()->json(
                    ['message' => $result['message'] ?? 'تعذر عكس الفرز'],
                    (int) ($result['code'] ?? 422)
                );
            }

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data'    => $result['data'] ?? [],
            ], 201);

        } catch (ValidationException $e) {
            return response()->json(['message' => 'بيانات غير صحيحة', 'errors' => $e->errors()], 422);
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
                'imd.lot_source_detail_id',
                'im.source_type', 'im.movement_type', 'im.document_number'
            )
            ->get();

        if ($inDetails->isEmpty()) {
            return response()->json(['success' => true, 'data' => []]);
        }

        // ✅ معادلة واحدة لحساب المتبقي من كل دفعة (مرتبط + خصم ظلّي
        // للصادر التاريخي غير المرتبط) — نفس الدالة تُستخدم في العرض المفلتر.
        $remainingById = $this->batchBalanceRemaining();

        $groupKeyOf = static function ($row): string {
            // المفتاح بلا نوع: محرك المخزون يحتسب المتاح لكل
            // (صنف/مخزن/وحدة/مورد) بلا نوع، وتوحيد المفتاح يمنع بقاء صادر
            // تاريخي غير مرتبط بلا خصم. النوع يبقى فاصلاً في دمج الصفوف أدناه.
            $u = $row->unit_id !== null ? $row->unit_id : 'null';
            $s = $row->supplier_account_id !== null ? $row->supplier_account_id : 'null';
            return "{$row->item_id}:{$row->warehouse_id}:{$u}:{$s}";
        };

        $sortDocByGroup = [];

        foreach ($inDetails as $in) {
            $gk = $groupKeyOf($in);

            if ($in->movement_type === InventoryMovement::TYPE_SORTING_IN
                && $in->document_number !== null
                && !str_starts_with($in->document_number, 'REV-')) {
                $sortDocByGroup[$gk] = $in->document_number;
            }
        }

        // 3) دمج الدفعات المتبقية ذات المصدر والسعر والتكلفة المتطابقة فقط،
        // وفصل الدفعات مختلفة السعر أو المصدر (شراء / مرتجع بيع / فرز).
        $activeBuckets = [];
        $batchDetails  = [];

        foreach ($inDetails as $in) {
            $id  = (int) $in->movement_detail_id;
            $rem = $remainingById[$id] ?? 0.0;
            if ($rem <= 0.000001) continue;

            // تفاصيل كل دفعة — تُعرض مع الصف المجمّع ولا تُدمج في قاعدة البيانات.
            $batchDetails[$id] = [
                'batch_id'            => $id,
                'quantity'            => round($rem, 6),
                'unit_cost'           => (float) $in->unit_cost,
                'sale_price'          => $in->sale_price !== null ? (float) $in->sale_price : 0.0,
                'min_price'           => $in->min_price !== null ? (float) $in->min_price : 0.0,
                'max_price'           => $in->max_price !== null ? (float) $in->max_price : 0.0,
                'type_id'             => $in->type_id !== null ? (int) $in->type_id : null,
                'supplier_account_id' => $in->supplier_account_id !== null ? (int) $in->supplier_account_id : null,
                'supplier_name'       => $in->supplier_name ?? '',
                'code'                => $in->code ?? '',
                'source_batch_id'     => $in->lot_source_detail_id !== null ? (int) $in->lot_source_detail_id : null,
            ];

            $gk       = $groupKeyOf($in);
            $costKey  = number_format((float) $in->unit_cost, 4, '.', '');
            $saleKey  = number_format((float) ($in->sale_price ?? 0), 4, '.', '');
            $typeKey  = $in->type_id !== null ? (int) $in->type_id : 'null';
            $origin   = $this->balanceOrigin($in);
            $bucketKey = "{$gk}|{$typeKey}|{$costKey}|{$saleKey}|{$origin}";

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

        // ✅ عرض مجمّع (group=1): صف واحد لكل (صنف/مخزن/وحدة).
        // الدمج في العرض فقط — صفوف الدفعات تبقى كما هي في قاعدة البيانات
        // وتُعاد تفاصيلها داخل الحقل batches.
        $groupedRequested = $request->boolean('group');
        $mergedBuckets    = [];

        if ($groupedRequested) {
            foreach ($activeBuckets as $b) {
                $key = $b['item_id'] . ':' . $b['warehouse_id']
                    . ':' . ($b['unit_id'] !== null ? $b['unit_id'] : 'null');

                if (!isset($mergedBuckets[$key])) {
                    $mergedBuckets[$key] = [
                        'group_key'            => $key,
                        'batch_ids'            => [],
                        'item_id'              => $b['item_id'],
                        'type_id'              => $b['type_id'],
                        'warehouse_id'         => $b['warehouse_id'],
                        'unit_id'              => $b['unit_id'],
                        'supplier_account_id'  => $b['supplier_account_id'],
                        'supplier_name'        => $b['supplier_name'],
                        'code'                 => $b['code'],
                        'quantity'             => 0.0,
                        'unit_cost'            => 0.0,
                        'cost_total'           => 0.0,
                        'sale_price'           => 0.0,
                        'min_price'            => 0.0,
                        'max_price'            => 0.0,
                        'sort_documents'       => [],
                        'sort_document_number' => null,
                        '_order'               => 0,
                        '_lead_qty'            => 0.0,
                        '_type_keys'           => [],
                        '_supplier_keys'       => [],
                        'supplier_count'       => 1,
                    ];
                }

                $g = &$mergedBuckets[$key];

                $g['quantity']   += $b['quantity'];
                $g['cost_total'] += $b['quantity'] * $b['unit_cost'];
                $g['batch_ids']   = array_merge($g['batch_ids'], $b['batch_ids']);
                $g['_order']      = max($g['_order'], $b['_order']);

                // قيم العرض تتبع الدفعة الأكبر كمية (وعند التساوي الأعلى سعراً).
                $isLead = $b['quantity'] > $g['_lead_qty'] + 0.000001
                    || (abs($b['quantity'] - $g['_lead_qty']) <= 0.000001 && $b['sale_price'] > $g['sale_price']);

                if ($isLead) {
                    $g['_lead_qty']  = $b['quantity'];
                    $g['sale_price'] = $b['sale_price'];
                    $g['min_price']  = $b['min_price'];
                    $g['max_price']  = $b['max_price'];
                    if (!empty($b['code'])) $g['code'] = $b['code'];
                }

                $g['_type_keys'][]     = $b['type_id'] !== null ? (string) $b['type_id'] : 'null';
                $g['_supplier_keys'][] = $b['supplier_account_id'] !== null ? (string) $b['supplier_account_id'] : 'null';

                if ($b['sort_document_number'] !== null) {
                    $g['sort_documents'][] = $b['sort_document_number'];
                }

                unset($g);
            }

            foreach ($mergedBuckets as &$g) {
                $g['unit_cost'] = $g['quantity'] > 0 ? $g['cost_total'] / $g['quantity'] : 0.0;
                unset($g['cost_total'], $g['_lead_qty']);

                if (count(array_unique($g['_type_keys'])) > 1) {
                    $g['type_id'] = null;
                }
                unset($g['_type_keys']);

                $g['supplier_count'] = count(array_unique($g['_supplier_keys']));
                if ($g['supplier_count'] > 1) {
                    $g['supplier_account_id'] = null;
                    $g['supplier_name']       = '';
                }
                unset($g['_supplier_keys']);

                $g['sort_documents'] = array_values(array_unique($g['sort_documents']));
                $g['sort_document_number'] = count($g['sort_documents']) === 1
                    ? $g['sort_documents'][0]
                    : null;
            }
            unset($g);
        }

        $buckets      = $groupedRequested ? array_values($mergedBuckets) : array_values($activeBuckets);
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

            $row = [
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

            if ($groupedRequested) {
                $row['supplier_count'] = $b['supplier_count'];
                $row['batch_ids']      = array_values($b['batch_ids']);
                $row['sort_documents'] = $b['sort_documents'];
                $row['batches'] = array_values(array_filter(array_map(
                    function ($detailId) use ($batchDetails, $types, $units, $b) {
                        if (!isset($batchDetails[$detailId])) return null;
                        $d = $batchDetails[$detailId];
                        $d['type_name'] = $d['type_id'] !== null ? ($types[$d['type_id']] ?? '') : '';
                        $d['unit_name'] = $b['unit_id'] !== null ? ($units[$b['unit_id']] ?? '') : '';
                        return $d;
                    },
                    $b['batch_ids']
                )));
            }

            $rows[] = $row;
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

        // ✅ نفس معادلة العرض الكلي: المرتبط + الخصم الظلّي للصادر غير المرتبط
        // (بيع/مرتجع شراء/توزيع/فرز) — فلا يختلف الرصيد بين العرضين.
        $remainingById = $this->batchBalanceRemaining();

        $itemIds      = $batches->pluck('item_id')->unique()->filter()->values()->toArray();
        $typeIds      = $batches->pluck('type_id')->unique()->filter()->values()->toArray();
        $warehouseIds = $batches->pluck('warehouse_id')->unique()->filter()->values()->toArray();
        $unitIds      = $batches->pluck('unit_id')->unique()->filter()->values()->toArray();

        $items      = \App\Models\Inventory\Item::whereIn('itemID', $itemIds)->pluck('itemName2', 'itemID')->toArray();
        $types      = \App\Models\Inventory\Type::whereIn('id', $typeIds)->pluck('name', 'id')->toArray();
        $warehouses = \App\Models\Inventory\Stock::whereIn('StockID', $warehouseIds)->pluck('StockName', 'StockID')->toArray();
        $units      = \App\Models\Inventory\Unit::whereIn('UnitID', $unitIds)->pluck('UnitName', 'UnitID')->toArray();

        $rows = $batches->map(function ($b) use ($remainingById, $items, $types, $warehouses, $units) {
            $avail = (float) ($remainingById[(int) $b->batch_id] ?? 0.0);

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
    // حساب المتبقي الموحّد لكل دفعة (عرض عام + مفلتر)
    // =====================================================

    /**
     * الرصيد المتبقي لكل صف دخول، بمعادلة واحدة:
     *   1) خصم الصادر المرتبط بالدفعة (lot_source_detail_id) — كل الأنواع
     *      عدا "بيع توزيع" التوثيقية (لا خصم مزدوج).
     *   2) خصم ظلّي في الذاكرة للصادر غير المرتبط بأي دفعة، FIFO على دفعات
     *      نفس المجموعة (صنف/مخزن/وحدة/مورد) — لا يُنشئ روابط ولا يكتب شيئاً.
     *   3) ما يزيد عن كمية الدفعة يُرحّل لمجموعة الصادر نفسها (لا كمية سالبة).
     *
     * @return array<int, float> معرّف صف الدخول => الكمية المتبقية
     */
    private function batchBalanceRemaining(): array
    {
        $inDetails = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->join('items as it', 'it.itemID', '=', 'imd.item_id')
            ->where('it.is_active', 1)
            ->where('im.direction', 'in')
            ->orderBy('imd.movement_detail_id')
            ->select([
                'imd.movement_detail_id', 'imd.item_id', 'imd.warehouse_id',
                'imd.unit_id', 'imd.supplier_account_id', 'imd.quantity',
            ])
            ->get();

        if ($inDetails->isEmpty()) {
            return [];
        }

        $remainingByGroup = [];
        $remaining        = [];

        foreach ($inDetails as $in) {
            $id  = (int) $in->movement_detail_id;
            $gk  = $this->balanceGroupKey(
                (int) $in->item_id,
                (int) $in->warehouse_id,
                $in->unit_id,
                $in->supplier_account_id
            );

            $remaining[$id]           = (float) $in->quantity;
            $remainingByGroup[$gk][]  = $id;
        }

        $outDetails = DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->where('im.direction', 'out')
            ->where('im.movement_type', '!=', InventoryMovement::TYPE_SALE_DISTRIBUTION)
            ->select([
                'imd.item_id', 'imd.warehouse_id', 'imd.unit_id',
                'imd.supplier_account_id', 'imd.lot_source_detail_id', 'imd.quantity',
            ])
            ->get();

        // الصادر غير المرتبط يُجمَّع لكل مجموعة ثم يُخصم FIFO في الذاكرة
        $unlinkedByGroup = [];

        foreach ($outDetails as $out) {
            $qty   = (float) $out->quantity;
            $lotId = $out->lot_source_detail_id !== null ? (int) $out->lot_source_detail_id : null;

            if ($lotId !== null && isset($remaining[$lotId])) {
                $take = min($qty, $remaining[$lotId]);
                $remaining[$lotId] -= $take;
                $qty -= $take;
            }

            if ($qty <= 0.000001) {
                continue;
            }

            $gk = $this->balanceGroupKey(
                (int) $out->item_id,
                (int) $out->warehouse_id,
                $out->unit_id,
                $out->supplier_account_id
            );

            $unlinkedByGroup[$gk] = ($unlinkedByGroup[$gk] ?? 0.0) + $qty;
        }

        foreach ($unlinkedByGroup as $gk => $unlinkedQty) {
            if ($unlinkedQty <= 0.000001 || empty($remainingByGroup[$gk])) {
                continue;
            }

            $left = $unlinkedQty;

            foreach ($remainingByGroup[$gk] as $id) {
                if ($left <= 0.000001) {
                    break;
                }

                $available = $remaining[$id] ?? 0.0;

                if ($available <= 0.000001) {
                    continue;
                }

                $take = min($available, $left);
                $remaining[$id] = $available - $take;
                $left -= $take;
            }
        }

        return $remaining;
    }

    /**
     * مفتاح مجموعة الرصيد — مطابق لتعريف محرك المخزون
     * (item/warehouse/unit/supplier بلا نوع).
     */
    private function balanceGroupKey(int $itemId, int $warehouseId, $unitId, $supplierAccountId): string
    {
        return $itemId . ':' . $warehouseId
            . ':' . ($unitId !== null ? (int) $unitId : 'null')
            . ':' . ($supplierAccountId !== null ? (int) $supplierAccountId : 'null');
    }

    /**
     * مصدر الدفعة لعرض الأرصدة — يمنع دمج دفعة شراء مع دفعة مرتجع بيع.
     */
    private function balanceOrigin($inDetail): string
    {
        $source = $inDetail->source_type ?? null;

        return match ($source) {
            InventoryMovement::SOURCE_PURCHASE_INVOICE => 'purchase',
            InventoryMovement::SOURCE_SALES_RETURN     => 'sales_return',
            InventoryMovement::SOURCE_PURCHASE_RETURN  => 'purchase_return',
            InventoryMovement::SOURCE_SORTING          => 'sorting',
            InventoryMovement::SOURCE_DISTRIBUTION     => 'distribution',
            null                                       => 'manual:' . ($inDetail->movement_type ?? 'supply'),
            default                                    => (string) $source,
        };
    }

    // =====================================================
    // دوال مساعدة
    // =====================================================
    private function validateMovement(Request $request)
    {
        $validator = Validator::make($request->all(), [
            // الحركات اليدوية المعتمدة فقط: توريد وصرف مخزني.
            // البيع/الشراء/المرتجعات تُنشأ من مستنداتها، والفرز من شاشته.
            'movement_type'   => ['required', 'string', 'in:supply,issue'],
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