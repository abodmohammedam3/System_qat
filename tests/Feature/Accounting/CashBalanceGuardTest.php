<?php

namespace Tests\Feature\Accounting;

use App\Models\Purchases\PurchaseInvoice;
use App\Services\JournalEntryService;
use App\Services\Purchases\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات حارس رصيد الدفع النقدي (المرحلة الأولى):
 *  - فاتورة شراء نقدية بصندوق رصيده صفر تُرفض ولا تُرحَّل
 *  - فاتورة شراء نقدية بصندوق له رصيد كافٍ تُرحَّل ويُخصم المبلغ
 *  - مرتجع بيع نقدي بصندوق رصيده صفر يُرفض، ويُقبل بعد إيداع الرصيد
 */
class CashBalanceGuardTest extends TestCase
{
    use RefreshDatabase;

    protected int $currencyId;
    protected int $supplierId;
    protected int $customerId;
    protected int $boxAccountId;
    protected int $warehouseId;
    protected int $itemId;
    protected int $unitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        $this->currencyId = (int) DB::table('coins')->insertGetId([
            'coinsName' => 'ريال يمني', 'coinsCode' => 'YER',
            'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1,
        ]);

        $this->supplierId = $this->account('S001', 'مورد اختبار', 1, null);
        $this->customerId = $this->account('C001', 'عميل اختبار', 0, null);
        $this->boxAccountId = $this->account('1001', 'الصندوق الرئيسي', 0, null);

        $warehouseAccount = $this->account('W001', 'حساب مخزن اختبار', 0, null);

        $this->warehouseId = (int) DB::table('stocks')->insertGetId([
            'StockName' => 'مخزن اختبار',
            'accountID' => $warehouseAccount,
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
            'itemName2' => 'قات اختبار',
            'is_active' => 1,
        ]);

        $this->unitId = (int) DB::table('units')->insertGetId([
            'UnitName'          => 'كيلو',
            'conversion_factor' => 1000,
            'unit_type'         => 'weight',
            'is_active'         => 1,
        ]);

