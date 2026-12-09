<?php

namespace Tests\Feature\P1;

use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Purchases\DistributionDetail;
use App\Models\Purchases\PurchaseInvoice;
use App\Models\Sales\SalesInvoice;
use App\Reports\Accounting\AccountStatementReport;
use App\Services\ChartAccountScope;
use App\Services\Inventory\InventoryService;
use App\Services\JournalEntryService;
use App\Services\Purchases\PurchaseInvoiceService;
use App\Services\Sales\SalesInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات الإصلاحات الثلاثة المعتمدة قبل المرحلة الثانية:
 *  1. فلتر كشف الحساب مع الأكواد النصية والرقمية (لا خلط بين العملاء).
 *  2. تاريخ فاتورة التوزيع = تاريخ التوزيع الفعلي لا تاريخ تنفيذ الطلب.
 *  3. ربط البيع المباشر بدفعة المصدر (lot_source_detail_id) ودعم عدة دفعات.
 */
class PrePhaseTwoFixesTest extends TestCase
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
            'accName'    => 'مورد اختبار',
            'accCode'    => 'S900',
            'isPostable' => 1,
        ]);

        $this->customerAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'عميل اختبار',
            'accCode'    => 'C900',
            'isPostable' => 1,
        ]);

        $this->customerId = DB::table('customers')->insertGetId([
            'CustomersName2' => 'عميل اختبار',
            'accountID'      => $this->customerAccountId,
        ]);

        $warehouseAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'حساب مخزن اختبار',
            'accCode'    => 'W900',
            'isPostable' => 1,
        ]);

        $this->warehouseId = DB::table('stocks')->insertGetId([
            'StockName' => 'مخزن اختبار',
            'accountID' => $warehouseAccountId,
        ]);

        foreach ([
            ['accCode' => '4100', 'accName' => 'المبيعات',             'nature' => 1, 'system_key' => 'sales_revenue'],
            ['accCode' => '5100', 'accName' => 'تكلفة البضاعة المباعة', 'nature' => 0, 'system_key' => 'cost_of_goods_sold'],
            ['accCode' => '4200', 'accName' => 'مردود المبيعات',        'nature' => 0, 'system_key' => 'sales_returns'],
            ['accCode' => '2300', 'accName' => 'مصاريف مشتريات مستحقة', 'nature' => 1, 'system_key' => 'AccruedPurchaseCosts'],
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
            'itemName2' => 'قات اختبار',
            'is_active' => 1,
        ]);

        $this->typeId = DB::table('type')->insertGetId([
            'name'      => 'نوع اختبار',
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
    // 1) فلتر كشف الحساب
    // =========================================================

    public function test_statement_filters_keep_alphanumeric_account_codes_apart(): void
    {
        [$parentId, $accOneId, $accTwoId, $accThreeId, $creditId] = $this->createCustomerChart('C9', [
            'C901', 'C902', 'C903',
        ]);

        $this->postEntryTo($accOneId, 100, $creditId, 'CUST-901');
        $this->postEntryTo($accTwoId, 200, $creditId, 'CUST-902');
        $this->postEntryTo($accThreeId, 300, $creditId, 'CUST-903');

        ChartAccountScope::flush();

        $report = app(AccountStatementReport::class);

        // كشف الحساب الأول: حركاته فقط
        $first = $report->run([
            'account_parent' => (string) $parentId,
            'account_from'   => (string) $accOneId,
            'account_to'     => (string) $accOneId,
        ]);

        $this->assertNotEmpty($first['rows']);
        $this->assertSame([$accOneId], $this->distinctAccountIds($first['rows']));
        $this->assertEqualsWithDelta(100.0, (float) $first['totals']['debit'], 0.001);

        // كشف الحساب الثاني: حركاته فقط
        $second = $report->run([
            'account_parent' => (string) $parentId,
            'account_from'   => (string) $accTwoId,
            'account_to'     => (string) $accTwoId,
        ]);

        $this->assertSame([$accTwoId], $this->distinctAccountIds($second['rows']));
        $this->assertEqualsWithDelta(200.0, (float) $second['totals']['debit'], 0.001);

        // نطاق معكوس (من C903 إلى C901) يطبع تلقائياً ويشمل الثلاثة فقط
        $swapped = $report->run([
            'account_parent' => (string) $parentId,
            'account_from'   => (string) $accThreeId,
            'account_to'     => (string) $accOneId,
        ]);

        $ids = $this->distinctAccountIds($swapped['rows']);
        sort($ids);

        $this->assertSame([$accOneId, $accTwoId, $accThreeId], $ids);
        $this->assertEqualsWithDelta(600.0, (float) $swapped['totals']['debit'], 0.001);

        // الحساب الثالث خارج النطاق الضيق لا يظهر
        $narrow = $report->run([
            'account_parent' => (string) $parentId,
            'account_from'   => (string) $accOneId,
            'account_to'     => (string) $accTwoId,
        ]);

        $narrowIds = $this->distinctAccountIds($narrow['rows']);
        sort($narrowIds);

        $this->assertSame([$accOneId, $accTwoId], $narrowIds);
    }

    public function test_statement_filters_still_work_with_numeric_account_codes(): void
    {
        [$parentId, $accOneId, $accTwoId, $accThreeId, $creditId] = $this->createCustomerChart('1103', [
            '1103001', '1103002', '1103003',
        ]);

        $this->postEntryTo($accOneId, 50, $creditId, 'NUM-1');
        $this->postEntryTo($accTwoId, 70, $creditId, 'NUM-2');
        $this->postEntryTo($accThreeId, 90, $creditId, 'NUM-3');

        ChartAccountScope::flush();

        $result = app(AccountStatementReport::class)->run([
            'account_parent' => (string) $parentId,
            'account_from'   => (string) $accOneId,
            'account_to'     => (string) $accTwoId,
        ]);

        $ids = $this->distinctAccountIds($result['rows']);
        sort($ids);

        $this->assertSame([$accOneId, $accTwoId], $ids);
        $this->assertEqualsWithDelta(120.0, (float) $result['totals']['debit'], 0.001);
    }

    // =========================================================
    // 2) تاريخ فاتورة التوزيع
    // =========================================================

    public function test_distribution_invoice_uses_distribution_date_not_request_date(): void
    {
        $purchase = app(PurchaseInvoiceService::class)->create([
            'invoice_number' => 'PINV-DATE-001',
            'invoice_date'   => '2026-11-10',
            'account_id'     => $this->supplierAccountId,
            'payment_method' => PurchaseInvoice::PAYMENT_CREDIT,
            'coin_id'        => $this->currencyId,
            'warehouse_id'   => $this->warehouseId,
            'exchange_rate'  => 1,
            'details'        => [[
                'item_id'  => $this->itemId,
                'unit_id'  => $this->unitId,
                'quantity' => 10,
                'price'    => 100,
                'discount' => 0,
            ]],
        ]);

        $lotId = (int) DB::table('inventory_movement_details')
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movements.source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
            ->where('inventory_movements.source_id', $purchase->purchase_invoice_id)
            ->value('inventory_movement_details.movement_detail_id');

        $distId = (int) $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-11-20',
            'details'           => [[
                'movement_detail_id' => $lotId,
                'customer_id'        => $this->customerId,
                'type_id'            => $this->typeId,
                'unit_id'            => $this->unitId,
                'quantity'           => 2,
                'sale_price'         => 150,
            ]],
        ])->assertOk()->json('id');

        // ملاحظة: تاريخ التوزيع (2026-11-20) يختلف عن تاريخ تنفيذ الطلب اليوم
        $this->postJson('/operation/purchases/distribution/issue-invoice', [
            'customer_id'      => $this->customerId,
            'distribution_ids' => [$distId],
            'payment_method'   => SalesInvoice::PAYMENT_CREDIT,
        ])->assertOk()->assertJsonPath('success', true);

        $invoice = SalesInvoice::query()->latest('sales_invoice_id')->firstOrFail();

        $this->assertSame('2026-11-20', $invoice->invoice_date->format('Y-m-d'));

        // القيد المحاسبي يحمل نفس تاريخ المستند
        $entryDate = DB::table('journal_entries')->where('entryID', $invoice->entryID)->value('entryDate');
        $this->assertSame('2026-11-20', substr((string) $entryDate, 0, 10));
    }

    // =========================================================
    // 3) ربط البيع المباشر بدفعة المصدر
    // =========================================================

    public function test_direct_sale_links_movement_to_source_lot(): void
    {
        $firstLot = $this->createPurchaseLot('PINV-LOT-001', 10, 100);
        $secondLot = $this->createPurchaseLot('PINV-LOT-002', 5, 120);

        $invoice = $this->createDirectSale(12, 150);

        $rows = InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_INVOICE)
            ->where('im.source_id', $invoice->sales_invoice_id)
            ->select('inventory_movement_details.*')
            ->orderBy('inventory_movement_details.movement_detail_id')
            ->get();

        // الكمية انقسمت على دفعتين: 10 من الأولى + 2 من الثانية
        $this->assertEqualsWithDelta(12.0, (float) $rows->sum('quantity'), 0.000001);

        $byLot = $rows->groupBy(fn ($r) => (int) $r->lot_source_detail_id)
            ->map(fn ($group) => (float) $group->sum('quantity'));

        $this->assertEqualsWithDelta(10.0, (float) ($byLot[$firstLot] ?? 0), 0.000001);
        $this->assertEqualsWithDelta(2.0, (float) ($byLot[$secondLot] ?? 0), 0.000001);
        $this->assertArrayNotHasKey(0, $byLot->all());
    }

    public function test_sale_cannot_exceed_available_and_remaining_lot_is_tracked(): void
    {
        $firstLot = $this->createPurchaseLot('PINV-LOT-101', 10, 100);
        $secondLot = $this->createPurchaseLot('PINV-LOT-102', 5, 120);

        $this->createDirectSale(12, 150);

        // بيع الكمية المتبقية (3) يجب أن يرتبط بالدفعة الثانية فقط
        $second = $this->createDirectSale(3, 150);

        $rows = InventoryMovementDetail::query()
            ->join('inventory_movements as im', 'im.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('im.source_type', InventoryMovement::SOURCE_SALES_INVOICE)
            ->where('im.source_id', $second->sales_invoice_id)
            ->select('inventory_movement_details.*')
            ->get();

        $this->assertEqualsWithDelta(3.0, (float) $rows->sum('quantity'), 0.000001);
        $this->assertSame($secondLot, (int) $rows->first()->lot_source_detail_id);
        $this->assertNotSame($firstLot, (int) $rows->first()->lot_source_detail_id);

        // البيع بما يتجاوز المتاح مرفوض
        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->createDirectSale(5, 150);
    }

    // =========================================================
    // أدوات
    // =========================================================

    /**
     * @param  array<int, string>  $childCodes
     * @return array{0:int, 1:int, 2:int, 3:int, 4:int}
     */
    private function createCustomerChart(string $parentCode, array $childCodes): array
    {
        $parentId = DB::table('characcount')->insertGetId([
            'accCode'    => $parentCode,
            'accName'    => 'أب عملاء ' . $parentCode,
            'nature'     => 0,
            'isPostable' => 0,
        ]);

        $ids = [];

        foreach ($childCodes as $code) {
            $ids[] = DB::table('characcount')->insertGetId([
                'accCode'    => $code,
                'accName'    => 'عميل ' . $code,
                'accParent'  => $parentId,
                'nature'     => 0,
                'isPostable' => 1,
            ]);
        }

        $creditId = DB::table('characcount')->insertGetId([
            'accCode'    => 'Z' . $parentCode,
            'accName'    => 'حساب مقابل ' . $parentCode,
            'nature'     => 1,
            'isPostable' => 1,
        ]);

        return [$parentId, $ids[0], $ids[1], $ids[2], $creditId];
    }

    private function postEntryTo(int $accountId, float $amount, int $creditAccountId, string $docNumber): void
    {
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-11-20',
            'docType'   => 'test',
            'docNumber' => $docNumber,
            'lines'     => [
                [
                    'accountID'   => $accountId,
                    'localDebit'  => $amount,
                    'localCredit' => 0,
                ],
                [
                    'accountID'   => $creditAccountId,
                    'localDebit'  => 0,
                    'localCredit' => $amount,
                ],
            ],
        ]);

        $this->assertNotNull($entryId);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, int>
     */
    private function distinctAccountIds(array $rows): array
    {
        $ids = [];

        foreach ($rows as $row) {
            $ids[(int) $row['_account_id']] = (int) $row['_account_id'];
        }

        return array_values($ids);
    }

    private function createPurchaseLot(string $number, float $quantity, float $price): int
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

        return (int) DB::table('inventory_movement_details')
            ->join('inventory_movements', 'inventory_movements.movement_id', '=', 'inventory_movement_details.movement_id')
            ->where('inventory_movements.source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
            ->where('inventory_movements.source_id', $invoice->purchase_invoice_id)
            ->value('inventory_movement_details.movement_detail_id');
    }

    private function createDirectSale(float $quantity, float $price): SalesInvoice
    {
        return app(SalesInvoiceService::class)->create([
            'invoice_date'   => '2026-11-21',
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
}
