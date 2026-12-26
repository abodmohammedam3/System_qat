<?php

namespace Tests\Feature\Reports;

use App\Models\Purchases\PurchaseInvoice;
use App\Reports\ReportEngine;
use App\Reports\ReportRegistry;
use App\Services\Purchases\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات التقارير الثلاثة الجديدة في مركز التقارير:
 *  - الكميات المتبقية للتوزيع
 *  - فواتير العملاء الصادرة من التوزيع
 *  - أرباح التوزيع حسب العميل
 */
class DistributionReportsTest extends TestCase
{
    use RefreshDatabase;

    protected int $currencyId;
    protected int $supplierAId;
    protected int $supplierBId;
    protected int $warehouseId;
    protected int $itemId;
    protected int $typeId;
    protected int $kgUnitId;
    /** @var array<int,int> */
    protected array $customerIds = [];
    /** @var array<int,int> */
    protected array $customerAccountIds = [];
    protected int $distributionId;
    protected string $distributionCode;
    protected string $salesInvoiceNumber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        $this->currencyId = (int) DB::table('coins')->insertGetId([
            'coinsName' => 'ريال يمني', 'coinsCode' => 'YER',
            'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1,
        ]);

        $this->supplierAId = $this->account('S1', 'مورد أول');
        $this->supplierBId = $this->account('S2', 'مورد ثاني');

        foreach ([1, 2] as $i) {
            $this->customerAccountIds[$i] = $this->account('C' . $i, 'عميل ' . $i);
            $this->customerIds[$i] = (int) DB::table('customers')->insertGetId([
                'CustomersName2' => 'عميل ' . $i,
                'accountID'      => $this->customerAccountIds[$i],
                'is_active'      => 1,
            ]);
        }

        $stockAccountId = $this->account('W1', 'حساب المخزن');
        $this->warehouseId = (int) DB::table('stocks')->insertGetId([
            'StockName' => 'المخزن الأول',
            'accountID' => $stockAccountId,
            'is_active' => 1,
        ]);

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

        // فاتورة A: 100 كيلو بسعر 100 | فاتورة B: 40 كيلو بسعر 100
        $invA = $this->createPurchase($this->supplierAId, 100);
        $invB = $this->createPurchase($this->supplierBId, 40);

        $mdA = $this->movementDetailId((int) $invA->purchase_invoice_id);
        $mdB = $this->movementDetailId((int) $invB->purchase_invoice_id);

