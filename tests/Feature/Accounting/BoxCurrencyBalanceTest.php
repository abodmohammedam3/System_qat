<?php

namespace Tests\Feature\Accounting;

use App\Models\Accounting\PaymentVoucher;
use App\Services\AccountBalanceService;
use App\Services\JournalEntryService;
use App\Services\PaymentVoucherService;
use App\Services\ReceiptVoucherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات أرصدة الصناديق والعملات (11.5):
 *  - فصل الرصيد الأصلي (بعملة الصندوق) عن الرصيد المحلي (بعملة النظام)
 *  - بيانات قوائم اختيار الصناديق والبنوك
 *  - سندات الصرف والقبض بعملة الصندوق
 *  - رفض عملة سند مختلفة عن عملة الصندوق
 *  - الرصيد غير الكافي
 *  - تعديل سند مرحّل وإلغاء ترحيله
 */
class BoxCurrencyBalanceTest extends TestCase
{
    use RefreshDatabase;

    protected int $yerId;
    protected int $usdId;
    protected int $sarId;

    protected int $cashParentId;
    protected int $boxYerAccountId;
    protected int $boxUsdAccountId;
    protected int $boxSarAccountId;
    protected int $supplierAccountId;
    protected int $customerAccountId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        $this->yerId = (int) DB::table('coins')->insertGetId([
            'coinsName' => 'ريال يمني', 'coinsCode' => 'YER',
            'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1,
        ]);

        $this->usdId = (int) DB::table('coins')->insertGetId([
            'coinsName' => 'دولار أمريكي', 'coinsCode' => 'USD',
            'coinsExchangeRate' => 530, 'coinsSystem' => 0, 'is_active' => 1,
        ]);

        $this->sarId = (int) DB::table('coins')->insertGetId([
            'coinsName' => 'ريال سعودي', 'coinsCode' => 'SAR',
            'coinsExchangeRate' => 140, 'coinsSystem' => 0, 'is_active' => 1,
        ]);

        $this->cashParentId = $this->account('1000', 'الصناديق', 0, 0, null, 'cash');

        $this->boxYerAccountId = $this->account('1001', 'صندوق الريال', 0, 1, $this->cashParentId);
        $this->boxUsdAccountId = $this->account('1002', 'صندوق الدولار', 0, 1, $this->cashParentId);
        $this->boxSarAccountId = $this->account('1003', 'صندوق السعودي', 0, 1, $this->cashParentId);

        $this->supplierAccountId = $this->account('2001', 'المورد', 1, 1, null);
        $this->customerAccountId = $this->account('3001', 'العميل', 0, 1, null);

