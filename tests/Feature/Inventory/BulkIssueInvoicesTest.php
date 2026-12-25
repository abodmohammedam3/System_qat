<?php

namespace Tests\Feature\Inventory;

use App\Models\Purchases\PurchaseInvoice;
use App\Services\Purchases\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات المرحلة 6 (الإصدار الجماعي لفواتير العملاء):
 *  - فاتورة مستقلة لكل عميل دون تكرار عند إعادة الإرسال
 *  - فشل عميل لا يوقف بقية العملاء ويظهر في النتائج
 *  - خلط العملات لعميل واحد يفشل وحده
 *  - حساب الدفع مطلوب للطريقة النقدية/البنكية الجماعية
 */
class BulkIssueInvoicesTest extends TestCase
{
    use RefreshDatabase;

    protected int $yerId;
    protected int $usdId;
    protected int $supplierId;
    protected int $warehouseId;
    protected int $itemId;
    protected int $typeId;
    protected int $kgUnitId;
    /** @var array<int,int> */
    protected array $customerIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        $this->yerId = (int) DB::table('coins')->insertGetId([
            'coinsName' => 'ريال يمني', 'coinsCode' => 'YER',
            'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1,
        ]);

        $this->usdId = (int) DB::table('coins')->insertGetId([
            'coinsName' => 'دولار', 'coinsCode' => 'USD',
            'coinsExchangeRate' => 500, 'coinsSystem' => 0, 'is_active' => 1,
        ]);

        $this->supplierId = $this->account('S1', 'مورد أول');