        // توزيع: عميل 1 له صف من A وصف من B | عميل 2 له صف من B فقط
        $res = $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-12-20',
            'details' => [
                $this->row($mdA, $this->customerIds[1], 10, 200),
                $this->row($mdB, $this->customerIds[1], 5, 300),
                $this->row($mdB, $this->customerIds[2], 15, 300),
            ],
        ])->assertOk();

        $this->distributionId = (int) $res->json('id');
        $this->distributionCode = (string) $res->json('code');

        // إصدار فاتورة للعميل 1 فقط (صفّاه معاً)
        $issue = $this->postJson('/operation/purchases/distribution/issue-invoice', [
            'customer_id'      => $this->customerIds[1],
            'distribution_ids' => [$this->distributionId],
            'payment_method'   => PurchaseInvoice::PAYMENT_CREDIT,
        ])->assertOk();

        $this->salesInvoiceNumber = (string) $issue->json('invoice_number');
    }

    // =========================================================
    // 1) الكميات المتبقية للتوزيع
    // =========================================================

    public function test_remaining_report_shows_available_per_batch_and_filters(): void
    {
        $res = $this->getJson('/reports/data/distribution-remaining?date_from=2026-12-01&date_to=2026-12-31')->assertOk();

        $rows = collect($res->json('rows'))->keyBy('purchase_invoice');

        $invA = $rows->firstWhere('supplier', 'مورد أول');
        $invB = $rows->firstWhere('supplier', 'مورد ثاني');

        $this->assertEqualsWithDelta(100.0, (float) $invA['purchased_qty'], 0.001);
        $this->assertEqualsWithDelta(10.0, (float) $invA['distributed_qty'], 0.001);
        $this->assertEqualsWithDelta(90.0, (float) $invA['available_qty'], 0.001);
        $this->assertEqualsWithDelta(9000.0, (float) $invA['available_value'], 0.001);

        $this->assertEqualsWithDelta(40.0, (float) $invB['purchased_qty'], 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $invB['distributed_qty'], 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $invB['available_qty'], 0.001);
        $this->assertEqualsWithDelta(2000.0, (float) $invB['available_value'], 0.001);

        $this->assertCount(2, $res->json('rows'));

        // فلتر المورد
        $bySupplier = $this->getJson('/reports/data/distribution-remaining?date_from=2026-12-01&date_to=2026-12-31&supplier_account=' . $this->supplierBId)->assertOk();
        $this->assertCount(1, $bySupplier->json('rows'));
        $this->assertEquals('مورد ثاني', $bySupplier->json('rows.0.supplier'));

        // فلتر الصنف
        $byItem = $this->getJson('/reports/data/distribution-remaining?date_from=2026-12-01&date_to=2026-12-31&item_id=' . $this->itemId)->assertOk();
        $this->assertCount(2, $byItem->json('rows'));

        // فلتر التاريخ خارج الفترة
        $empty = $this->getJson('/reports/data/distribution-remaining?date_from=2020-01-01&date_to=2020-01-31')->assertOk();
        $this->assertCount(0, $empty->json('rows'));
    }

    // =========================================================
    // 2) فواتير العملاء من التوزيع
    // =========================================================

    public function test_distribution_invoices_report_lists_issued_invoices_with_filters(): void
    {
        $res = $this->getJson('/reports/data/distribution-invoices?date_from=2026-12-01&date_to=2026-12-31')->assertOk();

        $this->assertCount(1, $res->json('rows'));
        $row = $res->json('rows.0');

        $this->assertEquals($this->salesInvoiceNumber, $row['invoice_number']);
        $this->assertEquals('عميل 1', $row['customer']);
        $this->assertEquals('آجل', $row['payment_method']);
        $this->assertEquals('ريال يمني', $row['currency']);
        $this->assertStringContainsString($this->distributionCode, $row['distribution_codes']);
        $this->assertEquals(2, $row['items_count']);
        $this->assertEqualsWithDelta(3500.0, (float) $row['total'], 0.01);
        $this->assertEqualsWithDelta(3500.0, (float) $row['total_base'], 0.01);

        // فلتر العميل: عميل 2 لم تُصدر له فاتورة
        $otherCustomer = $this->getJson('/reports/data/distribution-invoices?date_from=2026-12-01&date_to=2026-12-31&customer_id=' . $this->customerAccountIds[2])->assertOk();
        $this->assertCount(0, $otherCustomer->json('rows'));

        // فلتر طريقة الدفع: نقدي لا يوجد
        $cash = $this->getJson('/reports/data/distribution-invoices?date_from=2026-12-01&date_to=2026-12-31&payment_method=2')->assertOk();
        $this->assertCount(0, $cash->json('rows'));

        // فلتر التاريخ خارج الفترة
        $empty = $this->getJson('/reports/data/distribution-invoices?date_from=2020-01-01&date_to=2020-01-31')->assertOk();
        $this->assertCount(0, $empty->json('rows'));
    }

    // =========================================================
    // 3) أرباح التوزيع حسب العميل
    // =========================================================

    public function test_distribution_profit_report_groups_by_customer(): void
    {
        $res = $this->getJson('/reports/data/distribution-profit?date_from=2026-12-01&date_to=2026-12-31')->assertOk();

        $rows = collect($res->json('rows'))->keyBy('customer_name');

        $c1 = $rows['عميل 1'];
        $this->assertEquals(2, $c1['lines_count']);
        $this->assertEquals(2, $c1['invoiced_lines']);
        $this->assertEqualsWithDelta(3500.0, (float) $c1['sale_base'], 0.01);
        $this->assertEqualsWithDelta(1500.0, (float) $c1['cost_base'], 0.01);
        $this->assertEqualsWithDelta(2000.0, (float) $c1['profit_base'], 0.01);
        $this->assertEqualsWithDelta(3500.0, (float) $c1['invoiced_sale_base'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $c1['uninvoiced_sale_base'], 0.01);

        $c2 = $rows['عميل 2'];
        $this->assertEquals(1, $c2['lines_count']);
        $this->assertEquals(0, $c2['invoiced_lines']);
        $this->assertEqualsWithDelta(4500.0, (float) $c2['sale_base'], 0.01);
        $this->assertEqualsWithDelta(1500.0, (float) $c2['cost_base'], 0.01);
        $this->assertEqualsWithDelta(3000.0, (float) $c2['profit_base'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $c2['invoiced_sale_base'], 0.01);
        $this->assertEqualsWithDelta(4500.0, (float) $c2['uninvoiced_sale_base'], 0.01);

        $this->assertEqualsWithDelta(8000.0, (float) $res->json('totals.sale_base'), 0.01);
        $this->assertEqualsWithDelta(3000.0, (float) $res->json('totals.cost_base'), 0.01);
        $this->assertEqualsWithDelta(5000.0, (float) $res->json('totals.profit_base'), 0.01);

        // فلتر العميل
        $onlyC1 = $this->getJson('/reports/data/distribution-profit?date_from=2026-12-01&date_to=2026-12-31&customer_account=' . $this->customerAccountIds[1])->assertOk();
        $this->assertCount(1, $onlyC1->json('rows'));
        $this->assertEquals('عميل 1', $onlyC1->json('rows.0.customer_name'));
    }

    // =========================================================
    // 4) تقرير تتبع المصدر: فلتر نوع التوزيع
    // =========================================================

    public function test_source_trace_report_filters_by_distribution_type(): void
    {
        $all = $this->getJson('/reports/data/source-trace?item_id=' . $this->itemId)->assertOk();
        $allRows = $all->json('rows');
        $this->assertNotEmpty($allRows);

        $typed = $this->getJson('/reports/data/source-trace?item_id=' . $this->itemId . '&type_id=' . $this->typeId)->assertOk();
        $this->assertCount(count($allRows), $typed->json('rows'));

        $none = $this->getJson('/reports/data/source-trace?item_id=' . $this->itemId . '&type_id=999999')->assertOk();
        $this->assertCount(0, $none->json('rows'));
    }

    // =========================================================
    // 5) ملخص التوزيع: إجماليات كل النتائج + استعلامات مجمعة
    // =========================================================

    public function test_distribution_summary_totals_cover_all_rows_with_batched_queries(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = ReportEngine::execute('distribution-summary', [
            'date_from' => '2026-12-01',
            'date_to'   => '2026-12-31',
        ]);

        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(3, $res['rows']);
        $this->assertEqualsWithDelta(8000.0, (float) $res['totals']['total_base'], 0.01);
        $this->assertLessThan(20, $queries, 'ملخص التوزيع يجب أن يستخدم استعلامات مجمعة لا N+1');
    }

    // =========================================================
    // 6) التسجيل في مركز التقارير
    // =========================================================

    public function test_new_reports_are_registered_for_report_center(): void
    {
        foreach (['distribution-remaining', 'distribution-invoices', 'distribution-profit'] as $key) {
            $this->assertTrue(ReportRegistry::has($key), "التقرير {$key} غير مسجّل");
        }

        $page = $this->get('/reports')->assertOk();
        $page->assertSee('الكميات المتبقية للتوزيع', false);
        $page->assertSee('فواتير العملاء من التوزيع', false);
        $page->assertSee('أرباح التوزيع حسب العميل', false);
    }

    // =========================================================
    // أدوات
    // =========================================================

    private function row(int $mdId, int $customerId, float $qty, float $price): array
    {
        return [
            'movement_detail_id' => $mdId,
            'customer_id'        => $customerId,
            'type_id'            => $this->typeId,
            'unit_id'            => $this->kgUnitId,
            'quantity'           => $qty,
            'sale_price'         => $price,
        ];
    }

    private function account(string $code, string $name): int
    {
        return (int) DB::table('characcount')->insertGetId([
            'accCode'    => $code,
            'accName'    => $name,
            'nature'     => 1,
            'isPostable' => 1,
            'IsActive'   => 1,
        ]);
    }

    private function createPurchase(int $supplierId, float $quantity): PurchaseInvoice
    {
        return app(PurchaseInvoiceService::class)->create([
            'invoice_date'   => '2026-12-15',
            'account_id'     => $supplierId,
            'payment_method' => PurchaseInvoice::PAYMENT_CREDIT,
            'coin_id'        => $this->currencyId,
            'warehouse_id'   => $this->warehouseId,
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