        $this->box($this->yerId, $this->boxYerAccountId, 'صندوق الريال');
        $this->box($this->usdId, $this->boxUsdAccountId, 'صندوق الدولار');
        $this->box($this->sarId, $this->boxSarAccountId, 'صندوق السعودي');
    }

    // =========================================================
    // الرصيد الأصلي مقابل المحلي
    // =========================================================

    public function test_native_and_base_balance_are_separated_per_box_currency(): void
    {
        // إيداع 100 دولار في صندوق الدولار (100 × 530 = 53,000 YER)
        $this->postUsdDeposit(100);

        $this->assertEqualsWithDelta(
            53000.0,
            AccountBalanceService::getBalance($this->boxUsdAccountId),
            0.001,
            'الرصيد المحلي محسوب بعملة النظام'
        );

        $this->assertEqualsWithDelta(
            100.0,
            AccountBalanceService::getNativeBalances([$this->boxUsdAccountId => $this->usdId])[$this->boxUsdAccountId],
            0.001,
            'الرصيد الأصلي محسوب بعملة الصندوق'
        );

        // لا تُجمع عملة أخرى في الرصيد الأصلي
        $this->assertEqualsWithDelta(
            0.0,
            AccountBalanceService::getNativeBalances([$this->boxUsdAccountId => $this->sarId])[$this->boxUsdAccountId],
            0.001
        );
    }

    public function test_pickers_return_native_balance_with_box_currency_and_base_balance(): void
    {
        $this->postUsdDeposit(100);

        foreach (['payment', 'receipt'] as $service) {
            $rows = $service === 'payment'
                ? PaymentVoucherService::getPickerData('cash', '', $this->usdId)['rows']
                : ReceiptVoucherService::getPickerData('cash', '', $this->usdId)['rows'];

            $row = collect($rows)->firstWhere('id', $this->boxUsdAccountId);

            $this->assertNotNull($row, "قائمة الاختيار ({$service}) يجب أن تعرض صندوق الدولار");

            $this->assertEquals('USD', $row['currency_code']);
            $this->assertEquals('USD', $row['balance_currency']);
            $this->assertEqualsWithDelta(100.0, (float) $row['balance'], 0.001);
            $this->assertEqualsWithDelta(53000.0, (float) $row['base_balance'], 0.001);
        }
    }

    // =========================================================
    // سند الصرف
    // =========================================================

    public function test_payment_voucher_in_box_currency_reduces_native_and_base_balance(): void
    {
        $this->postUsdDeposit(100);

        $voucher = PaymentVoucherService::create($this->paymentData(40));

        $this->assertTrue((bool) $voucher->is_posted);

        $this->assertEqualsWithDelta(60.0, $this->nativeUsd(), 0.001);
        $this->assertEqualsWithDelta(31800.0, AccountBalanceService::getBalance($this->boxUsdAccountId), 0.001);
    }

    public function test_payment_voucher_with_different_currency_than_box_is_rejected(): void
    {
        $this->postUsdDeposit(100);

        $data = $this->paymentData(1000);
        $data['coinsID'] = $this->yerId;      // صندوق بالدولار وسند بالريال
        $data['exchangeRate'] = 1;

        try {
            PaymentVoucherService::create($data);
            $this->fail('يجب رفض سند بعملة تختلف عن عملة الصندوق');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('عملة السند', $e->getMessage());
        }

        $this->assertSame(0, DB::table('payment_vouchers')->count());
        $this->assertEqualsWithDelta(100.0, $this->nativeUsd(), 0.001);
    }

    public function test_payment_voucher_exceeding_available_balance_is_rejected(): void
    {
        $this->postUsdDeposit(100);

        // 150 USD = 79,500 YER > المتاح 53,000 YER
        try {
            PaymentVoucherService::create($this->paymentData(150));
            $this->fail('يجب رفض صرف أكبر من الرصيد المتاح');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('غير كافٍ', $e->getMessage());
        }

        $this->assertSame(0, DB::table('payment_vouchers')->count());
        $this->assertEqualsWithDelta(100.0, $this->nativeUsd(), 0.001);
    }

    public function test_editing_posted_payment_voucher_recalculates_its_old_effect(): void
    {
        $this->postUsdDeposit(100);

        $voucher = PaymentVoucherService::create($this->paymentData(40));

        // إلغاء الترحيل → يرجع الرصيد 100 دولار
        PaymentVoucherService::unpost((int) $voucher->paymentID);
        $this->assertEqualsWithDelta(100.0, $this->nativeUsd(), 0.001);

        // تعديل المبلغ إلى 100 دولار: يجب أن يُحتسب مبلغ السند القديم ضمن المتاح
        PaymentVoucherService::update((int) $voucher->paymentID, ['amount' => 100]);

        $posted = PaymentVoucherService::post((int) $voucher->paymentID);

        $this->assertTrue((bool) $posted->is_posted);
        $this->assertEqualsWithDelta(0.0, $this->nativeUsd(), 0.001);
    }

    // =========================================================
    // سند القبض
    // =========================================================

    public function test_receipt_voucher_increases_native_balance_and_unpost_reverses_it(): void
    {
        $this->postUsdDeposit(100);

        $voucher = ReceiptVoucherService::create($this->receiptData(10));

        $this->assertEqualsWithDelta(110.0, $this->nativeUsd(), 0.001);
        $this->assertEqualsWithDelta(58300.0, AccountBalanceService::getBalance($this->boxUsdAccountId), 0.001);

        ReceiptVoucherService::unpost((int) $voucher->receiptID);

        $this->assertEqualsWithDelta(100.0, $this->nativeUsd(), 0.001);
        $this->assertEqualsWithDelta(53000.0, AccountBalanceService::getBalance($this->boxUsdAccountId), 0.001);
    }

    public function test_receipt_voucher_with_different_currency_than_box_is_rejected(): void
    {
        $this->postUsdDeposit(100);

        $data = $this->receiptData(1000);
        $data['coinsID'] = $this->yerId;
        $data['exchangeRate'] = 1;

        try {
            ReceiptVoucherService::create($data);
            $this->fail('يجب رفض سند قبض بعملة تختلف عن عملة الصندوق');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('عملة السند', $e->getMessage());
        }

        $this->assertSame(0, DB::table('receipt_vouchers')->count());
        $this->assertEqualsWithDelta(100.0, $this->nativeUsd(), 0.001);
    }

    public function test_base_currency_voucher_requires_exchange_rate_one(): void
    {
        $voucherData = [
            'voucherDate'          => '2026-12-01',
            'beneficiaryAccountID' => $this->supplierAccountId,
            'paymentAccountID'     => $this->boxYerAccountId,
            'coinsID'              => $this->yerId,
            'amount'               => 100,
            'exchangeRate'         => 530, // يجب أن يكون 1 لعملة النظام
            'paymentMethod'        => 2,
        ];

        try {
            PaymentVoucherService::create($voucherData);
            $this->fail('يجب رفض سعر صرف غير 1 للعملة الأساسية');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('سعر صرف العملة الأساسية', $e->getMessage());
        }
    }

    // =========================================================
    // أدوات
    // =========================================================

    private function nativeUsd(): float
    {
        return (float) AccountBalanceService::getNativeBalances(
            [$this->boxUsdAccountId => $this->usdId]
        )[$this->boxUsdAccountId];
    }

    private function postUsdDeposit(float $amountUsd): void
    {
        $local = round($amountUsd * 530, 2);

        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'DEP-' . $amountUsd,
            'lines'     => [
                [
                    'accountID'   => $this->boxUsdAccountId,
                    'coinsID'     => $this->usdId,
                    'exchangRate' => 530,
                    'debit'       => $amountUsd,
                    'credit'      => 0,
                    'localDebit'  => $local,
                    'localCredit' => 0,
                ],
                [
                    'accountID'   => $this->supplierAccountId,
                    'coinsID'     => $this->usdId,
                    'exchangRate' => 530,
                    'debit'       => 0,
                    'credit'      => $amountUsd,
                    'localDebit'  => 0,
                    'localCredit' => $local,
                ],
            ],
        ]);

        $this->assertNotNull($entryId);
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentData(float $amountUsd): array
    {
        return [
            'voucherDate'          => '2026-12-01',
            'beneficiaryAccountID' => $this->supplierAccountId,
            'paymentAccountID'     => $this->boxUsdAccountId,
            'coinsID'              => $this->usdId,
            'amount'               => $amountUsd,
            'exchangeRate'         => 530,
            'paymentMethod'        => PaymentVoucher::PAYMENT_CASH,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function receiptData(float $amountUsd): array
    {
        return [
            'voucherDate'     => '2026-12-01',
            'creditAccountID' => $this->customerAccountId,
            'debitAccountID'  => $this->boxUsdAccountId,
            'coinsID'         => $this->usdId,
            'amount'          => $amountUsd,
            'exchangeRate'    => 530,
            'paymentMethod'   => 2,
        ];
    }

    private function account(
        string $code,
        string $name,
        int $nature,
        int $postable,
        ?int $parentId = null,
        ?string $systemKey = null
    ): int {
        return (int) DB::table('characcount')->insertGetId([
            'accCode'    => $code,
            'accName'    => $name,
            'nature'     => $nature,
            'isPostable' => $postable,
            'IsActive'   => 1,
            'accParent'  => $parentId,
            'system_key' => $systemKey,
        ]);
    }

    private function box(int $coinId, int $accountId, string $name): void
    {
        DB::table('boxes')->insert([
            'coinsID'   => $coinId,
            'accountID' => $accountId,
            'boxName'   => $name,
            'is_active' => 1,
        ]);
    }
}
