<?php

namespace App\Services\Inventory;

use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Inventory\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    // =====================================================
    // قفل صفوف المخزون
    // =====================================================
    public function lockStockRows(array $details): void
    {
        $pairs = [];

        foreach ($details as $row) {
            $itemId      = (int) ($row['item_id'] ?? 0);
            $warehouseId = (int) ($row['warehouse_id'] ?? 0);
            $unitId      = isset($row['unit_id']) && $row['unit_id'] !== null ? (int) $row['unit_id'] : null;
            $supplierId  = !empty($row['supplier_account_id']) ? (int) $row['supplier_account_id'] : null;

            if (!$itemId || !$warehouseId) continue;

            $key = $itemId . '|' . $warehouseId . '|' . ($unitId ?? 0) . '|' . ($supplierId ?? 0);
            $pairs[$key] = [
                'item_id'      => $itemId,
                'warehouse_id' => $warehouseId,
                'unit_id'      => $unitId,
                'supplier_account_id' => $supplierId,
            ];
        }

        if (empty($pairs)) return;

        ksort($pairs);

        DB::table('inventory_movement_details')
            ->where(function ($q) use ($pairs) {
                foreach ($pairs as $pair) {
                    $q->orWhere(function ($sub) use ($pair) {
                        $sub->where('item_id', $pair['item_id'])
                            ->where('warehouse_id', $pair['warehouse_id']);
                        if ($pair['unit_id']) $sub->where('unit_id', $pair['unit_id']);
                        if ($pair['supplier_account_id'] !== null) {
                            $sub->where('supplier_account_id', $pair['supplier_account_id']);
                        }
                    });
                }
            })
            ->lockForUpdate()
            ->pluck('movement_detail_id');
    }

    // =====================================================
    // القراءة
    // ملاحظة مهمة: حركات "بيع توزيع" (sale_distribution) توثيقية
    // فقط — البضاعة خرجت فعلياً من المخزن عبر حركة "توزيع" عند
    // حفظ التوزيع، لذلك تُستثنى من مجموع الخروج لتفادي الخصم المزدوج.
    // الاستثناء مركزي في scopeRealOutflow على InventoryMovementDetail —
    // أي استعلام خروج جديد يجب أن يمر عبره.
    // =====================================================
    public function availableQuantity(int $itemId, int $warehouseId, ?int $unitId = null): float
    {
        $in = InventoryMovementDetail::query()
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movement_details.item_id', $itemId)
            ->where('inventory_movement_details.warehouse_id', $warehouseId)
            ->when($unitId !== null, fn($q) => $q->where('inventory_movement_details.unit_id', $unitId))
            ->where('inventory_movements.direction', 'in')
            ->sum('inventory_movement_details.quantity');

        $out = InventoryMovementDetail::query()
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movement_details.item_id', $itemId)
            ->where('inventory_movement_details.warehouse_id', $warehouseId)
            ->when($unitId !== null, fn($q) => $q->where('inventory_movement_details.unit_id', $unitId))
            ->realOutflow()
            ->sum('inventory_movement_details.quantity');

        return (float) $in - (float) $out;
    }

    public function isAvailable(int $itemId, int $warehouseId, float $qty, ?int $unitId = null): bool
    {
        return $this->availableQuantity($itemId, $warehouseId, $unitId) >= $qty;
    }

    /**
     * الرصيد الحقيقي المتبقي لكل صف دخول داخل مجموعة (صنف/مخزن/وحدة/مورد).
     *
     * المعادلة الموحّدة (نفس معادلة شاشة أرصدة الدفعات):
     *  1) خصم كل صادر مرتبط بالدفعة عبر lot_source_detail_id — كل الأنواع
     *     عدا "بيع توزيع" التوثيقي (البضاعة خرجت بحركة التوزيع نفسها).
     *  2) خصم ظلّي FIFO في الذاكرة لبقية الصادر غير المرتبط (بيانات تاريخية)،
     *     فلا يمكن صرف أو فرز كمية سبق بيعها دون رابط دفعة.
     *
     * قراءة فقط: لا يكتب شيئاً ولا يعدّل أي سجل تاريخي.
     *
     * @return array<int, float> movement_detail_id => الكمية المتبقية
     */
    public function batchRemainingMap(
        int $itemId,
        int $warehouseId,
        ?int $unitId,
        ?int $supplierAccountId,
        bool $lockRead = false
    ): array {
        $applyGroup = function ($query) use ($itemId, $warehouseId, $unitId, $supplierAccountId) {
            $query->where('inventory_movement_details.item_id', $itemId)
                ->where('inventory_movement_details.warehouse_id', $warehouseId)
                ->when($unitId !== null, fn ($q) => $q->where('inventory_movement_details.unit_id', $unitId))
                ->when(
                    $supplierAccountId === null,
                    fn ($q) => $q->whereNull('inventory_movement_details.supplier_account_id'),
                    fn ($q) => $q->where('inventory_movement_details.supplier_account_id', $supplierAccountId)
                );
        };

        $ins = InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.direction', 'in')
            ->orderBy('inventory_movement_details.movement_detail_id');

        $applyGroup($ins);

        /* قراءة قافلة (F-5): داخل المعاملة تعطي آخر نسخة مثبّتة من صفوف
           الدفعات بدل snapshot قديمة من REPEATABLE READ. */
        $ins = $ins->select(
            'inventory_movement_details.movement_detail_id',
            'inventory_movement_details.quantity'
        )->when($lockRead, fn ($q) => $q->lockForUpdate())->get();

        if ($ins->isEmpty()) {
            return [];
        }

        $remaining = [];
        $ids       = [];

        foreach ($ins as $in) {
            $id = (int) $in->movement_detail_id;
            $remaining[$id] = (float) $in->quantity;
            $ids[] = $id;
        }

        $linkedOut = InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->whereIn('inventory_movement_details.lot_source_detail_id', $ids)
            ->where('im.direction', 'out')
            ->where('im.movement_type', '!=', InventoryMovement::TYPE_SALE_DISTRIBUTION)
            ->select('inventory_movement_details.lot_source_detail_id as lot_id')
            ->selectRaw('SUM(inventory_movement_details.quantity) as qty')
            ->groupBy('inventory_movement_details.lot_source_detail_id')
            ->get();

        foreach ($linkedOut as $row) {
            $id = (int) $row->lot_id;

            if (!isset($remaining[$id])) {
                continue;
            }

            $remaining[$id] = max(0.0, $remaining[$id] - (float) $row->qty);
        }

        $unlinkedQuery = InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.direction', 'out')
            ->where('im.movement_type', '!=', InventoryMovement::TYPE_SALE_DISTRIBUTION)
            ->whereNull('inventory_movement_details.lot_source_detail_id');

        $applyGroup($unlinkedQuery);

        $unlinkedQty = (float) $unlinkedQuery->sum('inventory_movement_details.quantity');

        foreach ($ids as $id) {
            if ($unlinkedQty <= 0.000001) {
                break;
            }

            $available = $remaining[$id];

            if ($available <= 0.000001) {
                continue;
            }

            $take = min($available, $unlinkedQty);
            $remaining[$id] = $available - $take;
            $unlinkedQty -= $take;
        }

        return $remaining;
    }

    public function availableQuantityForSupplier(int $itemId, int $warehouseId, ?int $unitId, ?int $supplierAccountId): float
    {
        $in = InventoryMovementDetail::query()
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movement_details.item_id', $itemId)
            ->where('inventory_movement_details.warehouse_id', $warehouseId)
            ->when($unitId !== null, fn($q) => $q->where('inventory_movement_details.unit_id', $unitId))
            ->when(
                $supplierAccountId === null,
                fn($q) => $q->whereNull('inventory_movement_details.supplier_account_id'),
                fn($q) => $q->where('inventory_movement_details.supplier_account_id', $supplierAccountId)
            )
            ->where('inventory_movements.direction', 'in')
            ->sum('inventory_movement_details.quantity');

        $out = InventoryMovementDetail::query()
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movement_details.item_id', $itemId)
            ->where('inventory_movement_details.warehouse_id', $warehouseId)
            ->when($unitId !== null, fn($q) => $q->where('inventory_movement_details.unit_id', $unitId))
            ->when(
                $supplierAccountId === null,
                fn($q) => $q->whereNull('inventory_movement_details.supplier_account_id'),
                fn($q) => $q->where('inventory_movement_details.supplier_account_id', $supplierAccountId)
            )
            ->realOutflow()
            ->sum('inventory_movement_details.quantity');

        return (float) $in - (float) $out;
    }

    /**
     * الكمية المحجوزة (نشطة) لمجموعة (صنف/مخزن/وحدة/مورد).
     *
     * التوزيع حجز لا حركة: الحجز لا يخصم الرصيد الفعلي (availableQuantity
     * لا يتأثر به)، لكنه يمنع التصرف بالكمية المحجوزة — سواء ببيع مباشر،
     * أو فرز، أو إرجاع للمورد.
     */
    public function reservedQuantity(
        int $itemId,
        int $warehouseId,
        ?int $unitId,
        ?int $supplierAccountId
    ): float {
        return (float) DB::table('distribution_details as dd')
            ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
            ->join('inventory_movement_details as md', 'md.movement_detail_id', '=', 'dd.movement_detail_id')
            ->where('md.item_id', $itemId)
            ->where('md.warehouse_id', $warehouseId)
            ->when($unitId !== null, fn ($q) => $q->where('md.unit_id', $unitId))
            ->when(
                $supplierAccountId === null,
                fn ($q) => $q->whereNull('md.supplier_account_id'),
                fn ($q) => $q->where('md.supplier_account_id', $supplierAccountId)
            )
            ->whereNull('dd.sales_invoice_id')
            ->whereNull('dd.invoiced_at')
            ->where('d.status', '!=', \App\Models\Purchases\Distribution::STATUS_CANCELLED)
            ->sum('dd.quantity_base');
    }

    public function lastCostForSupplier(int $itemId, int $warehouseId, ?int $unitId, ?int $supplierAccountId): float
    {
        $detail = InventoryMovementDetail::query()
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movement_details.item_id', $itemId)
            ->where('inventory_movement_details.warehouse_id', $warehouseId)
            ->when($unitId !== null, fn($q) => $q->where('inventory_movement_details.unit_id', $unitId))
            ->when(
                $supplierAccountId === null,
                fn($q) => $q->whereNull('inventory_movement_details.supplier_account_id'),
                fn($q) => $q->where('inventory_movement_details.supplier_account_id', $supplierAccountId)
            )
            ->where('inventory_movements.direction', 'in')
            ->orderByDesc('inventory_movement_details.movement_detail_id')
            ->select('inventory_movement_details.unit_cost')
            ->first();

        return $detail ? (float) $detail->unit_cost : 0;
    }

    public function lastCost(int $itemId, int $warehouseId, ?int $unitId = null): float
    {
        $detail = InventoryMovementDetail::query()
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movement_details.item_id', $itemId)
            ->where('inventory_movement_details.warehouse_id', $warehouseId)
            ->when($unitId !== null, fn($q) => $q->where('inventory_movement_details.unit_id', $unitId))
            ->where('inventory_movements.direction', 'in')
            ->orderByDesc('inventory_movement_details.movement_detail_id')
            ->select('inventory_movement_details.unit_cost')
            ->first();

        return $detail ? (float) $detail->unit_cost : 0;
    }

    public function currentUnitCost(int $itemId, ?int $typeId, int $warehouseId, int $unitId): float
    {
        $query = InventoryMovementDetail::query()
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movement_details.item_id', $itemId)
            ->where('inventory_movement_details.warehouse_id', $warehouseId)
            ->where('inventory_movement_details.unit_id', $unitId)
            ->where('inventory_movements.direction', 'in');

        if ($typeId !== null) {
            $query->where('inventory_movement_details.type_id', $typeId);
        }

        $detail = $query
            ->orderByDesc('inventory_movement_details.movement_detail_id')
            ->select('inventory_movement_details.unit_cost')
            ->first();

        return $detail ? (float) $detail->unit_cost : 0;
    }

    public function lastPricing(int $itemId, int $warehouseId, ?int $unitId = null, ?int $supplierAccountId = null): array
    {
        $query = InventoryMovementDetail::query()
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movement_details.item_id', $itemId)
            ->where('inventory_movement_details.warehouse_id', $warehouseId)
            ->when($unitId !== null, fn($q) => $q->where('inventory_movement_details.unit_id', $unitId))
            ->when(
                $supplierAccountId !== null,
                fn($q) => $q->where('inventory_movement_details.supplier_account_id', $supplierAccountId)
            )
            ->where('inventory_movements.direction', 'in')
            ->whereNotNull('inventory_movement_details.sale_price');

        $detail = $query
            ->orderByDesc('inventory_movement_details.movement_detail_id')
            ->select([
                'inventory_movement_details.sale_price',
                'inventory_movement_details.min_price',
                'inventory_movement_details.max_price',
            ])
            ->first();

        return [
            'sale_price' => $detail ? (float) $detail->sale_price : 0,
            'min_price'  => $detail ? (float) $detail->min_price  : 0,
            'max_price'  => $detail ? (float) $detail->max_price  : 0,
        ];
    }

    // =====================================================
    // محوّل وحدات الفرز
    // المرجع المخزني للوحدات:
    //   weight   : conversion_factor = عدد الجرامات في الوحدة (كيلو=1000، جرام=1)
    //   counting : وزن الوحدة يُدخل مع عملية الفرز (نفس أسلوب التوزيع)
    //   unclassified : لا تشارك في أي تحويل
    // =====================================================

    /**
     * جرامات الوحدة الواحدة من وحدة قياس معينة.
     *
     * @return float|null  null عندما يتعذر التحويل (وحدة غير مصنفة أو
     *                     وحدة عدّ بلا وزن مُدخل)
     */
    public function gramsPerUnit(Unit $unit, ?float $pieceWeightGrams): ?float
    {
        if ($unit->isWeight()) {
            $factor = (float) ($unit->conversion_factor ?? 0);

            return $factor > 0 ? $factor : null;
        }

        if ($unit->isCounting()) {
            return ($pieceWeightGrams !== null && $pieceWeightGrams > 0)
                ? (float) $pieceWeightGrams
                : null;
        }

        return null;
    }

    /**
     * خطة الفرز — الحساب المرجعي (الخادم هو المرجع النهائي).
     *
     * كل الكميات تُحوّل إلى الجرام أولاً (وحدة أساسية موحدة)، ثم:
     *   - إن كانت وحدة الناتج عدّية: تُنتج وحدات كاملة فقط (floor)، ويبقى
     *     الفائض في وحدة المصدر.
     *   - إن كانت وحدة الناتج وزنًا: تُنتج الكمية الكاملة (بلا كسور وحدات).
     *
     * وتحويل المصدر المستخدم يعود لوحدة المصدر بدقة 6 خانات، والمتبقي
     * يبقى في المصدر — فلا تُفقد أي كمية ولا يُنتج رصيد سالب.
     *
     * @return array{input_grams_per_unit: float, output_grams_per_unit: float,
     *               source_grams: float, output_quantity: float,
     *               used_source_quantity: float, remaining_source_quantity: float,
     *               remaining_grams: float, output_is_discrete: bool}
     */
    public function buildSortingPlan(array $data): array
    {
        $inputUnitId  = (int) ($data['input_unit_id'] ?? 0);
        $outputUnitId = (int) ($data['output_unit_id'] ?? 0);
        $inputQty     = round((float) ($data['input_quantity'] ?? 0), 6);

        $explicitOutput = array_key_exists('output_quantity', $data)
            && $data['output_quantity'] !== null
            && $data['output_quantity'] !== ''
            && is_numeric($data['output_quantity'])
            ? round((float) $data['output_quantity'], 6)
            : null;

        if ($inputUnitId <= 0 || $outputUnitId <= 0) {
            throw ValidationException::withMessages([
                'output_unit_id' => 'يجب تحديد وحدة المصدر ووحدة الناتج',
            ]);
        }

        if ($inputUnitId === $outputUnitId) {
            throw ValidationException::withMessages([
                'output_unit_id' => 'وحدة المصدر ووحدة الناتج يجب أن تكونا مختلفتين',
            ]);
        }

        if ($inputQty <= 0) {
            throw ValidationException::withMessages([
                'input_quantity' => 'الكمية المفرزة يجب أن تكون أكبر من صفر',
            ]);
        }

        $units = Unit::query()
            ->whereIn('UnitID', [$inputUnitId, $outputUnitId])
            ->get()
            ->keyBy('UnitID');

        $inputUnit  = $units->get($inputUnitId);
        $outputUnit = $units->get($outputUnitId);

        if (!$inputUnit || !$outputUnit) {
            throw ValidationException::withMessages([
                'output_unit_id' => 'وحدة القياس المحددة غير موجودة',
            ]);
        }

        if ($inputUnit->isUnclassified() || $outputUnit->isUnclassified()) {
            throw ValidationException::withMessages([
                'output_unit_id' => 'لا يمكن التحويل إلى/من وحدة غير مصنفة — اضبط نوع الوحدة (وزن/عدّ) من شاشة الوحدات',
            ]);
        }

        if ($inputUnit->isCounting() && $outputUnit->isCounting()) {
            throw ValidationException::withMessages([
                'output_unit_id' => 'لا يمكن التحويل بين وحدتي عدّ — يجب أن تكون إحدى الوحدتين وحدة وزن',
            ]);
        }

        // وزن/مقدار الوحدة الواحدة (يُستخدم عند وجود وحدة عدّ)
        $pieceGrams = null;
        $pieceWeight = $data['piece_weight'] ?? null;

        if ($pieceWeight !== null && $pieceWeight !== '' && is_numeric($pieceWeight) && (float) $pieceWeight > 0) {
            $pieceWeightUnitId = !empty($data['piece_weight_unit_id'])
                ? (int) $data['piece_weight_unit_id']
                : null;

            $pieceWeightUnit = $pieceWeightUnitId ? Unit::find($pieceWeightUnitId) : null;

            if ($pieceWeightUnit && !$pieceWeightUnit->isWeight()) {
                throw ValidationException::withMessages([
                    'piece_weight_unit_id' => 'وحدة مقدار الوحدة يجب أن تكون وحدة وزن (جرام/كيلو)',
                ]);
            }

            // الافتراضي: الجرام (معامل 1) عندما لا تُحدَّد وحدة للمقدار
            $factor = $pieceWeightUnit ? (float) $pieceWeightUnit->conversion_factor : 1.0;
            if ($factor <= 0) $factor = 1.0;

            $pieceGrams = round((float) $pieceWeight * $factor, 9);
        }

        $inputGramsPerUnit  = $this->gramsPerUnit($inputUnit, $pieceGrams);
        $outputGramsPerUnit = $this->gramsPerUnit($outputUnit, $pieceGrams);

        /* توافق مع الطلبات القديمة التي تحدّد عدد الوحدات الناتجة صراحةً
           دون وزن وحدة (النسبة تُشتق منها). الشاشة الجديدة ترسل وزن
           الوحدة دائمًا، فهذا المسار للنداءات البرمجية القديمة فقط. */
        if ($outputGramsPerUnit === null
            && $inputGramsPerUnit !== null && $inputGramsPerUnit > 0
            && $outputUnit->isCounting()
            && $explicitOutput !== null && $explicitOutput > 0) {
            $outputGramsPerUnit = round(($inputQty * $inputGramsPerUnit) / $explicitOutput, 9);
        }

        if ($inputGramsPerUnit === null || $outputGramsPerUnit === null
            || $inputGramsPerUnit <= 0 || $outputGramsPerUnit <= 0) {
            throw ValidationException::withMessages([
                'piece_weight' => 'يجب إدخال وزن/مقدار الوحدة الواحدة (بجرام أو كيلو) للتحويل بين وحدة وزن ووحدة عدّ',
            ]);
        }

        $sourceGrams      = round($inputQty * $inputGramsPerUnit, 9);
        $outputIsDiscrete = $outputUnit->isCounting();
        $maxOutput        = $sourceGrams / $outputGramsPerUnit;

        if ($outputIsDiscrete) {
            // وحدات كاملة فقط — هامش 1e-9 لتفادي أخطاء الأعداد العائمة
            $maxWhole = (float) floor($maxOutput + 1e-9);

            if ($explicitOutput !== null) {
                if (abs($explicitOutput - round($explicitOutput)) > 1e-6) {
                    throw ValidationException::withMessages([
                        'output_quantity' => 'لا يمكن إنتاج وحدات جزئية — عدد الوحدات الناتجة يجب أن يكون صحيحًا',
                    ]);
                }

                $outputQty = (float) (int) round($explicitOutput);

                if ($outputQty > $maxWhole) {
                    throw ValidationException::withMessages([
                        'output_quantity' => "الكمية المدخلة لا تكفي لإنتاج {$outputQty} وحدة كاملة — أقصى عدد ممكن هو {$maxWhole}",
                    ]);
                }
            } else {
                $outputQty = $maxWhole;
            }
        } else {
            $outputQty = $explicitOutput !== null ? $explicitOutput : $maxOutput;

            if ($outputQty > $maxOutput + 1e-9) {
                throw ValidationException::withMessages([
                    'output_quantity' => 'الكمية الناتجة أكبر من الكمية المتاحة في المصدر',
                ]);
            }

            $outputQty = round($outputQty, 6);
        }

        if ($outputQty <= 0) {
            throw ValidationException::withMessages([
                'input_quantity' => 'الكمية المدخلة لا تكفي لإنتاج وحدة كاملة من الوحدة الناتجة',
            ]);
        }

        $usedGrams      = round($outputQty * $outputGramsPerUnit, 9);
        $remainingGrams = max(0.0, round($sourceGrams - $usedGrams, 9));

        $usedInputQty      = round($usedGrams / $inputGramsPerUnit, 6);
        $remainingInputQty = round($remainingGrams / $inputGramsPerUnit, 6);

        if ($usedInputQty > $inputQty) {
            $usedInputQty      = $inputQty;
            $remainingInputQty = 0.0;
        }

        return [
            'input_grams_per_unit'   => $inputGramsPerUnit,
            'output_grams_per_unit'  => $outputGramsPerUnit,
            'source_grams'           => $sourceGrams,
            'output_quantity'        => $outputQty,
            'used_source_quantity'   => $usedInputQty,
            'remaining_source_quantity' => $remainingInputQty,
            'remaining_grams'        => $remainingGrams,
            'output_is_discrete'     => $outputIsDiscrete,
        ];
    }

    // =====================================================
    // الفرز — مع دعم batch_id (فاتورة محددة)
    // ملاحظة: مجموع الموزّع يُقرأ من quantity_base (الكمية محوّلة
    // إلى وحدة الدفعة) لضمان صحة المقارنة مع وحدات توزيع مختلفة.
    // =====================================================
    public function sortInventory(array $data): array
    {
        $keys = InventoryLockService::groupKeys([[
            'item_id'      => $data['item_id'] ?? null,
            'warehouse_id' => $data['warehouse_id'] ?? null,
        ]]);

        return InventoryLockService::withLock(
            $keys,
            fn () => $this->sortInventoryLocked($data)
        );
    }

    protected function sortInventoryLocked(array $data): array
    {
        return DB::transaction(function () use ($data) {

            $itemId       = (int) $data['item_id'];
            $typeId       = isset($data['type_id']) && $data['type_id'] !== null ? (int) $data['type_id'] : null;
            $warehouseId  = (int) $data['warehouse_id'];
            $inputUnitId  = (int) $data['input_unit_id'];
            $outputUnitId = (int) $data['output_unit_id'];
            $inputQty     = (float) $data['input_quantity'];
            $supplierId   = !empty($data['supplier_account_id']) ? (int) $data['supplier_account_id'] : null;
            $batchId      = !empty($data['batch_id']) ? (int) $data['batch_id'] : null;
            $movementDate = $data['movement_date'] ?? now()->format('Y-m-d');

            if ($inputQty <= 0) {
                throw ValidationException::withMessages(['input_quantity' => 'الكمية المفرزة يجب أن تكون أكبر من صفر']);
            }
            if ($inputUnitId === $outputUnitId) {
                throw ValidationException::withMessages(['output_unit_id' => 'وحدة المصدر ووحدة الناتج يجب أن تكونا مختلفتين']);
            }

            /* ✅ خطة الفرز: كل الكميات تُحوّل إلى الجرام (وحدة أساسية موحدة)
               فلا يفترض النظام أن المصدر كيلو أو أن الناتج حبة. عدد الوحدات
               الناتجة يُشتق من وزن الوحدة الذي يحدده المستخدم، وتُنتج وحدات
               كاملة فقط عند تكون وحدة الناتج عدّية، ويبقى الفائض في المصدر. */
            $plan = $this->buildSortingPlan($data);

            $outputQty    = (float) $plan['output_quantity'];
            $usedInputQty = (float) $plan['used_source_quantity'];
            $remainingQty = (float) $plan['remaining_source_quantity'];

            $this->lockStockRows([
                ['item_id' => $itemId, 'warehouse_id' => $warehouseId, 'unit_id' => $inputUnitId, 'supplier_account_id' => $supplierId],
                ['item_id' => $itemId, 'warehouse_id' => $warehouseId, 'unit_id' => $outputUnitId, 'supplier_account_id' => $supplierId],
            ]);

            if ($batchId !== null) {
                $sourceDetail = InventoryMovementDetail::query()
                    ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
                    ->where('inventory_movement_details.movement_detail_id', $batchId)
                    ->where('inventory_movement_details.item_id', $itemId)
                    ->where('inventory_movement_details.warehouse_id', $warehouseId)
                    ->where('inventory_movement_details.unit_id', $inputUnitId)
                    ->where('inventory_movements.direction', 'in')
                    ->select(
                        'inventory_movement_details.movement_detail_id',
                        'inventory_movement_details.supplier_account_id',
                        'inventory_movement_details.unit_cost',
                        'inventory_movement_details.quantity as batch_quantity'
                    )
                    // قفل صف الدفعة مع قفل صفوف المجموعة (lockStockRows أعلاه)
                    // يمنع عمليتين متزامنتين من فرز نفس الرصيد.
                    ->lockForUpdate()
                    ->first();

                if (!$sourceDetail) {
                    throw ValidationException::withMessages([
                        'batch_id' => 'الدفعة المحددة غير موجودة أو لا تنتمي لهذا الصنف/المخزن/الوحدة',
                    ]);
                }

                /* ✅ الرصيد الحقيقي للدفعة: كل الصادر المرتبط بها (بيع/توزيع/
                   مرتجع شراء/فرز) بالإضافة إلى حصتها من الصادر التاريخي غير
                   المرتبط (FIFO) — نفس معادلة شاشة أرصدة الدفعات. كان الفحص
                   السابق يطرح التوزيع والفرز فقط، فيسمح بفرز كمية سبق بيعها. */
                $remaining = $this->batchRemainingMap(
                    $itemId,
                    $warehouseId,
                    $inputUnitId,
                    $sourceDetail->supplier_account_id !== null
                        ? (int) $sourceDetail->supplier_account_id
                        : null,
                    true
                );

                /* الحجز النشط على هذه الدفعة يمنع التصرف بها (فرز/بيع/إرجاع). */
                $reservedForBatch = (float) DB::table('distribution_details as dd')
                    ->join('distributions as d', 'd.id', '=', 'dd.distribution_id')
                    ->where('dd.movement_detail_id', $batchId)
                    ->whereNull('dd.sales_invoice_id')
                    ->whereNull('dd.invoiced_at')
                    ->where('d.status', '!=', \App\Models\Purchases\Distribution::STATUS_CANCELLED)
                    ->sum('dd.quantity_base');

                $batchAvailable = max(
                    0,
                    (float) ($remaining[$batchId] ?? 0) - $reservedForBatch
                );

                if ($batchAvailable < $usedInputQty) {
                    throw ValidationException::withMessages([
                        'input_quantity' => "الكمية المتاحة من هذه الدفعة ({$batchAvailable}) أقل من المطلوب ({$usedInputQty})",
                    ]);
                }
            } else {
                $available = $this->availableQuantityForSupplier($itemId, $warehouseId, $inputUnitId, $supplierId)
                    - $this->reservedQuantity($itemId, $warehouseId, $inputUnitId, $supplierId);
                if ($available < $usedInputQty) {
                    throw ValidationException::withMessages([
                        'input_quantity' => "الكمية المتوفرة من دفعة هذا المورد ({$available}) أقل من المطلوب ({$usedInputQty})",
                    ]);
                }

                $sourceDetail = InventoryMovementDetail::query()
                    ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
                    ->where('inventory_movement_details.item_id', $itemId)
                    ->where('inventory_movement_details.warehouse_id', $warehouseId)
                    ->where('inventory_movement_details.unit_id', $inputUnitId)
                    ->where('inventory_movements.direction', 'in')
                    ->when(
                        $supplierId !== null,
                        fn($q) => $q->where('inventory_movement_details.supplier_account_id', $supplierId),
                        fn($q) => $q->whereNull('inventory_movement_details.supplier_account_id')
                    )
                    ->orderByDesc('inventory_movement_details.movement_detail_id')
                    ->select(
                        'inventory_movement_details.movement_detail_id',
                        'inventory_movement_details.supplier_account_id',
                        'inventory_movement_details.unit_cost'
                    )
                    ->first();
            }

            $unitCostInput = ($sourceDetail && (float) ($sourceDetail->unit_cost ?? 0) > 0)
                ? (float) $sourceDetail->unit_cost
                : $this->currentUnitCost($itemId, $typeId, $warehouseId, $inputUnitId);
            if ($unitCostInput <= 0) {
                throw ValidationException::withMessages([
                    'item_id' => 'لا يوجد سجل تكلفة صالح لهذا الصنف في الوحدة المحددة لهذا المورد',
                ]);
            }

            $sourceSupplierId = $sourceDetail?->supplier_account_id;
            $sourceDetailId   = $sourceDetail?->movement_detail_id;

            $inputTotal     = round($usedInputQty * $unitCostInput, 6);
            $unitCostOutput = $outputQty > 0 ? round($inputTotal / $outputQty, 6) : 0;
            $documentNumber = $this->nextSortingDocumentNumber();

            // أرقام الحركتين (خروج ثم دخول) من العداد الذرّي المشترك —
            // بلا قراءة آخر صف ولا أقفال فجوة (سبب Deadlock سابقاً).
            $nextDisplayId = self::nextMovementNumber();

            // OUT
            $outMovement = InventoryMovement::create([
                'display_id'      => (string) $nextDisplayId,
                'movement_type'   => InventoryMovement::TYPE_SORTING_OUT,
                'direction'       => InventoryMovement::DIRECTION_OUT,
                'movement_date'   => $movementDate,
                'document_number' => $documentNumber,
                'warehouse_id'    => $warehouseId,
                'statement'       => $remainingQty > 0
                    ? "فرز - {$documentNumber} - صرف {$usedInputQty} من الكمية الأصلية (المتبقي {$remainingQty} في المصدر)"
                    : "فرز - {$documentNumber} - صرف الكمية الأصلية",
                'source_type'     => InventoryMovement::SOURCE_SORTING,
                'source_id'       => null,
                'total'           => $inputTotal,
            ]);

            InventoryMovementDetail::create([
                'movement_id'  => $outMovement->movement_id,
                'item_id'      => $itemId,
                'type_id'      => $typeId,
                'unit_id'      => $inputUnitId,
                'code'         => $data['code'] ?? null,
                'warehouse_id' => $warehouseId,
                'supplier_account_id'  => $sourceSupplierId,
                'lot_source_detail_id' => $sourceDetailId,
                'quantity'     => $usedInputQty,
                'unit_cost'    => $unitCostInput,
                'min_price'    => null,
                'max_price'    => null,
                'sale_price'   => null,
                'total'        => $inputTotal,
            ]);

            // IN — تخصيص ذرّي مستقل للحركة الثانية (لا زيادة محلية).
            $inDisplayId = self::nextMovementNumber();

            $inMovement = InventoryMovement::create([
                'display_id'      => (string) $inDisplayId,
                'movement_type'   => InventoryMovement::TYPE_SORTING_IN,
                'direction'       => InventoryMovement::DIRECTION_IN,
                'movement_date'   => $movementDate,
                'document_number' => $documentNumber,
                'warehouse_id'    => $warehouseId,
                'statement'       => "فرز - {$documentNumber} - إضافة الوحدات الناتجة",
                'source_type'     => InventoryMovement::SOURCE_SORTING,
                'source_id'       => $outMovement->movement_id,
                'total'           => $inputTotal,
            ]);

            InventoryMovementDetail::create([
                'movement_id'  => $inMovement->movement_id,
                'item_id'      => $itemId,
                'type_id'      => $typeId,
                'unit_id'      => $outputUnitId,
                'code'         => $data['code'] ?? null,
                'warehouse_id' => $warehouseId,
                'supplier_account_id'  => $sourceSupplierId,
                'lot_source_detail_id' => $sourceDetailId,
                'quantity'     => $outputQty,
                'unit_cost'    => $unitCostOutput,
                'min_price'    => isset($data['min_price']) ? (float) $data['min_price'] : null,
                'max_price'    => isset($data['max_price']) ? (float) $data['max_price'] : null,
                'sale_price'   => isset($data['sale_price']) ? (float) $data['sale_price'] : null,
                'total'        => $inputTotal,
            ]);

            $this->applyMovement($outMovement);
            $this->applyMovement($inMovement);

            return [
                'document_number'   => $documentNumber,
                'out_movement_id'   => $outMovement->movement_id,
                'in_movement_id'    => $inMovement->movement_id,
                'input_quantity'    => $inputQty,
                'output_quantity'   => $outputQty,
                'used_source_quantity'      => $usedInputQty,
                'remaining_source_quantity' => $remainingQty,
                'remaining_grams'           => $plan['remaining_grams'],
                'output_grams_per_unit'     => $plan['output_grams_per_unit'],
                'input_value'       => $inputTotal,
                'output_unit_cost'  => $unitCostOutput,
                'batch_id'          => $sourceDetailId,
            ];
        });
    }

    public function generateSortingNumber(): string
    {
        // عدّاد ذرّي (document_counters) — بديل النمط القديم بلا قفل.
        return $this->nextSortingDocumentNumber();
    }

    // =====================================================
    // عكس الفرز — لا يحذف الأصل ولا يمسّ ما تم استهلاكه
    //
    // المنطق:
    //   1) الحركات الأصلية (SORT) تبقى كما هي سجلاً تاريخيًا.
    //   2) تُحسب الكمية المتبقية فعلًا من الوحدات الناتجة (نفس معادلة
    //      أرصدة الدفعات: المرتبط + الخصم الظلّي للصادر غير المرتبط).
    //   3) تُخرج المتبقي فقط من الوحدات الناتجة (حركة OUT معاكسة)، ويُعاد
    //      ما يقابله من كمية إلى وحدة المصدر (حركة IN معاكسة).
    //   4) الكمية المستهلكة (بيع/توزيع/صرف/مرتجع...) لا تُعاد، وتبقى
    //      فواتيرها وحركاتها كما هي، وكذلك الجزء الذي لم يدخل الفرز أصلًا.
    //
    // مثال: 7 كجم → 17 حبة (400جم)، بيع 4 حبات ⇒ المتبقي 13 حبة =
    // 5200 جم تعود للمصدر، ورصيد المصدر يصبح 5400 جم لا 7000 جم.
    // =====================================================
    public function reverseSorting(string $documentNumber): array
    {
        return InventoryLockService::withLock(
            ['sorting:' . $documentNumber],
            fn () => $this->reverseSortingLocked($documentNumber)
        );
    }

    protected function reverseSortingLocked(string $documentNumber): array
    {
        return DB::transaction(function () use ($documentNumber) {

            // قفل الحركات الأصلية: يمنع تنفيذ عكسين متزامنين لنفس العملية
            $movements = InventoryMovement::with('details')
                ->where('document_number', $documentNumber)
                ->where('source_type', InventoryMovement::SOURCE_SORTING)
                ->orderBy('movement_id')
                ->lockForUpdate()
                ->get();

            if ($movements->count() < 2) {
                return [
                    'ok'      => false,
                    'code'    => 404,
                    'message' => 'لم يتم العثور على عملية فرز صالحة بهذا الرقم',
                ];
            }

            $reversalDoc = 'REV-' . $documentNumber;

            // قراءة قافلة: ترى ما تم تثبيته من معاملة سابقة بعد انتهاء قفلها
            $alreadyReversed = InventoryMovement::where('document_number', $reversalDoc)
                ->orderBy('movement_id')
                ->lockForUpdate()
                ->first();

            if ($alreadyReversed) {
                return [
                    'ok'      => false,
                    'code'    => 409,
                    'message' => 'تم عكس هذه العملية مسبقًا',
                ];
            }

            $outMovement = $movements->firstWhere('direction', InventoryMovement::DIRECTION_OUT);
            $inMovement  = $movements->firstWhere('direction', InventoryMovement::DIRECTION_IN);

            if (!$outMovement || !$inMovement) {
                return [
                    'ok'      => false,
                    'code'    => 422,
                    'message' => 'بيانات عملية الفرز غير مكتملة',
                ];
            }

            $outDetail = $outMovement->details->first();
            $inDetail  = $inMovement->details->first();

            if (!$outDetail || !$inDetail) {
                return [
                    'ok'      => false,
                    'code'    => 422,
                    'message' => 'تفاصيل عملية الفرز غير مكتملة',
                ];
            }

            $outputQty     = (float) $inDetail->quantity;   // الوحدات الناتجة أصلًا
            $usedSourceQty = (float) $outDetail->quantity;  // كمية المصدر المستخدمة فعلًا

            if ($outputQty <= 0 || $usedSourceQty <= 0) {
                return [
                    'ok'      => false,
                    'code'    => 422,
                    'message' => 'بيانات الفرز غير صالحة للعكس',
                ];
            }

            $outputSupplierId = $inDetail->supplier_account_id !== null
                ? (int) $inDetail->supplier_account_id
                : null;

            $this->lockStockRows([
                [
                    'item_id'             => (int) $inDetail->item_id,
                    'warehouse_id'        => (int) $inDetail->warehouse_id,
                    'unit_id'             => (int) $inDetail->unit_id,
                    'supplier_account_id' => $outputSupplierId,
                ],
                [
                    'item_id'             => (int) $outDetail->item_id,
                    'warehouse_id'        => (int) $outDetail->warehouse_id,
                    'unit_id'             => (int) $outDetail->unit_id,
                    'supplier_account_id' => $outDetail->supplier_account_id !== null
                        ? (int) $outDetail->supplier_account_id
                        : null,
                ],
            ]);

            // المتبقي الحقيقي من دفعة الوحدات الناتجة (بعد كل الصادر المرتبط
            // بها، وكل الصادر غير المرتبط في نفس المجموعة)
            $remainingMap = $this->batchRemainingMap(
                (int) $inDetail->item_id,
                (int) $inDetail->warehouse_id,
                (int) $inDetail->unit_id,
                $outputSupplierId,
                true
            );

            $availableOutput   = max(0.0, (float) ($remainingMap[(int) $inDetail->movement_detail_id] ?? 0.0));
            $reversibleOutput  = min($outputQty, $availableOutput);

            if ($reversibleOutput <= 0.000001) {
                return [
                    'ok'      => false,
                    'code'    => 422,
                    'message' => 'لا يوجد متبقٍ من الوحدات الناتجة لعكسها — استُهلكت بالكامل',
                ];
            }

            // نسبة التحويل المثبتة في الحركة الأصلية: كمية المصدر لكل وحدة ناتجة
            $sourcePerOutputUnit = $usedSourceQty / $outputQty;

            $sourceBack     = round($reversibleOutput * $sourcePerOutputUnit, 6);
            $consumedOutput = round($outputQty - $reversibleOutput, 6);

            $outputUnitCost = (float) $inDetail->unit_cost;
            $sourceUnitCost = (float) $outDetail->unit_cost;

            /* خصائص دفعة المصدر الأصلية (التكلفة والتسعير) تنتقل إلى الكمية
               العائدة، فتبقى مماثلة للدفعة التي خرجت منها دون تغيير الكمية
               أو الروابط التاريخية. عند غياب الدفعة الأصلية يبقى سلوك
               التكلفة السابق كما هو. */
            $sourceBatch = $outDetail->lot_source_detail_id !== null
                ? InventoryMovementDetail::find((int) $outDetail->lot_source_detail_id)
                : null;

            $returnedUnitCost = ($sourceBatch && (float) $sourceBatch->unit_cost > 0)
                ? (float) $sourceBatch->unit_cost
                : $sourceUnitCost;

            $reverseOutTotal = round($reversibleOutput * $outputUnitCost, 6);
            $reverseInTotal  = round($sourceBack * $returnedUnitCost, 6);

            // أرقام الحركتين المعاكسة من العداد الذرّي (بلا أقفال فجوة).
            $nextDisplayId = self::nextMovementNumber();

            // 1) إخراج المتبقي من الوحدات الناتجة (مرتبط بدفعة الناتج نفسها)
            $reverseOutMovement = InventoryMovement::create([
                'display_id'      => (string) $nextDisplayId,
                'movement_type'   => InventoryMovement::TYPE_SORTING_OUT,
                'direction'       => InventoryMovement::DIRECTION_OUT,
                'movement_date'   => now()->format('Y-m-d'),
                'document_number' => $reversalDoc,
                'warehouse_id'    => $inDetail->warehouse_id,
                'statement'       => "عكس فرز {$documentNumber} - إخراج المتبقي من الوحدات الناتجة ({$reversibleOutput})",
                'source_type'     => InventoryMovement::SOURCE_SORTING,
                'source_id'       => $outMovement->movement_id,
                'total'           => $reverseOutTotal,
            ]);

            InventoryMovementDetail::create([
                'movement_id'          => $reverseOutMovement->movement_id,
                'item_id'              => $inDetail->item_id,
                'type_id'              => $inDetail->type_id,
                'unit_id'              => $inDetail->unit_id,
                'code'                 => $inDetail->code,
                'warehouse_id'         => $inDetail->warehouse_id,
                'supplier_account_id'  => $inDetail->supplier_account_id,
                'lot_source_detail_id' => $inDetail->movement_detail_id,
                'quantity'             => $reversibleOutput,
                'unit_cost'            => $outputUnitCost,
                'total'                => $reverseOutTotal,
            ]);

            $reverseInDisplayId = self::nextMovementNumber();

            // 2) إرجاع ما يقابلها إلى وحدة المصدر (مرتبط بدفعة المصدر الأصلية)
            $reverseInMovement = InventoryMovement::create([
                'display_id'      => (string) $reverseInDisplayId,
                'movement_type'   => InventoryMovement::TYPE_SORTING_IN,
                'direction'       => InventoryMovement::DIRECTION_IN,
                'movement_date'   => now()->format('Y-m-d'),
                'document_number' => $reversalDoc,
                'warehouse_id'    => $outDetail->warehouse_id,
                'statement'       => "عكس فرز {$documentNumber} - إرجاع {$sourceBack} إلى وحدة المصدر",
                'source_type'     => InventoryMovement::SOURCE_SORTING,
                'source_id'       => $outMovement->movement_id,
                'total'           => $reverseInTotal,
            ]);

            InventoryMovementDetail::create([
                'movement_id'          => $reverseInMovement->movement_id,
                'item_id'              => $outDetail->item_id,
                'type_id'              => $outDetail->type_id,
                'unit_id'              => $outDetail->unit_id,
                'code'                 => $outDetail->code,
                'warehouse_id'         => $outDetail->warehouse_id,
                'supplier_account_id'  => $outDetail->supplier_account_id,
                'lot_source_detail_id' => $outDetail->lot_source_detail_id,
                'quantity'             => $sourceBack,
                'unit_cost'            => $returnedUnitCost,
                'sale_price'           => $sourceBatch?->sale_price !== null ? (float) $sourceBatch->sale_price : null,
                'min_price'            => $sourceBatch?->min_price !== null ? (float) $sourceBatch->min_price : null,
                'max_price'            => $sourceBatch?->max_price !== null ? (float) $sourceBatch->max_price : null,
                'total'                => $reverseInTotal,
            ]);

            return [
                'ok'      => true,
                'code'    => 201,
                'message' => 'تم عكس الفرز — أُخرج المتبقي من الناتج وأُعيد ما يقابله إلى المصدر، والحركات الأصلية محفوظة',
                'data'    => [
                    'reversal_document_number'   => $reversalDoc,
                    'out_movement_id'            => $reverseOutMovement->movement_id,
                    'in_movement_id'             => $reverseInMovement->movement_id,
                    'original_output_quantity'   => $outputQty,
                    'reversed_output_quantity'   => $reversibleOutput,
                    'consumed_output_quantity'   => $consumedOutput,
                    'returned_source_quantity'   => $sourceBack,
                ],
            ];
        });
    }

    public function applyMovement(InventoryMovement $movement): void { /* No-op */ }
    public function reverseMovement(InventoryMovement $movement): void { /* No-op */ }

    // =====================================================
    // أرقام حركات المخزون — عدّاد ذرّي مشترك
    // =====================================================
    /**
     * الرقم التالي (display_id) لحركة مخزنية — عبر DocumentNumbering
     * (صف عداد مع lockForUpdate داخل معاملة) بدل نمط قراءة آخر صف ثم
     * ((int) display_id + 1) الذي كان يسبب:
     *   1) تصادم Duplicate entry عندما يحمل آخر صف قيمة غير رقمية.
     *   2) Deadlock (خطأ 1213) عند التوازي بسبب أقفال الفجوة على آخر صف.
     *
     * العداد لا يتناقص ولا يعيد استخدام الأرقام المحذوفة (فلسفة F-17).
     */
    public static function nextMovementNumber(): int
    {
        return \App\Services\DocumentNumbering::allocateSynced('inventory_movements');
    }

    /**
     * رقم مستند الفرز التالي (SORT-000123) — عبر نفس العداد الذرّي
     * بدل قراءة آخر مستند SORT بلا قفل (نمط سباق كلاسيكي).
     */
    public function nextSortingDocumentNumber(): string
    {
        $next = \App\Services\DocumentNumbering::allocate('sorting_documents');

        return 'SORT-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }
}
