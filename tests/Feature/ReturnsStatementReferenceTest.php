<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use App\Models\Purchases\PurchaseInvoice;
use App\Models\Sales\SalesInvoice;

/**
 * اختبار تحقق لإصلاح تعذّر إدخال البيان والمرجع في المردودات.
 *
 * يتحقق من السلسلة الكاملة بعد فتح الحقول في الواجهة:
 * 1. قبول statement/reference عند إنشاء مرتجع البيع والشراء
 * 2. قبول تعديلهما عند التحديث (بدون مسح القيم القديمة)
 * 3. إرجاعهما من API العرض (حتى تملأهما دالة التحميل في JavaScript)
 */
class ReturnsStatementReferenceTest extends TestCase
{
    use DatabaseTransactions;

    protected int $systemCurrencyId;
    protected int $supplierId;
    protected int $customerId;
    protected int $warehouseId;
    protected int $warehouseAccId;
    protected int $itemId;
    protected int $typeId;
    protected int $unitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->createTestData();
    }

    protected function createTestData(): void
    {
        $this->systemCurrencyId = DB::table('coins')->insertGetId([
            'coinsName'         => 'ريال يمني',
            'coinsCode'         => 'YER',
            'coinsExchangeRate' => 1,
            'coinsSystem'       => 1,
        ]);

        $this->supplierId = DB::table('characcount')->insertGetId([
            'accName' => 'مورد اختبار',
            'accCode' => 'S001',
        ]);

        $this->customerId = DB::table('characcount')->insertGetId([
            'accName' => 'عميل اختبار',
            'accCode' => 'C001',
        ]);

        $this->warehouseAccId = DB::table('characcount')->insertGetId([
            'accName' => 'حساب مخزن اختبار',
            'accCode' => 'W001',
        ]);

        $this->warehouseId = DB::table('stocks')->insertGetId([
            'StockName' => 'مخزن اختبار',
            'accountID' => $this->warehouseAccId,
        ]);

        $this->itemId = DB::table('items')->insertGetId([
            'itemName2' => 'صنف اختبار',
        ]);

        $this->typeId = DB::table('type')->insertGetId([
            'name' => 'نوع اختبار',
        ]);

        $this->unitId = DB::table('units')->insertGetId([
            'UnitName' => 'حبة',
        ]);

        $systemAccounts = [
            ['accCode' => '4100', 'accName' => 'المبيعات',              'nature' => 1, 'system_key' => 'sales_revenue'],
            ['accCode' => '5100', 'accName' => 'تكلفة البضاعة المباعة',  'nature' => 0, 'system_key' => 'cost_of_goods_sold'],
            ['accCode' => '4200', 'accName' => 'مردود المبيعات',         'nature' => 0, 'system_key' => 'sales_returns'],
            ['accCode' => '2300', 'accName' => 'مصاريف مشتريات مستحقة',  'nature' => 1, 'system_key' => 'AccruedPurchaseCosts'],
        ];

        foreach ($systemAccounts as $acc) {
            DB::table('characcount')->insertGetId([
                'accCode'    => $acc['accCode'],
                'accName'    => $acc['accName'],
                'accLevel'   => 2,
                'nature'     => $acc['nature'],
                'isPostable' => 1,
                'is_system'  => 1,
                'system_key' => $acc['system_key'],
            ]);
        }
    }

    protected function createPurchaseInvoice(int $quantity = 100, float $price = 100): int
    {
        $payload = [
            'invoice_number'     => 'PUR-001',
            'invoice_date'       => now()->format('Y-m-d'),
            'account_id'         => $this->supplierId,
            'payment_method'     => 1,
            'coin_id'            => $this->systemCurrencyId,
            'warehouse_id'       => $this->warehouseId,
            'exchange_rate'      => 1,
            'expenses'           => 0,
            'tax_cost'           => 0,
            'transportation'     => 0,
            'other_cost'         => 0,
            'details'            => [
                [
                    'item_id'  => $this->itemId,
                    'type_id'  => $this->typeId,
                    'unit_id'  => $this->unitId,
                    'code'     => 'CODE-01',
                    'quantity' => $quantity,
                    'price'    => $price,
                    'discount' => 0,
                ],
            ],
        ];

        $response = $this->postJson('/operation/purchases/invoicesPurch', $payload);
        $response->assertStatus(201);
        return $response->json('purchase_invoice_id');
    }

    protected function createSalesInvoice(int $quantity = 40, float $price = 150): int
    {
        $payload = [
            'invoice_number'     => 'SAL-001',
            'invoice_date'       => now()->format('Y-m-d'),
            'account_id'         => $this->customerId,
            'payment_method'     => 1,
            'coin_id'            => $this->systemCurrencyId,
            'exchange_rate'      => 1,
            'details'            => [
                [
                    'item_id'      => $this->itemId,
                    'type_id'      => $this->typeId,
                    'unit_id'      => $this->unitId,
                    'warehouse_id' => $this->warehouseId,
                    'supplier_account_id' => $this->supplierId,
                    'code'         => 'CODE-01',
                    'quantity'     => $quantity,
                    'price'        => $price,
                    'cost_price'   => 100,
                    'discount'     => 0,
                ],
            ],
        ];

        $response = $this->postJson('/operation/sales/invoices', $payload);
        $response->assertStatus(201);
        return $response->json('sales_invoice_id');
    }

    // =========================================================
    // مرتجع البيع
    // =========================================================

    public function test_01_sales_return_accepts_statement_and_reference_on_create(): void
    {
        $this->createPurchaseInvoice(100, 100);
        $salesInvoiceId = $this->createSalesInvoice(40, 150);
        $detail = SalesInvoice::with('details')->find($salesInvoiceId)->details->first();

        $payload = [
            'return_number'             => 'RET-S-001',
            'return_date'               => now()->format('Y-m-d'),
            'original_sales_invoice_id' => $salesInvoiceId,
            'account_id'                => $this->customerId,
            'payment_method'            => 1,
            'coin_id'                   => $this->systemCurrencyId,
            'exchange_rate'             => 1,
            'statement'                 => 'مرتجع جزء من فاتورة البيع رقم SAL-001',
            'reference'                 => 'REF-2024-001',
            'details'                   => [
                [
                    'sales_invoice_detail_id' => $detail->sales_invoice_detail_id,
                    'quantity'                => 15,
                    'price'                   => 150,
                    'discount'                => 0,
                ],
            ],
        ];

        $response = $this->postJson('/operation/sales/returns', $payload);
        $response->assertStatus(201);

        $returnId = $response->json('sales_return_id');

        $this->assertDatabaseHas('sales_returns', [
            'sales_return_id' => $returnId,
            'statement'       => 'مرتجع جزء من فاتورة البيع رقم SAL-001',
            'reference'       => 'REF-2024-001',
        ]);

        // API العرض يجب أن يرجعهما داخل data.header (حتى تملأهما دالة التحميل loadSalesReturn في JS)
        $show = $this->getJson("/operation/sales/returns/{$returnId}");
        $show->assertStatus(200)
            ->assertJsonPath('data.header.statement', 'مرتجع جزء من فاتورة البيع رقم SAL-001')
            ->assertJsonPath('data.header.reference', 'REF-2024-001');
    }

    public function test_02_sales_return_update_persists_new_statement_and_reference(): void
    {
        $this->createPurchaseInvoice(100, 100);
        $salesInvoiceId = $this->createSalesInvoice(40, 150);
        $detail = SalesInvoice::with('details')->find($salesInvoiceId)->details->first();

        // إنشاء ببيان ومرجع أوليين
        $payload = [
            'return_number'             => 'RET-S-002',
            'return_date'               => now()->format('Y-m-d'),
            'original_sales_invoice_id' => $salesInvoiceId,
            'account_id'                => $this->customerId,
            'payment_method'            => 1,
            'coin_id'                   => $this->systemCurrencyId,
            'exchange_rate'             => 1,
            'statement'                 => 'بيان قديم',
            'reference'                 => 'REF-OLD',
            'details'                   => [
                [
                    'sales_invoice_detail_id' => $detail->sales_invoice_detail_id,
                    'quantity'                => 10,
                    'price'                   => 150,
                    'discount'                => 0,
                ],
            ],
        ];

        $returnId = $this->postJson('/operation/sales/returns', $payload)
            ->assertStatus(201)
            ->json('sales_return_id');

        // المرتجع يُرحّل تلقائيًا عند الحفظ — نفس سير عمل الواجهة: إلغاء الترحيل ثم التعديل
        $this->postJson("/operation/sales/returns/{$returnId}/unpost")
            ->assertStatus(200);

        // تعديل ببيان ومرجع جدد (نفس ما ترسله الواجهة بعد فتح الحقول وملئها)
        $payload['statement'] = 'بيان معدّل بعد المراجعة';
        $payload['reference'] = 'REF-NEW-2024';
        $payload['details'][0]['quantity'] = 12;

        $this->putJson("/operation/sales/returns/{$returnId}", $payload)
            ->assertStatus(200);

        $this->assertDatabaseHas('sales_returns', [
            'sales_return_id' => $returnId,
            'statement'       => 'بيان معدّل بعد المراجعة',
            'reference'       => 'REF-NEW-2024',
        ]);

        $show = $this->getJson("/operation/sales/returns/{$returnId}");
        $show->assertStatus(200)
            ->assertJsonPath('data.header.statement', 'بيان معدّل بعد المراجعة')
            ->assertJsonPath('data.header.reference', 'REF-NEW-2024');
    }

    // =========================================================
    // مرتجع المشتريات
    // =========================================================

    public function test_03_purchase_return_accepts_statement_and_reference_on_create(): void
    {
        $purchaseInvoiceId = $this->createPurchaseInvoice(50, 120);
        $detail = PurchaseInvoice::with('details')->find($purchaseInvoiceId)->details->first();

        $payload = [
            'return_number'                => 'RET-P-001',
            'return_date'                  => now()->format('Y-m-d'),
            'original_purchase_invoice_id' => $purchaseInvoiceId,
            'account_id'                   => $this->supplierId,
            'payment_method'               => 1,
            'coin_id'                      => $this->systemCurrencyId,
            'warehouse_id'                 => $this->warehouseId,
            'exchange_rate'                => 1,
            'statement'                    => 'إرجاع تالف للمورد',
            'reference'                    => 'PREF-001',
            'details'                      => [
                [
                    'purchase_invoice_detail_id' => $detail->purchase_invoice_detail_id,
                    'quantity'                   => 10,
                    'price'                      => 120,
                    'discount'                   => 0,
                ],
            ],
        ];

        $response = $this->postJson('/operation/purchases/returns', $payload);
        $response->assertStatus(201);

        $returnId = $response->json('purchase_return_id');

        $this->assertDatabaseHas('purchase_returns', [
            'purchase_return_id' => $returnId,
            'statement'          => 'إرجاع تالف للمورد',
            'reference'          => 'PREF-001',
        ]);

        $show = $this->getJson("/operation/purchases/returns/{$returnId}");
        $show->assertStatus(200)
            ->assertJsonPath('header.statement', 'إرجاع تالف للمورد')
            ->assertJsonPath('header.reference', 'PREF-001');
    }

    public function test_04_purchase_return_update_persists_new_statement_and_reference(): void
    {
        $purchaseInvoiceId = $this->createPurchaseInvoice(50, 120);
        $detail = PurchaseInvoice::with('details')->find($purchaseInvoiceId)->details->first();

        $payload = [
            'return_number'                => 'RET-P-002',
            'return_date'                  => now()->format('Y-m-d'),
            'original_purchase_invoice_id' => $purchaseInvoiceId,
            'account_id'                   => $this->supplierId,
            'payment_method'               => 1,
            'coin_id'                      => $this->systemCurrencyId,
            'warehouse_id'                 => $this->warehouseId,
            'exchange_rate'                => 1,
            'statement'                    => 'بيان قديم',
            'reference'                    => 'PREF-OLD',
            'details'                      => [
                [
                    'purchase_invoice_detail_id' => $detail->purchase_invoice_detail_id,
                    'quantity'                   => 10,
                    'price'                      => 120,
                    'discount'                   => 0,
                ],
            ],
        ];

        $returnId = $this->postJson('/operation/purchases/returns', $payload)
            ->assertStatus(201)
            ->json('purchase_return_id');

        // المرتجع يُرحّل تلقائيًا عند الحفظ — نفس سير عمل الواجهة: إلغاء الترحيل ثم التعديل
        $this->postJson("/operation/purchases/returns/{$returnId}/unpost")
            ->assertStatus(200);

        $payload['statement'] = 'إرجاع معدّل بعد فحص البضاعة';
        $payload['reference'] = 'PREF-NEW-2024';
        $payload['details'][0]['quantity'] = 8;

        $this->putJson("/operation/purchases/returns/{$returnId}", $payload)
            ->assertStatus(200);

        $this->assertDatabaseHas('purchase_returns', [
            'purchase_return_id' => $returnId,
            'statement'          => 'إرجاع معدّل بعد فحص البضاعة',
            'reference'          => 'PREF-NEW-2024',
        ]);

        $show = $this->getJson("/operation/purchases/returns/{$returnId}");
        $show->assertStatus(200)
            ->assertJsonPath('header.statement', 'إرجاع معدّل بعد فحص البضاعة')
            ->assertJsonPath('header.reference', 'PREF-NEW-2024');
    }
}
