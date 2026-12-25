<?php

namespace Tests\Feature\Inventory;

use App\Models\Purchases\PurchaseInvoice;
use App\Services\Purchases\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات اختيار فواتير الشراء للتوزيع (11.1):
 *  - التصفية: الفترة، رقم الفاتورة، المورد، المستودع، الحالة
 *  - الأهلية محسوبة على الخادم: المرحّلة فقط، وغير المستهلكة بالكامل
 *  - رفض التعامل مع فاتورة غير مرحّلة على الخادم (items + save)
 *  - قائمة 70 فاتورة
 */
class InvoiceSelectionEligibilityTest extends TestCase
{
    use RefreshDatabase;

    protected int $currencyId;
    protected int $supplierAId;
    protected int $supplierBId;
    protected int $customerAccountId;
    protected int $customerId;
    protected int $warehouseAId;
    protected int $warehouseBId;
    protected int $itemId;
    protected int $typeId;
    protected int $kgUnitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        $this->currencyId = (int) DB::table('coins')->insertGetId([
            'coinsName' => 'ريال يمني', 'coinsCode' => 'YER',
            'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1,
        ]);

        $this->supplierAId = $this->account('S1', 'مورد أول', 'suppliers');
        $this->supplierBId = $this->account('S2', 'مورد ثاني', null);

        $this->customerAccountId = $this->account('C1', 'عميل أول', 'customers');

        $this->customerId = (int) DB::table('customers')->insertGetId([
            'CustomersName2' => 'عميل أول',
            'accountID'      => $this->customerAccountId,
            'is_active'      => 1,
        ]);

        $this->warehouseAId = $this->warehouse('W1', 'المخزن الأول');
        $this->warehouseBId = $this->warehouse('W2', 'المخزن الثاني');

        foreach ([
            ['4100', 'المبيعات', 1, 'sales_revenue'],
            ['5100', 'تكلفة البضاعة المباعة', 0, 'cost_of_goods_sold'],
            ['4200', 'مردود المبيعات', 0, 'sales_returns'],
            ['2300', 'مصاريف مشتريات مستحقة', 1, 'AccruedPurchaseCosts'],
        ] as [$code, $name, $nature, $key]) {
            DB::table('characcount')->insert([
                'accCode'    => $code,
                'accName'    => $name,
                'accLevel'   => 2,
                'nature'     => $nature,
                'isPostable' => 1,
                'IsActive'   => 1,
                'is_system'  => 1,
                'system_key' => $key,
            ]);
        }

        $this->itemId = (int) DB::table('items')->insertGetId([
            'itemName2' => 'قات',
            'is_active' => 1,
        ]);

        $this->typeId = (int) DB::table('type')->insertGetId([
            'name' => 'أميال',
            'is_active' => 1,
        ]);