        foreach ([1, 2, 3] as $i) {
            $accountId = $this->account('C' . $i, 'عميل ' . $i);
            $this->customerIds[$i] = (int) DB::table('customers')->insertGetId([
                'CustomersName2' => 'عميل ' . $i,
                'accountID'      => $accountId,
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
    }

    // =========================================================
    // 1) فاتورة لكل عميل + منع التكرار
    // =========================================================

    public function test_bulk_issue_creates_one_invoice_per_customer_without_duplicates(): void
    {
        $invoice = $this->createPurchase($this->yerId, 100);
        $mdId = $this->movementDetailId((int) $invoice->purchase_invoice_id);

        $distId = (int) $this->saveDistribution([
            $this->row($mdId, $this->customerIds[1], 10, 200),
            $this->row($mdId, $this->customerIds[2], 20, 210),
            $this->row($mdId, $this->customerIds[3], 30, 220),
        ])->assertOk()->json('id');

        $payload = [
            'distribution_ids' => [$distId],
            'customer_ids'     => array_values($this->customerIds),
            'payment_method'   => PurchaseInvoice::PAYMENT_CREDIT,
        ];

        $res = $this->postJson('/operation/purchases/distribution/issue-bulk-invoices', $payload)->assertOk();

        $res->assertJsonPath('summary.total', 3)
            ->assertJsonPath('summary.issued', 3)
            ->assertJsonPath('summary.failed', 0);

        $this->assertSame(3, DB::table('sales_invoices')->count());

        $byCustomer = collect($res->json('results'))->keyBy('customer_id');
        foreach ($this->customerIds as $cid) {
            $this->assertTrue($byCustomer[$cid]['success']);
            $this->assertNotEmpty($byCustomer[$cid]['invoice_number']);
        }

        // تفاصيل التوزيع كلها مفوترة والتوزيع أصبح مفوترًا
        $this->assertSame(
            0,
            DB::table('distribution_details')->where('distribution_id', $distId)->whereNull('sales_invoice_id')->count()
        );
        $this->assertEquals('invoiced', DB::table('distributions')->where('id', $distId)->value('status'));

        // إعادة إرسال نفس الطلب لا تنشئ فواتير جديدة
        $again = $this->postJson('/operation/purchases/distribution/issue-bulk-invoices', $payload)->assertOk();
        $again->assertJsonPath('summary.issued', 0)->assertJsonPath('summary.failed', 3);

        $this->assertSame(3, DB::table('sales_invoices')->count());
    }

    // =========================================================
    // 2) فشل عميل لا يوقف الباقين
    // =========================================================

    public function test_bulk_issue_continues_after_a_failed_customer_and_reports_results(): void
    {
        $invoice = $this->createPurchase($this->yerId, 100);
        $mdId = $this->movementDetailId((int) $invoice->purchase_invoice_id);

        $distId = (int) $this->saveDistribution([
            $this->row($mdId, $this->customerIds[1], 10, 200),
            $this->row($mdId, $this->customerIds[2], 15, 210),
        ])->assertOk()->json('id');

        // العميل 3 ليس له تفاصيل في هذا التوزيع
        $res = $this->postJson('/operation/purchases/distribution/issue-bulk-invoices', [
            'distribution_ids' => [$distId],
            'customer_ids'     => [$this->customerIds[1], $this->customerIds[3], $this->customerIds[2]],
            'payment_method'   => PurchaseInvoice::PAYMENT_CREDIT,
        ])->assertOk();

        $res->assertJsonPath('summary.total', 3)
            ->assertJsonPath('summary.issued', 2)
            ->assertJsonPath('summary.failed', 1);

        $byCustomer = collect($res->json('results'))->keyBy('customer_id');

        $this->assertTrue($byCustomer[$this->customerIds[1]]['success']);
        $this->assertTrue($byCustomer[$this->customerIds[2]]['success']);

        $this->assertFalse($byCustomer[$this->customerIds[3]]['success']);
        $this->assertStringContainsString('لا توجد تفاصيل قابلة للفوترة', $byCustomer[$this->customerIds[3]]['message']);

        $this->assertSame(2, DB::table('sales_invoices')->count());
    }

    // =========================================================
    // 3) خلط العملات يفشل لصاحب الخلط فقط
    // =========================================================

    public function test_bulk_issue_fails_mixed_currency_customer_only(): void
    {
        $yerInvoice = $this->createPurchase($this->yerId, 50);
        $usdInvoice = $this->createPurchase($this->usdId, 20);

        $yerMd = $this->movementDetailId((int) $yerInvoice->purchase_invoice_id);
        $usdMd = $this->movementDetailId((int) $usdInvoice->purchase_invoice_id);

        $distId = (int) $this->saveDistribution([
            $this->row($yerMd, $this->customerIds[1], 10, 200),
            // العميل 3 له صف بعملة YER وصف بعملة USD
            $this->row($yerMd, $this->customerIds[3], 5, 200),
            $this->row($usdMd, $this->customerIds[3], 2, 5),
        ])->assertOk()->json('id');

        $res = $this->postJson('/operation/purchases/distribution/issue-bulk-invoices', [
            'distribution_ids' => [$distId],
            'customer_ids'     => [$this->customerIds[1], $this->customerIds[3]],
            'payment_method'   => PurchaseInvoice::PAYMENT_CREDIT,
        ])->assertOk();

        $res->assertJsonPath('summary.issued', 1)->assertJsonPath('summary.failed', 1);

        $byCustomer = collect($res->json('results'))->keyBy('customer_id');
        $this->assertTrue($byCustomer[$this->customerIds[1]]['success']);
        $this->assertFalse($byCustomer[$this->customerIds[3]]['success']);
        $this->assertStringContainsString('عملات مختلفة', $byCustomer[$this->customerIds[3]]['message']);

        $this->assertSame(1, DB::table('sales_invoices')->count());
    }

    // =========================================================
    // 4) حساب الدفع مطلوب للنقدي/البنكي
    // =========================================================

    public function test_bulk_issue_requires_payment_account_for_cash_or_bank(): void
    {
        $invoice = $this->createPurchase($this->yerId, 50);
        $mdId = $this->movementDetailId((int) $invoice->purchase_invoice_id);

        $distId = (int) $this->saveDistribution([
            $this->row($mdId, $this->customerIds[1], 10, 200),
        ])->assertOk()->json('id');

        $res = $this->postJson('/operation/purchases/distribution/issue-bulk-invoices', [
            'distribution_ids' => [$distId],
            'customer_ids'     => [$this->customerIds[1]],
            'payment_method'   => 2,
        ]);

        $res->assertStatus(422);
        $this->assertStringContainsString('حساب الدفع مطلوب', (string) $res->json('message'));
        $this->assertSame(0, DB::table('sales_invoices')->count());
    }

    // =========================================================
    // أدوات
    // =========================================================

    private function saveDistribution(array $details)
    {
        return $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-12-22',
            'details'           => $details,
        ]);
    }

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

    private function createPurchase(int $coinId, float $quantity): PurchaseInvoice
    {
        return app(PurchaseInvoiceService::class)->create([
            'invoice_date'   => '2026-12-15',
            'account_id'     => $this->supplierId,
            'payment_method' => PurchaseInvoice::PAYMENT_CREDIT,
            'coin_id'        => $coinId,
            'warehouse_id'   => $this->warehouseId,
            'exchange_rate'  => $coinId === $this->usdId ? 500 : 1,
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
