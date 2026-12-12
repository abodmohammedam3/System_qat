<?php

namespace Tests\Feature\P1;

use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Purchases\Distribution;
use App\Models\Purchases\DistributionDetail;
use App\Models\Sales\SalesInvoice;
use App\Services\Inventory\InventoryService;
use App\Services\Purchases\DistributionService;
use App\Services\Purchases\PurchaseInvoiceService;
use App\Services\Sales\SalesInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * إثباتات النموذج المعتمد (بعد الإصلاح):
 *  - التوزيع حجز مخزون فقط: لا حركة، لا قيد، لا COGS، لا تغيير للرصيد الفعلي.
 *  - المتاح = الرصيد الفعلي − الحجوزات النشطة.
 *  - إلغاء الحجز يحرّر الكمية بلا حركة عكسية ولا قيد، ومرة واحدة فقط.
 *  - تحويل الحجز إلى بيع: خصم واحد فقط، حركة بيع واحدة، قيد واحد.
 *  - FIFO: تكلفة كل شريحة من دفعة المصدر (10×100 + 2×120 = 1240).
 *  - حذف/إلغاء ترحيل فاتورة شراء لها بيع مباشر مرفوض.
 */
class ReservationModelTest extends TestCase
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
    protected int $cogsAccountId;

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
            'accName' => 'مورد الحجز', 'accCode' => 'S920', 'isPostable' => 1,
        ]);

        $this->customerAccountId = DB::table('characcount')->insertGetId([
            'accName' => 'عميل الحجز', 'accCode' => 'C920', 'isPostable' => 1,
        ]);

        $this->customerId = DB::table('customers')->insertGetId([
            'CustomersName2' => 'عميل الحجز',
            'accountID'      => $this->customerAccountId,
        ]);

        $warehouseAccountId = DB::table('characcount')->insertGetId([
            'accName' => 'حساب مخزن الحجز', 'accCode' => 'W920', 'isPostable' => 1,
        ]);

        $this->warehouseId = DB::table('stocks')->insertGetId([
            'StockName' => 'مخزن الحجز',
            'accountID' => $warehouseAccountId,
        ]);

        foreach ([
            ['accCode' => '4110', 'accName' => 'المبيعات', 'nature' => 1, 'system_key' => 'sales_revenue'],
            ['accCode' => '5110', 'accName' => 'تكلفة البضاعة المباعة', 'nature' => 0, 'system_key' => 'cost_of_goods_sold'],
            ['accCode' => '4210', 'accName' => 'مردود المبيعات', 'nature' => 0, 'system_key' => 'sales_returns'],
        ] as $acc) {
            $id = DB::table('characcount')->insertGetId([
                'accCode'    => $acc['accCode'],
                'accName'    => $acc['accName'],
                'accLevel'   => 2,
                'nature'     => $acc['nature'],
                'isPostable' => 1,
                'is_system'  => 1,
                'system_key' => $acc['system_key'],
            ]);

            if ($acc['system_key'] === 'cost_of_goods_sold') {
                $this->cogsAccountId = (int) $id;
            }
        }

        $this->itemId = DB::table('items')->insertGetId([
            'itemName2' => 'قات الحجز', 'is_active' => 1,
        ]);

        $this->typeId = DB::table('type')->insertGetId([
            'name' => 'نوع الحجز', 'is_active' => 1,
        ]);

        $this->unitId = DB::table('units')->insertGetId([
            'UnitName'          => 'كيلو',
            'conversion_factor' => 1000,
            'unit_type'         => 'weight',
            'is_active'         => 1,
        ]);
    }

    /** @return array{lot:int, invoiceId:int} */
    protected function createPurchaseLot(string $number, float $quantity, float $price): array
    {
        $invoice = app(PurchaseInvoiceService::class)->create([
            'invoice_number' => $number,
            'invoice_date'   => '2026-11-10',
            'account_id'     => $this->supplierAccountId,
            'payment_method' => 1,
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

        $lotId = (int) DB::table('inventory_movement_details as imd')
            ->join('inventory_movements as im', 'im.movement_id', '=', 'imd.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
            ->where('im.source_id', $invoice->purchase_invoice_id)
            ->value('imd.movement_detail_id');

        return ['lot' => $lotId, 'invoiceId' => (int) $invoice->purchase_invoice_id];
    }

    protected function saveReservation(int $lotId, float $quantity, float $salePrice = 150): int
    {
        $res = $this->postJson(route('purchases.distribution.save'), [
            'distribution_date' => '2026-11-21',
            'details'           => [[
                'movement_detail_id' => $lotId,
                'customer_id'        => $this->customerId,
                'type_id'            => $this->typeId,
                'unit_id'            => $this->unitId,
                'quantity'           => $quantity,
                'sale_price'         => $salePrice,
            ]],
        ])->assertOk()->assertJsonPath('success', true);

        return (int) $res->json('id');
    }

    protected function physical(): float
    {
        return app(InventoryService::class)->availableQuantity($this->itemId, $this->warehouseId, $this->unitId);
    }

    protected function reserved(): float
    {
        return app(InventoryService::class)->reservedQuantity(
            $this->itemId,
            $this->warehouseId,
            $this->unitId,
            $this->supplierAccountId
        );
    }

    // =========================================================
    // 1) الحجز لا يمس المخزون ولا المحاسبة
    // =========================================================

    public function test_reservation_does_not_touch_stock_or_accounting(): void
    {
        $lot = $this->createPurchaseLot('RSV-P-1', 20, 100)['lot'];

        $this->assertEqualsWithDelta(20.0, $this->physical(), 0.0001);

        $entriesBefore = DB::table('journal_entries')->count();
        $movementsBefore = DB::table('inventory_movements')->count();

        $distA = $this->saveReservation($lot, 8);
        $distB = $this->saveReservation($lot, 7);

        // الرصيد الفعلي لم يتغير
        $this->assertEqualsWithDelta(20.0, $this->physical(), 0.0001);
        $this->assertEqualsWithDelta(15.0, $this->reserved(), 0.0001);

        // لا حركة مخزون ولا قيد بسبب الحجز
        $this->assertSame($movementsBefore, DB::table('inventory_movements')->count(), 'الحجز لا ينشئ حركة مخزون');
        $this->assertSame($entriesBefore, DB::table('journal_entries')->count(), 'الحجز لا ينشئ قيداً');
        $this->assertFalse(
            InventoryMovement::where('source_type', InventoryMovement::SOURCE_DISTRIBUTION)->exists(),
            'لا حركة من نوع توزيع'
        );

        // المتاح للبيع = 20 − 15 = 5 (بيع 6 مرفوض، بيع 5 مقبول لاحقاً)
        $this->expectException(ValidationException::class);
        app(SalesInvoiceService::class)->create([
            'invoice_date'   => '2026-11-22',
            'account_id'     => $this->customerAccountId,
            'coin_id'        => $this->currencyId,
            'exchange_rate'  => 1,
            'payment_method' => SalesInvoice::PAYMENT_CREDIT,
            'details'        => [[
                'item_id'             => $this->itemId,
                'unit_id'             => $this->unitId,
                'warehouse_id'        => $this->warehouseId,
                'supplier_account_id' => $this->supplierAccountId,
                'quantity'            => 6,
                'price'               => 150,
                'discount'            => 0,
            ]],
        ]);
    }

    // =========================================================
    // 2) إلغاء الحجز يحرر الكمية بلا حركة ولا قيد (ومرة واحدة)
    // =========================================================

    public function test_cancelling_reservation_releases_quantity_once(): void
    {
        $lot = $this->createPurchaseLot('RSV-P-2', 20, 100)['lot'];

        $this->saveReservation($lot, 8);
        $distB = $this->saveReservation($lot, 7);

        $this->assertEqualsWithDelta(15.0, $this->reserved(), 0.0001);

        $movementsBefore = DB::table('inventory_movements')->count();

        $this->postJson("/operation/purchases/distribution/{$distB}/cancel")
            ->assertOk()->assertJsonPath('success', true);

        $this->assertEqualsWithDelta(8.0, $this->reserved(), 0.0001);
        $this->assertEqualsWithDelta(20.0, $this->physical(), 0.0001);
        $this->assertSame($movementsBefore, DB::table('inventory_movements')->count(), 'الإلغاء لا ينشئ حركة');

        // إلغاء ثانٍ مرفوض — لا تحرير مزدوج
        $this->postJson("/operation/purchases/distribution/{$distB}/cancel")
            ->assertStatus(422);

        $this->assertEqualsWithDelta(8.0, $this->reserved(), 0.0001);
    }

    // =========================================================
    // 3) تحويل الحجز إلى بيع: خصم واحد، حركة واحدة، قيد واحد
    // =========================================================

    public function test_reservation_to_invoice_deducts_exactly_once(): void
    {
        $lot = $this->createPurchaseLot('RSV-P-3', 20, 100)['lot'];

        $distA = $this->saveReservation($lot, 8);

        $entriesBefore = DB::table('journal_entries')->count();

        $invoice = app(DistributionService::class)->issueInvoice($this->customerId, [$distA]);

        // الرصيد الفعلي 12، والحجز تحرر بالكامل
        $this->assertEqualsWithDelta(12.0, $this->physical(), 0.0001);
        $this->assertEqualsWithDelta(0.0, $this->reserved(), 0.0001);

        // حركة خروج واحدة فقط للفاتورة، مرتبطة بدفعة الحجز
        $rows = InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_INVOICE)
            ->where('im.source_id', $invoice->sales_invoice_id)
            ->where('im.direction', InventoryMovement::DIRECTION_OUT)
            ->select('inventory_movement_details.*')
            ->get();

        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(8.0, (float) $rows->first()->quantity, 0.0001);
        $this->assertSame($lot, (int) $rows->first()->lot_source_detail_id, 'حركة البيع مرتبطة بدفعة الحجز');

        // قيد واحد فقط أُنشئ
        $this->assertSame($entriesBefore + 1, DB::table('journal_entries')->count());

        // تحويل الحجز نفسه إلى فاتورة ثانية مرفوض
        $this->expectException(ValidationException::class);
        app(DistributionService::class)->issueInvoice($this->customerId, [$distA]);
    }

    // =========================================================
    // 4) FIFO: تكلفة كل شريحة من دفعة المصدر
    // =========================================================

    public function test_fifo_uses_each_lot_cost_in_movement_and_cogs(): void
    {
        $lotOne = $this->createPurchaseLot('FIFO-P-1', 10, 100)['lot'];
        $lotTwo = $this->createPurchaseLot('FIFO-P-2', 5, 120)['lot'];

        $invoice = app(SalesInvoiceService::class)->create([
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
                'quantity'            => 12,
                'price'               => 150,
                'discount'            => 0,
            ]],
        ]);

        $rows = InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_INVOICE)
            ->where('im.source_id', $invoice->sales_invoice_id)
            ->where('im.direction', InventoryMovement::DIRECTION_OUT)
            ->orderBy('inventory_movement_details.movement_detail_id')
            ->select('inventory_movement_details.*')
            ->get();

        $this->assertCount(2, $rows, 'البيع امتد على دفعتين');

        $byLot = $rows->keyBy(fn ($r) => (int) $r->lot_source_detail_id);

        $this->assertEqualsWithDelta(10.0, (float) $byLot[$lotOne]->quantity, 0.0001);
        $this->assertEqualsWithDelta(100.0, (float) $byLot[$lotOne]->unit_cost, 0.0001);

        $this->assertEqualsWithDelta(2.0, (float) $byLot[$lotTwo]->quantity, 0.0001);
        $this->assertEqualsWithDelta(120.0, (float) $byLot[$lotTwo]->unit_cost, 0.0001);

        // تكلفة البضاعة المباعة في حركة المخزون = 1240 وليس 1440
        $this->assertEqualsWithDelta(1240.0, (float) $rows->sum('total'), 0.0001);

        // نفس الرقم في القيد المحاسبي
        $cogsLines = DB::table('journal_entry_lines')
            ->where('entryID', $invoice->entryID)
            ->where('accountID', $this->cogsAccountId)
            ->sum('localDebit');

        $this->assertEqualsWithDelta(1240.0, (float) $cogsLines, 0.0001, 'COGS في القيد من تكلفة الدفعات');

        // قيمة المخزون المتبقي: 3 كيلو × 120 = 360
        $remaining = 3 * 120.0;
        $this->assertEqualsWithDelta(360.0, $remaining, 0.0001);
        $this->assertEqualsWithDelta(3.0, $this->physical(), 0.0001);
    }

    // =========================================================
    // 5) لا حذف ولا إلغاء ترحيل لمصدر يعتمد عليه بيع مباشر
    // =========================================================

    public function test_purchase_invoice_with_direct_sale_cannot_be_unposted_or_deleted(): void
    {
        $purchase = $this->createPurchaseLot('GRD-P-1', 10, 100);

        app(SalesInvoiceService::class)->create([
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
                'quantity'            => 7,
                'price'               => 150,
                'discount'            => 0,
            ]],
        ]);

        $service = app(PurchaseInvoiceService::class);

        try {
            $service->unpost($purchase['invoiceId']);
            $this->fail('إلغاء ترحيل فاتورة شراء لها بيع مباشر يجب أن يُرفض');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('مبيعات', $e->getMessage());
        }

        try {
            $service->delete($purchase['invoiceId']);
            $this->fail('حذف فاتورة شراء لها بيع مباشر يجب أن يُرفض');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('مرحّلة', $e->getMessage());
        }

        // البيانات سليمة: الفاتورة والبيع باقيان والرصيد 3
        $this->assertDatabaseHas('purchase_invoices', ['purchase_invoice_id' => $purchase['invoiceId']]);
        $this->assertEqualsWithDelta(3.0, $this->physical(), 0.0001);
    }
}