        $this->kgUnitId = (int) DB::table('units')->insertGetId([
            'UnitName'          => 'كيلو',
            'conversion_factor' => 1000,
            'unit_type'         => 'weight',
            'is_active'         => 1,
        ]);
    }

    // =========================================================
    // التصفية
    // =========================================================

    public function test_invoice_list_filters_work_and_return_eligibility_fields(): void
    {
        $invA = $this->createPurchase('2026-12-01', $this->supplierAId, $this->warehouseAId, 10);
        $invB = $this->createPurchase('2026-12-05', $this->supplierBId, $this->warehouseBId, 20);

        // الفترة
        $res = $this->getJson(route('purchases.distribution.invoices', [
            'date_from' => '2026-12-01',
            'date_to'   => '2026-12-03',
        ]))->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertEquals($invA->invoice_number, $res->json('data.0.invoice_number'));

        $row = $res->json('data.0');
        foreach (['eligible', 'currency_code', 'available_quantity', 'items_count', 'warehouse', 'total'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        $this->assertTrue($row['eligible']);
        $this->assertEquals('YER', $row['currency_code']);

        // رقم الفاتورة
        $res = $this->getJson(route('purchases.distribution.invoices', [
            'invoice_number' => $invB->invoice_number,
        ]))->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertEquals($invB->invoice_number, $res->json('data.0.invoice_number'));

        // المورد
        $res = $this->getJson(route('purchases.distribution.invoices', ['supplier' => 'ثاني']))->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertEquals($invB->invoice_number, $res->json('data.0.invoice_number'));

        // المستودع
        $res = $this->getJson(route('purchases.distribution.invoices', ['warehouse_id' => $this->warehouseBId]))->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertEquals($this->warehouseBId, $res->json('data.0.warehouse_id'));
    }

    // =========================================================
    // الأهلية على الخادم
    // =========================================================

    public function test_select_all_returns_only_posted_and_not_fully_consumed_invoices(): void
    {
        // 1) فاتورة مرحّلة ولها متاح
        $available = $this->createPurchase('2026-12-10', $this->supplierAId, $this->warehouseAId, 10);

        // 2) فاتورة مرحّلة مستهلكة بالكامل بتوزيع
        $consumed = $this->createPurchase('2026-12-10', $this->supplierAId, $this->warehouseAId, 5);
        $consumedMd = $this->movementDetailId($consumed->purchase_invoice_id);

        $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-12-10',
            'details' => [[
                'movement_detail_id' => $consumedMd,
                'customer_id'        => $this->customerId,
                'type_id'            => $this->typeId,
                'unit_id'            => $this->kgUnitId,
                'quantity'           => 5,
                'sale_price'         => 100,
            ]],
        ])->assertOk();

        // 3) فاتورة غير مرحّلة
        $draft = PurchaseInvoice::create([
            'invoice_number'        => '203',
            'invoice_date'          => '2026-12-10',
            'account_id'            => $this->supplierAId,
            'payment_method'        => PurchaseInvoice::PAYMENT_CREDIT,
            'coin_id'               => $this->currencyId,
            'warehouse_id'          => $this->warehouseAId,
            'exchange_rate'         => 1,
            'items_total'           => 1000,
            'discount_total'        => 0,
            'total_in_base_currency' => 1000,
            'is_posted'             => 0,
        ]);

        $res = $this->getJson(route('purchases.distribution.invoices', ['status' => 'all']))->assertOk();

        $rows = collect($res->json('data'))->keyBy('invoice_number');

        $availableNo = $available->invoice_number;
        $consumedNo  = $consumed->invoice_number;

        $this->assertTrue($rows[$availableNo]['eligible']);
        $this->assertEqualsWithDelta(10.0, (float) $rows[$availableNo]['available_quantity'], 0.001);

        $this->assertFalse($rows[$consumedNo]['eligible']);
        $this->assertEquals('مستهلكة بالكامل', $rows[$consumedNo]['ineligible_reason']);
        $this->assertEqualsWithDelta(0.0, (float) $rows[$consumedNo]['available_quantity'], 0.001);

        $this->assertFalse($rows['203']['eligible']);
        $this->assertEquals('غير مرحّلة', $rows['203']['ineligible_reason']);

        // "تحديد جميع المؤهلين" يعتمد على eligible → فاتورة واحدة فقط
        $this->assertEquals(1, $res->json('meta.eligible_count'));

        $onlyEligible = $this->getJson(route('purchases.distribution.invoices', [
            'status'        => 'all',
            'eligible_only' => 1,
        ]))->assertOk();

        $this->assertCount(1, $onlyEligible->json('data'));
        $this->assertEquals($availableNo, $onlyEligible->json('data.0.invoice_number'));

        // الافتراضي: المرحّلة فقط (الفاتورة غير المرحّلة لا تظهر)
        $postedOnly = $this->getJson(route('purchases.distribution.invoices'))->assertOk();
        $this->assertFalse(collect($postedOnly->json('data'))->contains('invoice_number', '203'));
    }

    // =========================================================
    // رفض الفاتورة غير المرحّلة على الخادم
    // =========================================================

    public function test_items_of_non_posted_invoice_are_rejected(): void
    {
        $draft = PurchaseInvoice::create([
            'invoice_number'        => '301',
            'invoice_date'          => '2026-12-11',
            'account_id'            => $this->supplierAId,
            'payment_method'        => PurchaseInvoice::PAYMENT_CREDIT,
            'coin_id'               => $this->currencyId,
            'warehouse_id'          => $this->warehouseAId,
            'exchange_rate'         => 1,
            'items_total'           => 500,
            'discount_total'        => 0,
            'total_in_base_currency' => 500,
            'is_posted'             => 0,
        ]);

        $res = $this->getJson("/operation/purchases/distribution/invoices/{$draft->purchase_invoice_id}/items");

        $res->assertStatus(422);
        $this->assertFalse((bool) $res->json('success'));
        $this->assertStringContainsString('غير مرحّلة', (string) $res->json('message'));
    }

    public function test_saving_distribution_from_non_posted_invoice_is_rejected(): void
    {
        $posted = $this->createPurchase('2026-12-11', $this->supplierAId, $this->warehouseAId, 10);

        $draft = PurchaseInvoice::create([
            'invoice_number'        => '303',
            'invoice_date'          => '2026-12-11',
            'account_id'            => $this->supplierAId,
            'payment_method'        => PurchaseInvoice::PAYMENT_CREDIT,
            'coin_id'               => $this->currencyId,
            'warehouse_id'          => $this->warehouseAId,
            'exchange_rate'         => 1,
            'items_total'           => 1000,
            'discount_total'        => 0,
            'total_in_base_currency' => 1000,
            'is_posted'             => 0,
        ]);

        // نسخ حركة الفاتورة المرحّلة وربطها بالفاتورة غير المرحّلة (محاكاة بيانات شاذة)
        $sourceMd = $this->movementDetailId($posted->purchase_invoice_id);

        $sourceRow = DB::table('inventory_movement_details')->where('movement_detail_id', $sourceMd)->first();
        $sourceMovement = DB::table('inventory_movements')->where('movement_id', $sourceRow->movement_id)->first();

        $newMovement = (array) $sourceMovement;
        unset($newMovement['movement_id']);
        $newMovement['source_id'] = $draft->purchase_invoice_id;
        $newMovement['document_number'] = '303';
        $newMovement['display_id'] = 'CLONE-303';
        $newMovementId = (int) DB::table('inventory_movements')->insertGetId($newMovement);

        $newDetail = (array) $sourceRow;
        unset($newDetail['movement_detail_id']);
        $newDetail['movement_id'] = $newMovementId;
        $newDetailId = (int) DB::table('inventory_movement_details')->insertGetId($newDetail);

        $res = $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-12-11',
            'details' => [[
                'movement_detail_id' => $newDetailId,
                'customer_id'        => $this->customerId,
                'type_id'            => $this->typeId,
                'unit_id'            => $this->kgUnitId,
                'quantity'           => 1,
                'sale_price'         => 100,
            ]],
        ]);

        $res->assertStatus(422);
        $this->assertSame(0, DB::table('distributions')->count());
    }

    // =========================================================
    // 70 فاتورة
    // =========================================================

    public function test_can_list_seventy_posted_invoices_with_eligibility(): void
    {
        for ($i = 1; $i <= 70; $i++) {
            $this->createPurchase('2026-12-12', $this->supplierAId, $this->warehouseAId, 2);
        }

        $res = $this->getJson(route('purchases.distribution.invoices', [
            'date_from' => '2026-12-12',
            'date_to'   => '2026-12-12',
            'status'    => 'posted',
        ]));

        $res->assertOk()
            ->assertJsonPath('meta.count', 70)
            ->assertJsonPath('meta.eligible_count', 70);

        $this->assertCount(70, $res->json('data'));
    }

    // =========================================================
    // أدوات
    // =========================================================

    private function account(string $code, string $name, ?string $systemKey): int
    {
        return (int) DB::table('characcount')->insertGetId([
            'accCode'    => $code,
            'accName'    => $name,
            'nature'     => 1,
            'isPostable' => 1,
            'IsActive'   => 1,
            'system_key' => $systemKey,
        ]);
    }

    private function warehouse(string $code, string $name): int
    {
        $accountId = $this->account($code, 'حساب ' . $name, null);

        return (int) DB::table('stocks')->insertGetId([
            'StockName' => $name,
            'accountID' => $accountId,
            'is_active' => 1,
        ]);
    }

    private function createPurchase(
        string $date,
        int $supplierId,
        int $warehouseId,
        float $quantity
    ): PurchaseInvoice {
        return app(PurchaseInvoiceService::class)->create([
            'invoice_date'   => $date,
            'account_id'     => $supplierId,
            'payment_method' => PurchaseInvoice::PAYMENT_CREDIT,
            'coin_id'        => $this->currencyId,
            'warehouse_id'   => $warehouseId,
            'exchange_rate'  => 1,
            'details'        => [[
                'item_id'  => $this->itemId,
                'unit_id'  => $this->kgUnitId,
                'quantity' => $quantity,
                'price'    => 100,
                'discount' => 0,
            ]],
        ]);
    }

    private function movementDetailId(int $invoiceId): int
    {
        return (int) DB::table('inventory_movement_details')
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movements.source_type', 'purchase_invoice')
            ->where('inventory_movements.source_id', $invoiceId)
            ->value('inventory_movement_details.movement_detail_id');
    }
}