        DB::table('type')->insert([
            'name'      => 'أميال',
            'is_active' => 1,
        ]);
    }

    // =========================================================
    // فاتورة الشراء النقدية
    // =========================================================

    public function test_cash_purchase_invoice_is_rejected_when_box_is_empty(): void
    {
        $service = app(PurchaseInvoiceService::class);

        try {
            $service->create($this->purchaseData(10, 100, 2));
            $this->fail('يجب رفض فاتورة شراء نقدية بصندوق رصيده صفر');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('رصيد حساب الدفع', $e->getMessage());
            $this->assertStringContainsString('غير كافٍ', $e->getMessage());
            $this->assertStringContainsString('فاتورة الشراء', $e->getMessage());
        }

        $this->assertSame(0, DB::table('purchase_invoices')->count());
        $this->assertSame(0, DB::table('inventory_movements')->count());
    }

    public function test_cash_purchase_invoice_is_posted_when_box_has_enough_balance(): void
    {
        $this->depositToBox(20000);

        $invoice = app(PurchaseInvoiceService::class)->create($this->purchaseData(10, 100, 2));

        $this->assertTrue($invoice->isPosted());
        $this->assertEqualsWithDelta(19000.0, $this->boxBalance(), 0.01);
    }

    // =========================================================
    // مرتجع البيع النقدي
    // =========================================================

    public function test_cash_sales_return_is_rejected_when_box_is_empty_and_accepted_after_deposit(): void
    {
        $this->createCreditPurchase(100, 100);

        $salesInvoiceId = (int) $this->postJson('/operation/sales/invoices', [
            'invoice_number' => 'SAL-001',
            'invoice_date'   => now()->format('Y-m-d'),
            'account_id'     => $this->customerId,
            'payment_method' => 1,
            'coin_id'        => $this->currencyId,
            'exchange_rate'  => 1,
            'details'        => [[
                'item_id'             => $this->itemId,
                'type_id'             => $this->typeRowId(),
                'unit_id'             => $this->unitId,
                'warehouse_id'        => $this->warehouseId,
                'supplier_account_id' => $this->supplierId,
                'code'                => 'CODE-01',
                'quantity'            => 40,
                'price'               => 150,
                'cost_price'          => 100,
                'discount'            => 0,
            ]],
        ])->assertStatus(201)->json('sales_invoice_id');

        $detailId = (int) DB::table('sales_invoice_details')
            ->where('sales_invoice_id', $salesInvoiceId)
            ->value('sales_invoice_detail_id');

        $returnPayload = [
            'return_number'             => 'RET-S-001',
            'return_date'               => now()->format('Y-m-d'),
            'original_sales_invoice_id' => $salesInvoiceId,
            'account_id'                => $this->customerId,
            'payment_method'            => 2,
            'payment_account_id'        => $this->boxAccountId,
            'coin_id'                   => $this->currencyId,
            'exchange_rate'             => 1,
            'details'                   => [[
                'sales_invoice_detail_id' => $detailId,
                'quantity'                => 10,
                'price'                   => 150,
                'discount'                => 0,
            ]],
        ];

        // صندوق فارغ: يجب الرفض برسالة واضحة
        $res = $this->postJson('/operation/sales/returns', $returnPayload);
        $res->assertStatus(422);
        $this->assertStringContainsString('رصيد حساب الدفع', (string) $res->json('message'));
        $this->assertSame(0, DB::table('sales_returns')->count());

        // بعد الإيداع: يجب القبول
        $this->depositToBox(10000);

        $this->postJson('/operation/sales/returns', $returnPayload)->assertStatus(201);
        $this->assertSame(1, DB::table('sales_returns')->count());
        $this->assertEqualsWithDelta(8500.0, $this->boxBalance(), 0.01);
    }

    // =========================================================
    // أدوات
    // =========================================================

    private function account(string $code, string $name, int $nature, ?string $systemKey): int
    {
        return (int) DB::table('characcount')->insertGetId([
            'accCode'    => $code,
            'accName'    => $name,
            'accLevel'   => 2,
            'nature'     => $nature,
            'isPostable' => 1,
            'IsActive'   => 1,
            'system_key' => $systemKey,
        ]);
    }

    private function typeRowId(): int
    {
        return (int) DB::table('type')->value('id');
    }

    private function purchaseData(float $quantity, float $price, int $paymentMethod): array
    {
        return [
            'invoice_date'       => now()->format('Y-m-d'),
            'account_id'         => $this->supplierId,
            'payment_method'     => $paymentMethod,
            'payment_account_id' => $paymentMethod === PurchaseInvoice::PAYMENT_CREDIT
                ? null
                : $this->boxAccountId,
            'coin_id'            => $this->currencyId,
            'warehouse_id'       => $this->warehouseId,
            'exchange_rate'      => 1,
            'expenses'           => 0,
            'tax_cost'           => 0,
            'transportation'     => 0,
            'other_cost'         => 0,
            'details'            => [[
                'item_id'  => $this->itemId,
                'unit_id'  => $this->unitId,
                'quantity' => $quantity,
                'price'    => $price,
                'discount' => 0,
            ]],
        ];
    }

    private function createCreditPurchase(float $quantity, float $price): PurchaseInvoice
    {
        return app(PurchaseInvoiceService::class)->create(
            $this->purchaseData($quantity, $price, PurchaseInvoice::PAYMENT_CREDIT)
        );
    }

    private function depositToBox(float $amount): void
    {
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'DEP-' . $amount,
            'lines'     => [
                [
                    'accountID'   => $this->boxAccountId,
                    'coinsID'     => $this->currencyId,
                    'exchangRate' => 1,
                    'debit'       => $amount,
                    'credit'      => 0,
                    'localDebit'  => $amount,
                    'localCredit' => 0,
                ],
                [
                    'accountID'   => $this->supplierId,
                    'coinsID'     => $this->currencyId,
                    'exchangRate' => 1,
                    'debit'       => 0,
                    'credit'      => $amount,
                    'localDebit'  => 0,
                    'localCredit' => $amount,
                ],
            ],
        ]);

        $this->assertNotNull($entryId);
    }

    private function boxBalance(): float
    {
        return \App\Services\AccountBalanceService::getBalance($this->boxAccountId);
    }
}
