<?php

namespace Tests\Feature\P1;

use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Purchases\PurchaseInvoice;
use App\Models\Sales\SalesInvoice;
use App\Services\Inventory\InventoryService;
use App\Services\Purchases\PurchaseInvoiceService;
use App\Services\Purchases\PurchaseReturnService;
use App\Services\Sales\SalesInvoiceService;
use App\Services\Sales\SalesReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * مراجعة استكمال تتبّع الدفعات (بدون أي تغيير محاسبي أو تاريخي):
 *  1. سلوك مرتجع البيع الحالي بعد بيع ممتد على عدة دفعات.
 *  2. ثوابت تخصيص FIFO عند وجود خروج تاريخي غير مرتبط بدفعة.
 *  3. صحة بيانات شاشة أرصدة الدفعات (شراء / بيع / مرتجع / توزيع / متبقٍ).
 *
 * الاختبارات تقرأ وتنشئ بيانات اختبارية فقط على قاعدة الاختبار، ولا تعدّل
 * أي منطق محاسبي أو سجلاً تاريخياً.
 */
class BatchTrackingReviewTest extends TestCase
{
    use RefreshDatabase;

    protected int $currencyId;
    protected int $supplierAccountId;
    protected int $customerAccountId;
    protected int $customerId;
    protected int $warehouseId;
    protected int $itemId;
    protected int $typeId;
    protected int $unitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->seedBaseData();
    }

    protected function seedBaseData(): void
    {
        $this->currencyId = DB::table('coins')->insertGetId([
            'coinsName'         => 'ريال يمني',
            'coinsCode'         => 'YER',
            'coinsExchangeRate' => 1,
            'coinsSystem'       => 1,
        ]);

        $this->supplierAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'مورد دفعات',
            'accCode'    => 'S910',
            'isPostable' => 1,
        ]);

        $this->customerAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'عميل دفعات',
            'accCode'    => 'C910',
            'isPostable' => 1,
        ]);

        $this->customerId = DB::table('customers')->insertGetId([
            'CustomersName2' => 'عميل دفعات',
            'accountID'      => $this->customerAccountId,
        ]);

        $warehouseAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'حساب مخزن الدفعات',
            'accCode'    => 'W910',
            'isPostable' => 1,
        ]);

        $this->warehouseId = DB::table('stocks')->insertGetId([
            'StockName' => 'مخزن الدفعات',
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
            'itemName2' => 'قات الدفعات',
            'is_active' => 1,
        ]);

        $this->typeId = DB::table('type')->insertGetId([
            'name'      => 'نوع الدفعات',
            'is_active' => 1,
        ]);

        $this->unitId = DB::table('units')->insertGetId([
            'UnitName'          => 'كيلو',
            'conversion_factor' => 1000,
            'unit_type'         => 'weight',
            'is_active'         => 1,
        ]);
    }

    // =========================================================
    // 1) مرتجع البيع بعد بيع ممتد على عدة دفعات — الوضع الحالي
    // =========================================================

    public function test_full_return_from_multi_lot_sale_is_split_over_original_lots(): void
    {
        $lotOne = $this->createPurchaseLot('RETA-1', 10, 100);
        $lotTwo = $this->createPurchaseLot('RETA-2', 5, 120);

        $invoice = $this->createDirectSale(12, 150);
        $invoiceDetailId = (int) $invoice->details()->value('sales_invoice_detail_id');

        $saleRows = $this->saleMovementRows($invoice->sales_invoice_id);
        $this->assertEqualsWithDelta(12.0, $saleRows->sum('quantity'), 0.000001);
        $this->assertEquals(
            [$lotOne, $lotTwo],
            $saleRows->pluck('lot_source_detail_id')->map(fn ($v) => (int) $v)->sort()->values()->all()
        );

        $salesReturn = app(SalesReturnService::class)->create([
            'return_date'               => '2026-11-22',
            'original_sales_invoice_id' => $invoice->sales_invoice_id,
            'account_id'                => $this->customerAccountId,
            'coin_id'                   => $this->currencyId,
            'warehouse_id'              => $this->warehouseId,
            'exchange_rate'             => 1,
            'payment_method'            => 1,
            'details'                   => [[
                'sales_invoice_detail_id' => $invoiceDetailId,
                'quantity'                => 12,
                'price'                   => 150,
            ]],
        ]);

        $returnRows = InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_RETURN)
            ->where('im.source_id', $salesReturn->sales_return_id)
            ->select('inventory_movement_details.*')
            ->get();

        // صف مرتجع لكل صف بيع أصلي: 10 للدفعة الأولى و2 للثانية
        $this->assertCount(2, $returnRows);

        $returnedBySaleRow = $returnRows
            ->groupBy(fn ($row) => (int) $row->lot_source_detail_id)
            ->map(fn ($group) => (float) $group->sum('quantity'))
            ->all();

        $expectedBySaleRow = $saleRows
            ->mapWithKeys(fn ($row) => [(int) $row->movement_detail_id => (float) $row->quantity])
            ->all();

        $this->assertEquals($expectedBySaleRow, $returnedBySaleRow);

        // الأثر المخزني سليم: الكمية عادت كاملة
        $this->assertEqualsWithDelta(
            15.0,
            app(InventoryService::class)->availableQuantity($this->itemId, $this->warehouseId, $this->unitId),
            0.0001
        );
    }

    public function test_partial_and_repeated_returns_keep_per_lot_quantities(): void
    {
        $this->createPurchaseLot('RP-1', 10, 100);
        $this->createPurchaseLot('RP-2', 5, 120);

        $invoice = $this->createDirectSale(12, 150);
        $invoiceDetailId = (int) $invoice->details()->value('sales_invoice_detail_id');

        // مرتجع جزئي 4 ← من صف البيع الأول (10)
        $first = $this->createReturn($invoice, $invoiceDetailId, 4);
        $this->assertSame([4.0], $this->returnQuantitiesBySaleRow($first));

        // مرتجع متكرر 6 ← يكمّل صف البيع الأول (4 + 6 = 10)
        $second = $this->createReturn($invoice, $invoiceDetailId, 6);
        $this->assertSame([6.0], $this->returnQuantitiesBySaleRow($second));

        // مرتجع ثالث 2 ← الأول مستنفد بالكامل، فينتقل للصف الثاني (2)
        $third = $this->createReturn($invoice, $invoiceDetailId, 2);
        $this->assertSame([2.0], $this->returnQuantitiesBySaleRow($third));

        // الرصيد عاد كاملاً بعد إرجاع 12
        $this->assertEqualsWithDelta(
            15.0,
            app(InventoryService::class)->availableQuantity($this->itemId, $this->warehouseId, $this->unitId),
            0.0001
        );

        // منع تجاوز الكمية المباعة من سطر الفاتورة
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->createReturn($invoice, $invoiceDetailId, 1);
    }

    // =========================================================
    // 2) خروج تاريخي غير مرتبط بدفعة — ثوابت التخصيص
    // =========================================================

    public function test_legacy_unlinked_outflow_keeps_allocation_within_limits(): void
    {
        $lotOne = $this->createPurchaseLot('LEG-1', 10, 100);
        $lotTwo = $this->createPurchaseLot('LEG-2', 5, 120);

        // محاكاة صرف بيع تاريخي (قبل ربط الدفعات): 12 وحدة بلا lot_source.
        $legacy = InventoryMovement::create([
            'display_id'    => '99',
            'movement_type' => InventoryMovement::TYPE_SALE,
            'direction'     => InventoryMovement::DIRECTION_OUT,
            'movement_date' => '2026-11-15',
            'warehouse_id'  => $this->warehouseId,
            'statement'     => 'بيع تاريخي بلا ربط دفعة (محاكاة)',
            'total'         => 0,
        ]);

        InventoryMovementDetail::create([
            'movement_id'         => $legacy->movement_id,
            'item_id'             => $this->itemId,
            'unit_id'             => $this->unitId,
            'warehouse_id'        => $this->warehouseId,
            'supplier_account_id' => $this->supplierAccountId,
            'lot_source_detail_id' => null,
            'quantity'            => 12,
            'unit_cost'           => 100,
            'total'               => 1200,
        ]);

        // المتاح الفعلي = 15 − 12 = 3، والبيع الجديد 3 يجب ألا يتجاوز المتاح
        $invoice = $this->createDirectSale(3, 150);

        $rows = $this->saleMovementRows($invoice->sales_invoice_id);

        $this->assertEqualsWithDelta(3.0, (float) $rows->sum('quantity'), 0.000001);

        // كل تخصيص لا يتجاوز كمية الدفعة الكلية (لا مصدر مخترع ولا كمية سلبية)
        $lotQuantities = [
            $lotOne => 10.0,
            $lotTwo => 5.0,
        ];

        foreach ($rows as $row) {
            $lotId = (int) $row->lot_source_detail_id;
            $this->assertArrayHasKey($lotId, $lotQuantities);
            $this->assertLessThanOrEqual($lotQuantities[$lotId], (float) $row->quantity);
        }

        // الخصم الظلّي: الـ12 التاريخية استنفدت الدفعة الأولى، فالبيع الجديد
        // يجب أن يُنسب للدفعة الثانية — بلا إنشاء أي رابط تاريخي.
        $this->assertSame(
            [$lotTwo],
            $rows->pluck('lot_source_detail_id')->map(fn ($v) => (int) $v)->values()->all()
        );

        $this->assertEqualsWithDelta(
            0.0,
            app(InventoryService::class)->availableQuantity($this->itemId, $this->warehouseId, $this->unitId),
            0.0001
        );
    }

    // =========================================================
    // 3) شاشة أرصدة الدفعات — شراء / بيع / مرتجع / توزيع / متبقٍ
    // =========================================================

    public function test_stock_balances_screen_shows_purchase_and_return_lots_correctly(): void
    {
        $lotOne = $this->createPurchaseLot('SCR-1', 10, 100);
        $lotTwo = $this->createPurchaseLot('SCR-2', 5, 120);

        // بيع مباشر 7 (من الدفعة الأولى FIFO)
        $invoice = $this->createDirectSale(7, 150);
        $invoiceDetailId = (int) $invoice->details()->value('sales_invoice_detail_id');

        // توزيع 2 من نفس دفعة الشراء الأولى
        $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-11-21',
            'details'           => [[
                'movement_detail_id' => $lotOne,
                'customer_id'        => $this->customerId,
                'type_id'            => $this->typeId,
                'unit_id'            => $this->unitId,
                'quantity'           => 2,
                'sale_price'         => 140,
            ]],
        ])->assertOk()->assertJsonPath('success', true);

        // مرتجع بيع 2 من الفاتورة (يدخل دفعة مرتجع مستقلة)
        app(SalesReturnService::class)->create([
            'return_date'               => '2026-11-22',
            'original_sales_invoice_id' => $invoice->sales_invoice_id,
            'account_id'                => $this->customerAccountId,
            'coin_id'                   => $this->currencyId,
            'warehouse_id'              => $this->warehouseId,
            'exchange_rate'             => 1,
            'payment_method'            => 1,
            'details'                   => [[
                'sales_invoice_detail_id' => $invoiceDetailId,
                'quantity'                => 2,
                'price'                   => 150,
            ]],
        ]);

        $engine = app(InventoryService::class)->availableQuantity(
            $this->itemId,
            $this->warehouseId,
            $this->unitId
        );

        /* التوزيع حجز فقط (قرار معتمد): لا يخصم من الرصيد الفعلي.
           15 داخل − 7 بيع + 2 مرتجع = 10 */
        $this->assertEqualsWithDelta(10.0, $engine, 0.0001);

        $response = $this->getJson('/operation/movements/helpers/stock-balances')->assertOk();
        $rows = collect($response->json('data'));

        $this->assertTrue($rows->isNotEmpty());

        // لا كميات سالبة ولا صفوف بلا كمية
        foreach ($rows as $row) {
            $this->assertGreaterThan(0, (float) $row['quantity'], 'صف رصيد بكمية غير موجبة');
        }

        // دفعة الشراء الأولى: 10 − 7 بيع = 3 (الحجز 2 لا يخصم الرصيد)
        $firstRow = $rows->firstWhere('batch_id', $lotOne);
        $this->assertNotNull($firstRow, 'دفعة الشراء الأولى ظاهرة بمعرّفها');
        $this->assertEqualsWithDelta(3.0, (float) $firstRow['quantity'], 0.0001);

        // دفعة الشراء الثانية كاملة = 5 (لم تُمس)
        $secondRow = $rows->firstWhere('batch_id', $lotTwo);
        $this->assertNotNull($secondRow, 'دفعة الشراء الثانية ظاهرة بمعرّفها');
        $this->assertEqualsWithDelta(5.0, (float) $secondRow['quantity'], 0.0001);

        // دفعة مرتجع البيع مستقلة: كمية 2، ولم تُدمج مع دفعات الشراء
        $returnRow = $rows->first(fn ($row) => abs((float) $row['quantity'] - 2.0) < 0.0001
            && (int) ($row['batch_id'] ?? 0) !== $lotOne
            && (int) ($row['batch_id'] ?? 0) !== $lotTwo);

        $this->assertNotNull($returnRow, 'دفعة مرتجع البيع ظاهرة كدفعة مستقلة');
        $this->assertNotSame(null, $returnRow['batch_id']);

        // إجمالي الشاشة = رصيد المحرك (لا خلط ولا تكرار)
        $screenTotal = (float) $rows->sum(fn ($row) => (float) $row['quantity']);
        $this->assertEqualsWithDelta($engine, $screenTotal, 0.0001);
    }

    public function test_invoice_filtered_balances_match_general_view(): void
    {
        $lotOne = $this->createPurchaseLot('FLT-1', 10, 100);
        $lotTwo = $this->createPurchaseLot('FLT-2', 5, 120);

        $purchaseInvoiceId = (int) DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->where('imd.movement_detail_id', $lotOne)
            ->value('im.source_id');

        $this->createDirectSale(7, 150);

        $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-11-21',
            'details'           => [[
                'movement_detail_id' => $lotOne,
                'customer_id'        => $this->customerId,
                'type_id'            => $this->typeId,
                'unit_id'            => $this->unitId,
                'quantity'           => 2,
                'sale_price'         => 140,
            ]],
        ])->assertOk();

        $general = collect($this->getJson('/operation/movements/helpers/stock-balances')->json('data'));
        $filtered = collect($this->getJson('/operation/movements/helpers/stock-balances?purchase_invoice_id=' . $purchaseInvoiceId)->json('data'));

        $generalLotOne = $general->firstWhere('batch_id', $lotOne);
        $filteredLotOne = $filtered->firstWhere('batch_id', $lotOne);

        $this->assertNotNull($generalLotOne);
        $this->assertNotNull($filteredLotOne);

        // 10 − 7 بيع = 3 في العرضين (الحجز لا يخصم الرصيد الفعلي)
        $this->assertEqualsWithDelta(3.0, (float) $generalLotOne['quantity'], 0.0001);
        $this->assertEqualsWithDelta(3.0, (float) $filteredLotOne['quantity'], 0.0001);

        // الفلتر يقتصر على دفعات الفاتورة المختارة فقط
        $this->assertCount(1, $filtered);
        $this->assertNull($filtered->firstWhere('batch_id', $lotTwo));

        // مجموع العرض الكلي يطابق رصيد المحرك
        $engine = app(InventoryService::class)->availableQuantity($this->itemId, $this->warehouseId, $this->unitId);
        $this->assertEqualsWithDelta($engine, (float) $general->sum(fn ($r) => (float) $r['quantity']), 0.0001);
    }

    public function test_purchase_and_sale_return_lots_do_not_merge_when_prices_match(): void
    {
        $lotOne = $this->createPurchaseLot('MRG-1', 10, 100);
        $lotTwo = $this->createPurchaseLot('MRG-2', 5, 120);

        // توحيد تكلفة وسعر الدفعة الثانية مع ما ستحمله دفعة المرتجع
        DB::table('inventory_movement_details')
            ->where('movement_detail_id', $lotTwo)
            ->update(['sale_price' => 150]);

        $invoice = $this->createDirectSale(7, 150);
        $invoiceDetailId = (int) $invoice->details()->value('sales_invoice_detail_id');
        $this->createReturn($invoice, $invoiceDetailId, 2);

        $rows = collect($this->getJson('/operation/movements/helpers/stock-balances')->json('data'));

        $lotTwoRow = $rows->firstWhere('batch_id', $lotTwo);
        $this->assertNotNull($lotTwoRow, 'دفعة الشراء الثانية حاضرة بمعرّفها');
        $this->assertEqualsWithDelta(5.0, (float) $lotTwoRow['quantity'], 0.0001);

        // لا صف مدمج (batch_id = null) بين دفعة الشراء ودفعة المرتجع
        $this->assertNull($rows->first(fn ($r) => $r['batch_id'] === null), 'لا دمج بين دفعة شراء ودفعة مرتجع');

        $returnRow = $rows->first(fn ($r) => $r['batch_id'] !== null
            && (int) $r['batch_id'] !== $lotOne
            && (int) $r['batch_id'] !== $lotTwo);

        $this->assertNotNull($returnRow, 'دفعة مرتجع البيع مستقلة بمعرّفها');
        $this->assertEqualsWithDelta(2.0, (float) $returnRow['quantity'], 0.0001);

        $engine = app(InventoryService::class)->availableQuantity($this->itemId, $this->warehouseId, $this->unitId);
        $this->assertEqualsWithDelta($engine, (float) $rows->sum(fn ($r) => (float) $r['quantity']), 0.0001);
    }

    // =========================================================
    // 4) دقة تتبّع سطور الفاتورة المتطابقة / مختلفة السعر
    // =========================================================

    public function test_identical_sale_lines_keep_their_own_trace(): void
    {
        $this->createPurchaseLot('DUP-A', 20, 100);

        $invoice = $this->createMultiLineSale([
            ['quantity' => 5, 'price' => 150, 'code' => 'DUP'],
            ['quantity' => 5, 'price' => 150, 'code' => 'DUP'],
        ]);

        $details = $invoice->details()->orderBy('sales_invoice_detail_id')->get();
        $saleRows = $this->saleMovementRows($invoice->sales_invoice_id);

        $this->assertCount(2, $saleRows);

        $firstSaleRow  = (int) $saleRows[0]->movement_detail_id;
        $secondSaleRow = (int) $saleRows[1]->movement_detail_id;

        // مرتجع من السطر الثاني ← صف البيع الثاني فقط
        $returnFromSecond = $this->createReturn($invoice, (int) $details[1]->sales_invoice_detail_id, 3, 150);
        $this->assertSame([$secondSaleRow], $this->returnSaleRowIds($returnFromSecond));

        // مرتجع من السطر الأول ← صف البيع الأول فقط رغم تطابق كل الخصائص
        $returnFromFirst = $this->createReturn($invoice, (int) $details[0]->sales_invoice_detail_id, 2, 150);
        $this->assertSame([$firstSaleRow], $this->returnSaleRowIds($returnFromFirst));
    }

    public function test_return_never_crosses_lines_with_different_prices(): void
    {
        $this->createPurchaseLot('PRC-A', 20, 100);

        $invoice = $this->createMultiLineSale([
            ['quantity' => 5, 'price' => 150, 'code' => 'P1'],
            ['quantity' => 5, 'price' => 200, 'code' => 'P1'],
        ]);

        $details = $invoice->details()->orderBy('sales_invoice_detail_id')->get();
        $saleRows = $this->saleMovementRows($invoice->sales_invoice_id);

        $priceByRow = $saleRows->pluck('sale_price', 'movement_detail_id')->map(fn ($v) => (float) $v);

        // مرتجع سطر السعر 200 ← صف سعر 200 فقط
        $returnExpensive = $this->createReturn($invoice, (int) $details[1]->sales_invoice_detail_id, 2, 200);
        foreach ($this->returnSaleRowIds($returnExpensive) as $rowId) {
            $this->assertSame(200.0, (float) $priceByRow[$rowId]);
        }

        // مرتجع سطر السعر 150 ← صف سعر 150 فقط
        $returnCheap = $this->createReturn($invoice, (int) $details[0]->sales_invoice_detail_id, 3, 150);
        foreach ($this->returnSaleRowIds($returnCheap) as $rowId) {
            $this->assertSame(150.0, (float) $priceByRow[$rowId]);
        }
    }

    // =========================================================
    // 5) الفرز لا يتجاوز الرصيد الحقيقي للدفعة
    // =========================================================

    public function test_sorting_cannot_exceed_batch_balance_after_sale(): void
    {
        [, $lot] = $this->createPurchaseInvoice('SORT-A', 10, 100);
        $this->createDirectSale(6, 150);

        $outUnit = $this->createOutputUnit();

        // المتاح 4 فقط (10 − 6 بيع)
        $this->expectException(ValidationException::class);
        $this->sortBatch($lot, $outUnit, 5);
    }

    public function test_sorting_fully_sold_batch_is_rejected_and_balance_stays_positive(): void
    {
        [, $lot] = $this->createPurchaseInvoice('SORT-B', 10, 100);
        $this->createDirectSale(10, 150);

        $outUnit = $this->createOutputUnit();

        try {
            $this->sortBatch($lot, $outUnit, 1);
            $this->fail('كان يجب رفض فرز دفعة استُهلكت بالبيع بالكامل');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('الكمية المتاحة', $e->getMessage());
        }

        $this->assertEqualsWithDelta(
            0.0,
            app(InventoryService::class)->availableQuantity($this->itemId, $this->warehouseId, $this->unitId),
            0.0001
        );
    }

    public function test_sorting_accounts_for_purchase_return_without_lot_link(): void
    {
        [$invoice, $lot, $invoiceDetailId] = $this->createPurchaseInvoice('SORT-C', 10, 100);

        // مرتجع شراء تاريخي النمط (حركة خارجة بلا ربط دفعة) يخصم ظلّياً
        app(PurchaseReturnService::class)->create([
            'return_date'                  => '2026-11-21',
            'original_purchase_invoice_id' => $invoice->purchase_invoice_id,
            'account_id'                   => $this->supplierAccountId,
            'coin_id'                      => $this->currencyId,
            'warehouse_id'                 => $this->warehouseId,
            'exchange_rate'                => 1,
            'payment_method'               => 1,
            'details'                      => [[
                'purchase_invoice_detail_id' => $invoiceDetailId,
                'quantity'                   => 4,
                'price'                      => 100,
            ]],
        ]);

        $outUnit = $this->createOutputUnit();

        try {
            $this->sortBatch($lot, $outUnit, 7);
            $this->fail('كان يجب رفض فرز 7 بعد مرتجع شراء 4');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('6', $e->getMessage());
        }

        // 6 مسموحة تماماً
        $result = $this->sortBatch($lot, $outUnit, 6);
        $this->assertEqualsWithDelta(6.0, (float) $result['input_quantity'], 0.0001);
    }

    public function test_sorting_locks_batch_row_and_rejects_second_sort(): void
    {
        [, $lot] = $this->createPurchaseInvoice('SORT-D', 10, 100);
        $outUnit = $this->createOutputUnit();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->sortBatch($lot, $outUnit, 4);

        $locked = collect($queries)->contains(fn ($sql) => stripos($sql, 'for update') !== false
            && stripos($sql, 'inventory_movement_details') !== false);

        $this->assertTrue($locked, 'الفرز يجب أن يقفل صف الدفعة/المخزون أثناء العملية');

        // القفل يُؤخذ قبل قراءة الرصيد (وإلا فقدنا الحماية من التعارض)
        $lockIndex = collect($queries)->search(fn ($sql) => stripos($sql, 'for update') !== false
            && stripos($sql, 'inventory_movement_details') !== false);

        $sumIndex = collect($queries)->search(fn ($sql) => stripos($sql, 'sum(') !== false
            && stripos($sql, 'inventory_movement_details') !== false);

        $this->assertNotFalse($lockIndex);
        $this->assertNotFalse($sumIndex);
        $this->assertLessThan($sumIndex, $lockIndex, 'يجب قفل الصفوف قبل حساب المتبقي');

        // بعد فرز 4 يبقى 6؛ طلب 7 يُرفض والرصيد لا يصبح سالباً
        try {
            $this->sortBatch($lot, $outUnit, 7);
            $this->fail('كان يجب رفض الفرز الثاني بما يتجاوز المتبقي');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('6', $e->getMessage());
        }
    }

    public function test_no_negative_group_balances_after_mixed_flows(): void
    {
        [$invoice, $lot, $invoiceDetailId] = $this->createPurchaseInvoice('MIX-1', 10, 100);

        $sale = $this->createDirectSale(6, 150);
        $saleDetailId = (int) $sale->details()->value('sales_invoice_detail_id');
        $this->createReturn($sale, $saleDetailId, 2, 150);

        $this->sortBatch($lot, $this->createOutputUnit(), 3);

        $balances = DB::select("
            SELECT imd.item_id, imd.warehouse_id, imd.unit_id,
                   SUM(CASE WHEN im.direction = 'in' THEN imd.quantity ELSE -imd.quantity END) AS balance
            FROM inventory_movement_details imd
            JOIN inventory_movements im ON im.movement_id = imd.movement_id
            WHERE im.movement_type <> ?
            GROUP BY imd.item_id, imd.warehouse_id, imd.unit_id
        ", [InventoryMovement::TYPE_SALE_DISTRIBUTION]);

        $this->assertNotEmpty($balances);

        foreach ($balances as $row) {
            $this->assertGreaterThanOrEqual(-0.000001, (float) $row->balance,
                "رصيد سالب للمجموعة {$row->item_id}/{$row->warehouse_id}/{$row->unit_id}");
        }
    }

    // =========================================================
    // أدوات
    // =========================================================

    private function createPurchaseLot(string $number, float $quantity, float $price): int
    {
        return $this->createPurchaseInvoice($number, $quantity, $price)[1];
    }

    /**
     * @return array{0: PurchaseInvoice, 1: int, 2: int} [الفاتورة، معرّف صف الدفعة، معرّف سطر الفاتورة]
     */
    private function createPurchaseInvoice(string $number, float $quantity, float $price): array
    {
        $invoice = app(PurchaseInvoiceService::class)->create([
            'invoice_number' => $number,
            'invoice_date'   => '2026-11-10',
            'account_id'     => $this->supplierAccountId,
            'payment_method' => PurchaseInvoice::PAYMENT_CREDIT,
            'coin_id'        => $this->currencyId,
            'warehouse_id'   => $this->warehouseId,
            'exchange_rate'  => 1,
            'details'        => [[
                'item_id'  => $this->itemId,
                'unit_id'  => $this->unitId,
                'quantity' => $quantity,
                'price'    => $price,
                'discount' => 0,
            ]],
        ]);

        $lotId = (int) DB::table('inventory_movement_details')
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movements.source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
            ->where('inventory_movements.source_id', $invoice->purchase_invoice_id)
            ->value('inventory_movement_details.movement_detail_id');

        $detailId = (int) $invoice->details()->value('purchase_invoice_detail_id');

        return [$invoice, $lotId, $detailId];
    }

    private function createReturn(SalesInvoice $invoice, int $invoiceDetailId, float $quantity, float $price = 150)
    {
        return app(SalesReturnService::class)->create([
            'return_date'               => '2026-11-22',
            'original_sales_invoice_id' => $invoice->sales_invoice_id,
            'account_id'                => $this->customerAccountId,
            'coin_id'                   => $this->currencyId,
            'warehouse_id'              => $this->warehouseId,
            'exchange_rate'             => 1,
            'payment_method'            => 1,
            'details'                   => [[
                'sales_invoice_detail_id' => $invoiceDetailId,
                'quantity'                => $quantity,
                'price'                   => $price,
            ]],
        ]);
    }

    /**
     * @return list<int> معرّفات صفوف البيع المرتبطة بحركة المرتجع
     */
    private function returnSaleRowIds($salesReturn): array
    {
        return InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_RETURN)
            ->where('im.source_id', $salesReturn->sales_return_id)
            ->orderBy('inventory_movement_details.lot_source_detail_id')
            ->pluck('inventory_movement_details.lot_source_detail_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function createMultiLineSale(array $lines): SalesInvoice
    {
        $details = [];

        foreach ($lines as $line) {
            $details[] = [
                'item_id'             => $this->itemId,
                'unit_id'             => $this->unitId,
                'warehouse_id'        => $this->warehouseId,
                'supplier_account_id' => $this->supplierAccountId,
                'quantity'            => $line['quantity'],
                'price'               => $line['price'],
                'discount'            => 0,
                'code'                => $line['code'] ?? null,
            ];
        }

        return app(SalesInvoiceService::class)->create([
            'invoice_date'   => '2026-11-20',
            'account_id'     => $this->customerAccountId,
            'coin_id'        => $this->currencyId,
            'exchange_rate'  => 1,
            'payment_method' => SalesInvoice::PAYMENT_CREDIT,
            'details'        => $details,
        ]);
    }

    private function createOutputUnit(): int
    {
        return DB::table('units')->insertGetId([
            'UnitName'          => 'حبة فحص ' . uniqid(),
            'conversion_factor' => 1,
            'unit_type'         => 'counting',
            'is_active'         => 1,
        ]);
    }

    private function sortBatch(int $lotId, int $outputUnitId, float $inputQty): array
    {
        return app(InventoryService::class)->sortInventory([
            'item_id'             => $this->itemId,
            'type_id'             => null,
            'warehouse_id'        => $this->warehouseId,
            'input_unit_id'       => $this->unitId,
            'output_unit_id'      => $outputUnitId,
            'input_quantity'      => $inputQty,
            'output_quantity'     => $inputQty * 2,
            'supplier_account_id' => $this->supplierAccountId,
            'batch_id'            => $lotId,
            'movement_date'       => '2026-11-24',
        ]);
    }

    /**
     * كميات صفوف حركة المرتجع مرتبة بمعرّف صف البيع المرتبط.
     *
     * @return array<int, float>
     */
    private function returnQuantitiesBySaleRow($salesReturn): array
    {
        return InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_RETURN)
            ->where('im.source_id', $salesReturn->sales_return_id)
            ->orderBy('inventory_movement_details.lot_source_detail_id')
            ->pluck('inventory_movement_details.quantity')
            ->map(fn ($q) => (float) $q)
            ->values()
            ->all();
    }

    private function createDirectSale(float $quantity, float $price): SalesInvoice
    {
        return app(SalesInvoiceService::class)->create([
            'invoice_date'   => '2026-11-20',
            'account_id'     => $this->customerAccountId,
            'coin_id'        => $this->currencyId,
            'exchange_rate'  => 1,
            'payment_method' => SalesInvoice::PAYMENT_CREDIT,
            'details'        => [[
                'item_id'             => $this->itemId,
                'unit_id'             => $this->unitId,
                'warehouse_id'        => $this->warehouseId,
                'supplier_account_id' => $this->supplierAccountId,
                'quantity'            => $quantity,
                'price'               => $price,
                'discount'            => 0,
            ]],
        ]);
    }

    /**
     * @return \Illuminate\Support\Collection<int, InventoryMovementDetail>
     */
    private function saleMovementRows(int $salesInvoiceId)
    {
        return InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_INVOICE)
            ->where('im.source_id', $salesInvoiceId)
            ->select('inventory_movement_details.*')
            ->orderBy('inventory_movement_details.movement_detail_id')
            ->get();
    }
}
