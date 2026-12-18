<?php

namespace Tests\Feature\Inventory;

use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Purchases\PurchaseInvoice;
use App\Models\Sales\SalesInvoice;
use App\Services\Inventory\InventoryService;
use App\Services\Purchases\PurchaseInvoiceService;
use App\Services\Sales\SalesInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * إعادة تصميم الفرز وعكس الفرز:
 *  - تحويل بين أي وحدتين (وزن ↔ عدّ) بمقدار وحدة يحدده المستخدم.
 *  - وحدات كاملة فقط عند الناتج العدّي، والفائض يبقى في المصدر.
 *  - عكس الفرز يُخرج المتبقي فقط من الناتج ويُعيد مقابله للمصدر،
 *    دون المساس بالكميات المستهلكة ودون حذف الحركات الأصلية.
 *
 * تعمل هذه الاختبارات على قاعدة الاختبار (qaat_system_test) فقط.
 */
class SortingRedesignTest extends TestCase
{
    use RefreshDatabase;

    protected int $currencyId;
    protected int $supplierAccountId;
    protected int $customerAccountId;
    protected int $warehouseId;
    protected int $itemId;
    protected int $kiloUnitId;
    protected int $gramUnitId;
    protected int $pieceUnitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->seedBaseData();
    }

    // =========================================================
    // البيانات الأساسية
    // =========================================================

    protected function seedBaseData(): void
    {
        $this->currencyId = DB::table('coins')->insertGetId([
            'coinsName'         => 'ريال يمني',
            'coinsCode'         => 'YER',
            'coinsExchangeRate' => 1,
            'coinsSystem'       => 1,
        ]);

        $this->supplierAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'مورد فرز',
            'accCode'    => 'S920',
            'isPostable' => 1,
        ]);

        $this->customerAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'عميل فرز',
            'accCode'    => 'C920',
            'isPostable' => 1,
        ]);

        DB::table('customers')->insert([
            'CustomersName2' => 'عميل فرز',
            'accountID'      => $this->customerAccountId,
        ]);

        $warehouseAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'حساب مخزن الفرز',
            'accCode'    => 'W920',
            'isPostable' => 1,
        ]);

        $this->warehouseId = DB::table('stocks')->insertGetId([
            'StockName' => 'مخزن الفرز',
            'accountID' => $warehouseAccountId,
        ]);

        foreach ([
            ['accCode' => '4100', 'accName' => 'المبيعات',             'nature' => 1, 'system_key' => 'sales_revenue'],
            ['accCode' => '5100', 'accName' => 'تكلفة البضاعة المباعة', 'nature' => 0, 'system_key' => 'cost_of_goods_sold'],
            ['accCode' => '4200', 'accName' => 'مردود المبيعات',        'nature' => 0, 'system_key' => 'sales_returns'],
        ] as $acc) {
            DB::table('characcount')->insert([
                'accCode'    => $acc['accCode'],
                'accName'    => $acc['accName'],
                'accLevel'   => 2,
                'nature'     => $acc['nature'],
                'isPostable' => 1,
                'is_system'  => 1,
                'system_key' => $acc['system_key'],
            ]);
        }

        $this->itemId = DB::table('items')->insertGetId([
            'itemName2' => 'قات الفرز',
            'is_active' => 1,
        ]);

        DB::table('type')->insert([
            'name'      => 'نوع الفرز',
            'is_active' => 1,
        ]);

        $this->kiloUnitId = DB::table('units')->insertGetId([
            'UnitName'          => 'كيلو',
            'conversion_factor' => 1000,
            'unit_type'         => 'weight',
            'is_active'         => 1,
        ]);

        $this->gramUnitId = DB::table('units')->insertGetId([
            'UnitName'          => 'جرام',
            'conversion_factor' => 1,
            'unit_type'         => 'weight',
            'is_active'         => 1,
        ]);

        $this->pieceUnitId = DB::table('units')->insertGetId([
            'UnitName'          => 'حبة',
            'conversion_factor' => 1,
            'unit_type'         => 'counting',
            'is_active'         => 1,
        ]);
    }

    // =========================================================
    // أدوات مساعدة
    // =========================================================

    private function plan(array $overrides = []): array
    {
        return app(InventoryService::class)->buildSortingPlan(array_merge([
            'item_id'              => $this->itemId,
            'warehouse_id'         => $this->warehouseId,
            'input_unit_id'        => $this->kiloUnitId,
            'output_unit_id'       => $this->pieceUnitId,
            'input_quantity'       => 7,
            'piece_weight'         => 400,
            'piece_weight_unit_id' => $this->gramUnitId,
        ], $overrides));
    }

    private function createPurchaseLot(float $quantity, float $price): int
    {
        $invoice = app(PurchaseInvoiceService::class)->create([
            'invoice_number' => 'SORT-P-' . uniqid(),
            'invoice_date'   => '2026-11-10',
            'account_id'     => $this->supplierAccountId,
            'payment_method' => PurchaseInvoice::PAYMENT_CREDIT,
            'coin_id'        => $this->currencyId,
            'warehouse_id'   => $this->warehouseId,
            'exchange_rate'  => 1,
            'details'        => [[
                'item_id'  => $this->itemId,
                'unit_id'  => $this->kiloUnitId,
                'quantity' => $quantity,
                'price'    => $price,
                'discount' => 0,
            ]],
        ]);

        return (int) DB::table('inventory_movement_details')
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movements.source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
            ->where('inventory_movements.source_id', $invoice->purchase_invoice_id)
            ->value('inventory_movement_details.movement_detail_id');
    }

    private function sortKiloToPieces(int $lotId, float $kiloQty, float $pieceGrams = 400): array
    {
        return app(InventoryService::class)->sortInventory([
            'item_id'              => $this->itemId,
            'type_id'              => null,
            'warehouse_id'         => $this->warehouseId,
            'input_unit_id'        => $this->kiloUnitId,
            'output_unit_id'       => $this->pieceUnitId,
            'input_quantity'       => $kiloQty,
            'piece_weight'         => $pieceGrams,
            'piece_weight_unit_id' => $this->gramUnitId,
            'supplier_account_id'  => $this->supplierAccountId,
            'batch_id'             => $lotId,
            'movement_date'        => '2026-11-24',
        ]);
    }

    private function sellPieces(float $quantity, float $price = 150): SalesInvoice
    {
        return app(SalesInvoiceService::class)->create([
            'invoice_date'   => '2026-11-25',
            'account_id'     => $this->customerAccountId,
            'coin_id'        => $this->currencyId,
            'exchange_rate'  => 1,
            'payment_method' => SalesInvoice::PAYMENT_CREDIT,
            'details'        => [[
                'item_id'             => $this->itemId,
                'unit_id'             => $this->pieceUnitId,
                'warehouse_id'        => $this->warehouseId,
                'supplier_account_id' => $this->supplierAccountId,
                'quantity'            => $quantity,
                'price'               => $price,
                'discount'            => 0,
            ]],
        ]);
    }

    private function available(int $unitId): float
    {
        return app(InventoryService::class)->availableQuantity($this->itemId, $this->warehouseId, $unitId);
    }

    private function sortingMovements(string $documentNumber)
    {
        return InventoryMovement::with('details')
            ->where('document_number', $documentNumber)
            ->orderBy('movement_id')
            ->get();
    }

    // =========================================================
    // 1) حسابات الخطة — كل الاتجاهات
    // =========================================================

    public function test_kilo_to_pieces_produces_whole_pieces_and_keeps_remainder(): void
    {
        $plan = $this->plan();

        $this->assertEqualsWithDelta(17, $plan['output_quantity'], 1e-9);
        $this->assertEqualsWithDelta(6.8, $plan['used_source_quantity'], 1e-9);
        $this->assertEqualsWithDelta(0.2, $plan['remaining_source_quantity'], 1e-9);
        $this->assertEqualsWithDelta(200, $plan['remaining_grams'], 1e-6);
        $this->assertTrue($plan['output_is_discrete']);
    }

    public function test_pieces_to_grams_returns_total_weight(): void
    {
        $plan = $this->plan([
            'input_unit_id'  => $this->pieceUnitId,
            'output_unit_id' => $this->gramUnitId,
            'input_quantity' => 10,
            'piece_weight'   => 500,
        ]);

        $this->assertEqualsWithDelta(5000, $plan['output_quantity'], 1e-6);
        $this->assertEqualsWithDelta(10, $plan['used_source_quantity'], 1e-9);
        $this->assertEqualsWithDelta(0, $plan['remaining_source_quantity'], 1e-9);
        $this->assertFalse($plan['output_is_discrete']);
    }

    public function test_pieces_to_kilo_returns_total_weight_in_kilo(): void
    {
        $plan = $this->plan([
            'input_unit_id'  => $this->pieceUnitId,
            'output_unit_id' => $this->kiloUnitId,
            'input_quantity' => 10,
            'piece_weight'   => 500,
        ]);

        $this->assertEqualsWithDelta(5, $plan['output_quantity'], 1e-9);
        $this->assertEqualsWithDelta(10, $plan['used_source_quantity'], 1e-9);
    }

    public function test_grams_to_pieces_produces_whole_pieces_and_keeps_grams(): void
    {
        $plan = $this->plan([
            'input_unit_id'  => $this->gramUnitId,
            'output_unit_id' => $this->pieceUnitId,
            'input_quantity' => 7000,
        ]);

        $this->assertEqualsWithDelta(17, $plan['output_quantity'], 1e-9);
        $this->assertEqualsWithDelta(6800, $plan['used_source_quantity'], 1e-6);
        $this->assertEqualsWithDelta(200, $plan['remaining_source_quantity'], 1e-6);
        $this->assertEqualsWithDelta(200, $plan['remaining_grams'], 1e-6);
    }

    public function test_kilo_to_grams_needs_no_piece_weight(): void
    {
        $plan = $this->plan([
            'output_unit_id'       => $this->gramUnitId,
            'input_quantity'       => 7,
            'piece_weight'         => null,
            'piece_weight_unit_id' => null,
        ]);

        $this->assertEqualsWithDelta(7000, $plan['output_quantity'], 1e-6);
        $this->assertEqualsWithDelta(7, $plan['used_source_quantity'], 1e-9);
        $this->assertEqualsWithDelta(0, $plan['remaining_source_quantity'], 1e-9);
    }

    public function test_400_grams_and_04_kilo_piece_weights_are_equivalent(): void
    {
        $inGrams = $this->plan(['piece_weight' => 400, 'piece_weight_unit_id' => $this->gramUnitId]);
        $inKilo  = $this->plan(['piece_weight' => 0.4, 'piece_weight_unit_id' => $this->kiloUnitId]);

        $this->assertEqualsWithDelta($inGrams['output_quantity'], $inKilo['output_quantity'], 1e-9);
        $this->assertEqualsWithDelta($inGrams['used_source_quantity'], $inKilo['used_source_quantity'], 1e-9);
        $this->assertEqualsWithDelta($inGrams['remaining_grams'], $inKilo['remaining_grams'], 1e-6);
        $this->assertEqualsWithDelta(400, $inGrams['output_grams_per_unit'], 1e-9);
    }

    public function test_partial_output_units_are_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->plan(['output_quantity' => 17.5]);
    }

    public function test_quantity_smaller_than_one_output_unit_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->plan(['input_quantity' => 0.3]);
    }

    public function test_unclassified_units_are_rejected(): void
    {
        $unclassifiedId = DB::table('units')->insertGetId([
            'UnitName'          => 'غير مصنفة',
            'conversion_factor' => 1,
            'unit_type'         => 'unclassified',
            'is_active'         => 1,
        ]);

        $this->expectException(ValidationException::class);

        $this->plan(['output_unit_id' => $unclassifiedId]);
    }

    // =========================================================
    // 2) الفرز المخزني — لا كمية مفقودة
    // =========================================================

    public function test_sorting_moves_only_used_quantity_and_keeps_remainder_in_source(): void
    {
        $lotId = $this->createPurchaseLot(7, 100);

        $result = $this->sortKiloToPieces($lotId, 7);

        $this->assertEqualsWithDelta(17, $result['output_quantity'], 1e-9);
        $this->assertEqualsWithDelta(6.8, $result['used_source_quantity'], 1e-9);
        $this->assertEqualsWithDelta(0.2, $result['remaining_source_quantity'], 1e-9);

        // المصدر: 7 − 6.8 = 0.2 كجم فقط خرجت من الفرز
        $this->assertEqualsWithDelta(0.2, $this->available($this->kiloUnitId), 1e-6);
        $this->assertEqualsWithDelta(17, $this->available($this->pieceUnitId), 1e-9);

        // التكلفة محفوظة: 6.8 × 100 = 680، وتكلفة الحبة 40
        $this->assertEqualsWithDelta(680, (float) $result['input_value'], 1e-6);
        $this->assertEqualsWithDelta(40, (float) $result['output_unit_cost'], 1e-6);
    }

    public function test_sorting_more_than_available_batch_is_rejected(): void
    {
        $lotId = $this->createPurchaseLot(7, 100);

        $this->expectException(ValidationException::class);

        $this->sortKiloToPieces($lotId, 10);
    }

    // =========================================================
    // 3) عكس الفرز بعد بيع جزء من الناتج
    // =========================================================

    public function test_reverse_after_partial_sale_returns_only_unconsumed_quantity(): void
    {
        $lotId = $this->createPurchaseLot(7, 100);
        $sort  = $this->sortKiloToPieces($lotId, 7);

        // بيع 4 حبات
        $sale = $this->sellPieces(4);
        $this->assertEqualsWithDelta(13, $this->available($this->pieceUnitId), 1e-9);

        $reversal = app(InventoryService::class)->reverseSorting($sort['document_number']);

        $this->assertTrue($reversal['ok'], $reversal['message'] ?? '');
        $this->assertEqualsWithDelta(13, $reversal['data']['reversed_output_quantity'], 1e-9);
        $this->assertEqualsWithDelta(4, $reversal['data']['consumed_output_quantity'], 1e-9);
        $this->assertEqualsWithDelta(5.2, $reversal['data']['returned_source_quantity'], 1e-6);

        // الناتج صفر، والمصدر 7 − 6.8 + 5.2 = 5.4 كجم (لا 7 ولا 0.2 فقط)
        $this->assertEqualsWithDelta(0, $this->available($this->pieceUnitId), 1e-9);
        $this->assertEqualsWithDelta(5.4, $this->available($this->kiloUnitId), 1e-6);

        // فاتورة البيع وحركتها سليمة كما هي
        $saleRows = InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_INVOICE)
            ->where('im.source_id', $sale->sales_invoice_id)
            ->select('inventory_movement_details.*')
            ->get();

        $this->assertCount(1, $saleRows);
        $this->assertEqualsWithDelta(4, (float) $saleRows->sum('quantity'), 1e-9);
    }

    public function test_reverse_keeps_original_movements_and_links_source_lot(): void
    {
        $lotId = $this->createPurchaseLot(7, 100);
        $sort  = $this->sortKiloToPieces($lotId, 7);
        $doc   = $sort['document_number'];

        $originalBefore = $this->sortingMovements($doc);
        $this->assertCount(2, $originalBefore);

        $reversal = app(InventoryService::class)->reverseSorting($doc);
        $this->assertTrue($reversal['ok']);

        // الحركات الأصلية محفوظة (لا حذف)
        $originalAfter = $this->sortingMovements($doc);
        $this->assertCount(2, $originalAfter);
        $this->assertEquals(
            $originalBefore->pluck('movement_id')->all(),
            $originalAfter->pluck('movement_id')->all()
        );

        // حركات العكس
        $reversalMovements = $this->sortingMovements('REV-' . $doc);
        $this->assertCount(2, $reversalMovements);

        $revOut = $reversalMovements->firstWhere('direction', InventoryMovement::DIRECTION_OUT);
        $revIn  = $reversalMovements->firstWhere('direction', InventoryMovement::DIRECTION_IN);

        $this->assertNotNull($revOut);
        $this->assertNotNull($revIn);

        // المرتجع يعود لدفعة الشراء الأصلية
        $this->assertEquals((int) $lotId, (int) $revIn->details->first()->lot_source_detail_id);

        // وتكلفة الإرجاع هي تكلفة المصدر نفسها (لا تكلفة مختلقة)
        $this->assertEqualsWithDelta(100, (float) $revIn->details->first()->unit_cost, 1e-6);
        $this->assertEqualsWithDelta(
            (float) $revOut->details->first()->total,
            (float) $revIn->details->first()->total,
            0.0001
        );
    }

    public function test_double_reversal_is_prevented(): void
    {
        $lotId = $this->createPurchaseLot(7, 100);
        $sort  = $this->sortKiloToPieces($lotId, 7);
        $doc   = $sort['document_number'];

        $first = app(InventoryService::class)->reverseSorting($doc);
        $this->assertTrue($first['ok']);

        $kiloAfterFirst  = $this->available($this->kiloUnitId);
        $piecesAfterFirst = $this->available($this->pieceUnitId);

        $second = app(InventoryService::class)->reverseSorting($doc);

        $this->assertFalse($second['ok']);
        $this->assertSame(409, $second['code']);

        // لا حركات إضافية ولا تغيّر في الأرصدة
        $this->assertEqualsWithDelta($kiloAfterFirst, $this->available($this->kiloUnitId), 1e-6);
        $this->assertEqualsWithDelta($piecesAfterFirst, $this->available($this->pieceUnitId), 1e-9);
        $this->assertCount(2, $this->sortingMovements('REV-' . $doc));
    }

    public function test_reverse_is_rejected_when_all_output_was_consumed(): void
    {
        $lotId = $this->createPurchaseLot(7, 100);
        $sort  = $this->sortKiloToPieces($lotId, 7);

        $this->sellPieces(17);
        $this->assertEqualsWithDelta(0, $this->available($this->pieceUnitId), 1e-9);

        $reversal = app(InventoryService::class)->reverseSorting($sort['document_number']);

        $this->assertFalse($reversal['ok']);
        $this->assertSame(422, $reversal['code']);

        // المصدر لم يتغيّر: 0.2 كجم فقط
        $this->assertEqualsWithDelta(0.2, $this->available($this->kiloUnitId), 1e-6);
        $this->assertCount(0, $this->sortingMovements('REV-' . $sort['document_number']));
    }

    public function test_reverse_twice_in_sequence_never_doubles_stock(): void
    {
        $lotId = $this->createPurchaseLot(7, 100);
        $sort  = $this->sortKiloToPieces($lotId, 7);

        app(InventoryService::class)->reverseSorting($sort['document_number']);
        app(InventoryService::class)->reverseSorting($sort['document_number']);

        /* لم يحدث بيع في هذا السيناريو: عكس الفرز يعيد كل الوحدات الناتجة
           (17 حبة = 6.8 كجم) إلى المصدر، فيعود الرصيد 7 كجم كما كان قبل
           الفرز — ولا يتضاعف عند تكرار العكس. */
        $totalGrams = $this->available($this->kiloUnitId) * 1000 + $this->available($this->gramUnitId);

        $this->assertEqualsWithDelta(7.0, $this->available($this->kiloUnitId), 1e-6);
        $this->assertEqualsWithDelta(0, $this->available($this->pieceUnitId), 1e-9);
        $this->assertEqualsWithDelta(7000, $totalGrams, 1e-6);
    }

    public function test_reverse_of_missing_document_returns_not_found(): void
    {
        $result = app(InventoryService::class)->reverseSorting('SORT-999999');

        $this->assertFalse($result['ok']);
        $this->assertSame(404, $result['code']);
    }

    // =========================================================
    // 4) سيناريوهات إضافية (الطلب 25): فرز كامل، تكرار الفرز،
    //    مستويات متعددة، والفرز من دفعة مفرزة
    // =========================================================

    public function test_full_sort_leaves_zero_in_source_and_produces_expected_output(): void
    {
        $lotId = $this->createPurchaseLot(4, 100);

        // 4 كجم × 1000 / 400 = 10 حبات كاملة، بلا كسر متبقٍ
        $result = $this->sortKiloToPieces($lotId, 4);

        $this->assertEqualsWithDelta(10, $result['output_quantity'], 1e-9);
        $this->assertEqualsWithDelta(4.0, $result['used_source_quantity'], 1e-9);
        $this->assertEqualsWithDelta(0.0, $result['remaining_source_quantity'], 1e-9);
        $this->assertEqualsWithDelta(0.0, $this->available($this->kiloUnitId), 1e-6);
        $this->assertEqualsWithDelta(10, $this->available($this->pieceUnitId), 1e-9);
    }

    public function test_repeated_sorting_from_same_batch_accumulates_output_and_reduces_source(): void
    {
        $lotId = $this->createPurchaseLot(7, 100);

        $first  = $this->sortKiloToPieces($lotId, 2);   // 5 حبات
        $second = $this->sortKiloToPieces($lotId, 2);   // 5 حبات أخرى

        $this->assertEqualsWithDelta(5, $first['output_quantity'], 1e-9);
        $this->assertEqualsWithDelta(5, $second['output_quantity'], 1e-9);
        $this->assertEqualsWithDelta(10, $this->available($this->pieceUnitId), 1e-9);
        $this->assertEqualsWithDelta(3.0, $this->available($this->kiloUnitId), 1e-6);
        $this->assertNotSame($first['document_number'], $second['document_number']);
    }

    public function test_sorting_from_an_output_batch_supports_multiple_levels(): void
    {
        $lotId = $this->createPurchaseLot(7, 100);
        $sort  = $this->sortKiloToPieces($lotId, 7);

        // دفعة الناتج (حبات) من عملية الفرز الأولى
        $outputDetailId = (int) DB::table('inventory_movement_details')
            ->where('movement_id', $sort['in_movement_id'])
            ->value('movement_detail_id');

        // فرز 5 حبات (كل حبة 400 جرام) إلى جرامات: 2000 جرام
        $second = app(InventoryService::class)->sortInventory([
            'item_id'              => $this->itemId,
            'type_id'              => null,
            'warehouse_id'         => $this->warehouseId,
            'input_unit_id'        => $this->pieceUnitId,
            'output_unit_id'       => $this->gramUnitId,
            'input_quantity'       => 5,
            'piece_weight'         => 400,
            'piece_weight_unit_id' => $this->gramUnitId,
            'supplier_account_id'  => $this->supplierAccountId,
            'batch_id'             => $outputDetailId,
            'movement_date'        => '2026-11-26',
        ]);

        $this->assertEqualsWithDelta(2000, $second['output_quantity'], 1e-6);
        $this->assertEqualsWithDelta(12, $this->available($this->pieceUnitId), 1e-9);
        $this->assertEqualsWithDelta(2000, $this->available($this->gramUnitId), 1e-6);
        // الكيلو المتبقي من الفرز الأول يبقى كما هو (0.2 كجم)
        $this->assertEqualsWithDelta(0.2, $this->available($this->kiloUnitId), 1e-6);
    }
}
