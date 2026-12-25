<?php

namespace Tests\Feature\Inventory;

use App\Models\Purchases\PurchaseInvoice;
use App\Services\Purchases\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات المرحلة 5 (تطوير شاشة التوزيع):
 *  - توزيع عدة عملاء في حفظ واحد + توزيع متكرر لنفس العميل/الصنف
 *  - الحفاظ على مصدر كل كمية (فاتورة/مورد) مهما كان ترتيب الصفوف
 *  - الحساب الخادمي للكميات (تجاهل quantity_base المرسل من الواجهة)
 *  - رفض تجاوز المتاح (مع حجز سابق أوبدون)
 *  - إلزام النوع والوحدة
 */
class DistributionMultiCustomerTest extends TestCase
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
    // 1) عدة عملاء + تكرار لنفس العميل + الحساب الخادمي
    // =========================================================

    public function test_multiple_customers_and_repeated_rows_are_saved_with_server_quantities(): void
    {
        $invoice = $this->createPurchase($this->supplierAId, 100);
        $mdId = $this->movementDetailId((int) $invoice->purchase_invoice_id);

        $res = $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-12-20',
            'details' => [
                $this->row($mdId, $this->customerIds[1], 10, 200),
                // كمية أساس مرسلة من الواجهة يجب تجاهلها (الخادم يحسبها)
                $this->row($mdId, $this->customerIds[2], 20, 210) + ['quantity_base' => 1],
                // توزيع متكرر لنفس العميل والصنف
                $this->row($mdId, $this->customerIds[1], 5, 190),
                $this->row($mdId, $this->customerIds[3], 25, 220),
            ],
        ])->assertOk();

        $distId = (int) $res->json('id');

        $details = DB::table('distribution_details')->where('distribution_id', $distId)->get();

        $this->assertCount(4, $details);
        $this->assertEqualsWithDelta(60.0, (float) $details->sum('quantity_base'), 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $details->where('customer_id', $this->customerIds[2])->sum('quantity_base'), 0.001);
        $this->assertEqualsWithDelta(15.0, (float) $details->where('customer_id', $this->customerIds[1])->sum('quantity_base'), 0.001);

        foreach ($details as $d) {
            $this->assertEquals((int) $invoice->purchase_invoice_id, (int) $d->purchase_invoice_id);
            $this->assertEquals($mdId, (int) $d->movement_detail_id);
        }

        // الواجهة ترى المتبقي الصحيح بعد التوزيع + بيانات مصدر الفاتورة
        $items = $this->getJson("/operation/purchases/distribution/invoices/{$invoice->purchase_invoice_id}/items")->assertOk();
        $this->assertEqualsWithDelta(40.0, (float) $items->json('data.0.available'), 0.001);
        $this->assertEquals('YER', $items->json('invoice.currency_code'));
        $this->assertNotEmpty($items->json('invoice.warehouse'));
    }

    // =========================================================
    // 2) ترتيب الصفوف غير مرتب + الحفاظ على مصدر كل كمية
    // =========================================================

    public function test_unsorted_rows_preserve_invoice_and_supplier_source(): void
    {
        $invA = $this->createPurchase($this->supplierAId, 30);
        $invB = $this->createPurchase($this->supplierBId, 40);

        $mdA = $this->movementDetailId((int) $invA->purchase_invoice_id);
        $mdB = $this->movementDetailId((int) $invB->purchase_invoice_id);

        // ترتيب مقصود: فاتورة B ثم A ثم B
        $res = $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-12-21',
            'details' => [
                $this->row($mdB, $this->customerIds[1], 15, 300),
                $this->row($mdA, $this->customerIds[1], 10, 250),
                $this->row($mdB, $this->customerIds[2], 5, 310),
            ],
        ])->assertOk();

        $rows = DB::table('distribution_details')
            ->where('distribution_id', (int) $res->json('id'))
            ->get();

        $this->assertCount(3, $rows);

        foreach ($rows as $r) {
            $expectedInvoice = (int) $r->movement_detail_id === $mdB
                ? (int) $invB->purchase_invoice_id
                : (int) $invA->purchase_invoice_id;
            $this->assertEquals($expectedInvoice, (int) $r->purchase_invoice_id);
        }

        $this->assertEqualsWithDelta(20.0, (float) $rows->where('movement_detail_id', $mdB)->sum('quantity_base'), 0.001);
        $this->assertEqualsWithDelta(10.0, (float) $rows->where('movement_detail_id', $mdA)->sum('quantity_base'), 0.001);
    }

    // =========================================================
    // 3) منع تجاوز المتاح (مع حجز سابق أو داخل نفس الطلب)
    // =========================================================

    public function test_over_allocation_is_rejected_with_existing_reservation(): void
    {
        $invoice = $this->createPurchase($this->supplierAId, 100);
        $mdId = $this->movementDetailId((int) $invoice->purchase_invoice_id);

        $this->save([$this->row($mdId, $this->customerIds[1], 60, 200)])->assertOk();

        // طلب ثانٍ يتجاوز المتبقي (40)
        $second = $this->save([$this->row($mdId, $this->customerIds[2], 50, 200)]);
        $second->assertStatus(422);
        $this->assertStringContainsString('الكمية المتاحة', (string) $second->json('message'));
        $this->assertSame(1, DB::table('distributions')->count());

        // صفوف متجاوزة داخل نفس الطلب (30 + 30 > 40)
        $third = $this->save([
            $this->row($mdId, $this->customerIds[2], 30, 200),
            $this->row($mdId, $this->customerIds[3], 30, 200),
        ]);
        $third->assertStatus(422);
        $this->assertSame(1, DB::table('distributions')->count());

        // استهلاك المتبقي بالكامل ثم رفض أي كمية إضافية
        $this->save([$this->row($mdId, $this->customerIds[2], 40, 200)])->assertOk();

        $last = $this->save([$this->row($mdId, $this->customerIds[3], 1, 200)]);
        $last->assertStatus(422);
        $this->assertSame(2, DB::table('distributions')->count());
    }

    // =========================================================
    // 4) إلزام النوع والوحدة على الخادم
    // =========================================================

    public function test_type_is_required_and_invalid_unit_is_rejected(): void
    {
        $invoice = $this->createPurchase($this->supplierAId, 50);
        $mdId = $this->movementDetailId((int) $invoice->purchase_invoice_id);

        $row = $this->row($mdId, $this->customerIds[1], 5, 200);
        unset($row['type_id']);

        $res = $this->save([$row]);
        $res->assertStatus(422)->assertJsonValidationErrors('details.0.type_id');

        $row = $this->row($mdId, $this->customerIds[1], 5, 200);
        $row['unit_id'] = 999999;

        $res = $this->save([$row]);
        $res->assertStatus(422)->assertJsonValidationErrors('details.0.unit_id');

        $this->assertSame(0, DB::table('distributions')->count());
        $this->assertSame(0, DB::table('distribution_details')->count());
    }

    // =========================================================
    // أدوات
    // =========================================================

    private function save(array $details)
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
