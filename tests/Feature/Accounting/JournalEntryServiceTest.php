<?php

namespace Tests\Feature\Accounting;

use App\Models\Purchases\PurchaseInvoice;
use App\Services\JournalEntryService;
use App\Services\Purchases\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات التحقق المركزي من القيود المحاسبية:
 *  - توازن المحلي
 *  - اتساق المبلغ الأجنبي مع المحلي وفق سعر الصرف
 *  - تسوية فرق التقريب المحلي دون تعديل المبلغ الأجنبي
 *  - الحسابات (الوجود، النشاط، الحساب التجميعي)
 *  - العملات وسعر الصرف
 *  - إلغاء ترحيل المستند عند فشل إنشاء القيد
 */
class JournalEntryServiceTest extends TestCase
{
    use RefreshDatabase;

    protected int $yerId;
    protected int $usdId;
    protected int $debitAccountId;
    protected int $creditAccountId;
    protected int $parentAccountId;
    protected int $childAccountId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        $this->yerId = (int) DB::table('coins')->insertGetId([
            'coinsName'         => 'ريال يمني',
            'coinsCode'         => 'YER',
            'coinsExchangeRate' => 1,
            'coinsSystem'       => 1,
            'is_active'         => 1,
        ]);

        $this->usdId = (int) DB::table('coins')->insertGetId([
            'coinsName'         => 'دولار أمريكي',
            'coinsCode'         => 'USD',
            'coinsExchangeRate' => 530,
            'coinsSystem'       => 0,
            'is_active'         => 1,
        ]);

        $this->debitAccountId  = $this->account('9001', 'حساب مدين', 0, 1, 1);
        $this->creditAccountId = $this->account('9002', 'حساب دائن', 1, 1, 1);

        $this->parentAccountId = $this->account('9100', 'حساب تجميعي', 0, 0, 1);
        $this->childAccountId  = $this->account('9101', 'حساب فرعي', 0, 1, 1, $this->parentAccountId);
    }

    // =========================================================
    // الحالات الأساسية
    // =========================================================

    public function test_balanced_foreign_currency_entry_is_accepted(): void
    {
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-BAL-1',
            'lines'     => [
                $this->usdLine('debit', 100, 53000),
                $this->usdLine('credit', 100, 53000),
            ],
        ]);

        $this->assertNotNull($entryId);

        $rows = $this->lines($entryId);

        $this->assertEquals(100.0, (float) $rows[0]->debit);
        $this->assertEquals(53000.0, (float) $rows[0]->localDebit);
        $this->assertEquals(100.0, (float) $rows[1]->credit);
        $this->assertEquals(53000.0, (float) $rows[1]->localCredit);
    }

    public function test_unbalanced_local_entry_is_rejected(): void
    {
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-UNBAL-1',
            'lines'     => [
                $this->yerLine('debit', 100),
                $this->yerLine('credit', 90),
            ],
        ]);

        $this->assertNull($entryId);
        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame(0, DB::table('journal_entry_lines')->count());
    }

    // =========================================================
    // فروقات التقريب
    // =========================================================

    public function test_small_local_rounding_difference_does_not_change_foreign_amount(): void
    {
        // 100 USD × 530 = 53,000 YER؛ الفرق 0.01 YER يجب أن يُسوّى محلياً
        // فقط، ويبقى المبلغ الأجنبي 100 USD كما هو.
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-ROUND-USD',
            'lines'     => [
                $this->usdLine('debit', 100, 53000.01),
                $this->usdLine('credit', 100, 53000),
            ],
        ]);

        $this->assertNotNull($entryId);

        $rows = $this->lines($entryId);

        $this->assertEquals(100.0, (float) $rows[0]->debit, 'المبلغ الأجنبي يجب ألا يتغير بفرق محلي');
        $this->assertEquals(53000.0, (float) $rows[0]->localDebit);
        $this->assertEquals(100.0, (float) $rows[1]->credit);
        $this->assertEquals(53000.0, (float) $rows[1]->localCredit);
    }

    public function test_base_currency_rounding_keeps_foreign_equal_to_local(): void
    {
        // عملة النظام (سعر صرف = 1): القرش المحلي يساوي قرشاً أجنبياً،
        // فيُعدّل الحقلان معاً ليبقيا متساويين.
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-ROUND-YER',
            'lines'     => [
                $this->yerLine('debit', 10.01),
                $this->yerLine('credit', 10.00),
            ],
        ]);

        $this->assertNotNull($entryId);

        $rows = $this->lines($entryId);

        $this->assertEquals(10.00, (float) $rows[0]->debit);
        $this->assertEquals(10.00, (float) $rows[0]->localDebit);
        $this->assertEquals(10.00, (float) $rows[1]->credit);
        $this->assertEquals(10.00, (float) $rows[1]->localCredit);
    }

    public function test_rounding_difference_larger_than_one_cent_is_rejected(): void
    {
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-ROUND-BIG',
            'lines'     => [
                $this->yerLine('debit', 100.02),
                $this->yerLine('credit', 100.00),
            ],
        ]);

        $this->assertNull($entryId);
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    // =========================================================
    // العملة وسعر الصرف
    // =========================================================

    public function test_zero_or_negative_exchange_rate_is_rejected(): void
    {
        foreach ([0, -530] as $rate) {
            $entryId = JournalEntryService::create([
                'entryDate' => '2026-12-01',
                'docType'   => 'test',
                'docNumber' => 'T-RATE-' . $rate,
                'lines'     => [
                    [
                        'accountID'   => $this->debitAccountId,
                        'coinsID'     => $this->usdId,
                        'exchangRate' => $rate,
                        'debit'       => 100,
                        'credit'      => 0,
                        'localDebit'  => 53000,
                        'localCredit' => 0,
                    ],
                    [
                        'accountID'   => $this->creditAccountId,
                        'coinsID'     => $this->usdId,
                        'exchangRate' => $rate,
                        'debit'       => 0,
                        'credit'      => 100,
                        'localDebit'  => 0,
                        'localCredit' => 53000,
                    ],
                ],
            ]);

            $this->assertNull($entryId, 'سعر صرف غير موجب يجب أن يُرفض');
        }

        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_system_currency_requires_exchange_rate_of_one(): void
    {
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-SYS-RATE',
            'lines'     => [
                [
                    'accountID'   => $this->debitAccountId,
                    'coinsID'     => $this->yerId,
                    'exchangRate' => 530,
                    'debit'       => 100,
                    'credit'      => 0,
                    'localDebit'  => 53000,
                    'localCredit' => 0,
                ],
                [
                    'accountID'   => $this->creditAccountId,
                    'coinsID'     => $this->yerId,
                    'exchangRate' => 530,
                    'debit'       => 0,
                    'credit'      => 100,
                    'localDebit'  => 0,
                    'localCredit' => 53000,
                ],
            ],
        ]);

        $this->assertNull($entryId);
    }

    public function test_foreign_amount_inconsistent_with_local_is_rejected(): void
    {
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-MISMATCH',
            'lines'     => [
                $this->usdLine('debit', 100, 60000),
                $this->usdLine('credit', 100, 53000),
            ],
        ]);

        $this->assertNull($entryId);
    }

    public function test_missing_currency_is_rejected(): void
    {
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-NOCOIN',
            'lines'     => [
                [
                    'accountID'   => $this->debitAccountId,
                    'coinsID'     => 999999,
                    'exchangRate' => 1,
                    'debit'       => 100,
                    'credit'      => 0,
                    'localDebit'  => 100,
                    'localCredit' => 0,
                ],
                [
                    'accountID'   => $this->creditAccountId,
                    'coinsID'     => 999999,
                    'exchangRate' => 1,
                    'debit'       => 0,
                    'credit'      => 100,
                    'localDebit'  => 0,
                    'localCredit' => 100,
                ],
            ],
        ]);

        $this->assertNull($entryId);
    }

    // =========================================================
    // الحسابات
    // =========================================================

    public function test_missing_account_is_rejected(): void
    {
        $entryId = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-NOACCOUNT',
            'lines'     => [
                $this->yerLine('debit', 100, 999999),
                $this->yerLine('credit', 100),
            ],
        ]);

        $this->assertNull($entryId);
    }

    public function test_aggregating_account_is_rejected_and_leaf_child_is_accepted(): void
    {
        $rejected = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-PARENT',
            'lines'     => [
                $this->yerLine('debit', 100, $this->parentAccountId),
                $this->yerLine('credit', 100),
            ],
        ]);

        $this->assertNull($rejected, 'لا يُرحّل إلى حساب تجميعي');

        $accepted = JournalEntryService::create([
            'entryDate' => '2026-12-01',
            'docType'   => 'test',
            'docNumber' => 'T-CHILD',
            'lines'     => [
                $this->yerLine('debit', 100, $this->childAccountId),
                $this->yerLine('credit', 100),
            ],
        ]);

        $this->assertNotNull($accepted, 'الحساب الفرعي التفصيلي يجب أن يُقبل');
    }

    // =========================================================
    // فشل القيد يلغي ترحيل المستند
    // =========================================================

    public function test_failed_journal_entry_rolls_back_purchase_invoice_posting(): void
    {
        $warehouseAccountId = $this->account('W900', 'حساب مخزن اختبار', 0, 1, 1);

        $warehouseId = (int) DB::table('stocks')->insertGetId([
            'StockName' => 'مخزن اختبار',
            'accountID' => $warehouseAccountId,
            'is_active' => 1,
        ]);

        $itemId = (int) DB::table('items')->insertGetId([
            'itemName2' => 'صنف اختبار',
            'is_active' => 1,
        ]);

        $unitId = (int) DB::table('units')->insertGetId([
            'UnitName'          => 'كيلو',
            'conversion_factor' => 1000,
            'unit_type'         => 'weight',
            'is_active'         => 1,
        ]);

        $failed = false;

        try {
            app(PurchaseInvoiceService::class)->create([
                'invoice_date'   => '2026-12-01',
                'account_id'     => $this->parentAccountId, // حساب تجميعي → فشل القيد
                'payment_method' => PurchaseInvoice::PAYMENT_CREDIT,
                'coin_id'        => $this->yerId,
                'warehouse_id'   => $warehouseId,
                'exchange_rate'  => 1,
                'details'        => [[
                    'item_id'  => $itemId,
                    'unit_id'  => $unitId,
                    'quantity' => 10,
                    'price'    => 100,
                    'discount' => 0,
                ]],
            ]);
        } catch (\Throwable $e) {
            $failed = true;
        }

        $this->assertTrue($failed, 'ترحيل فاتورة بحساب غير صالح يجب أن يفشل');
        $this->assertSame(0, DB::table('purchase_invoices')->count(), 'لا يجوز بقاء الفاتورة بلا قيد');
        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame(0, DB::table('inventory_movements')->count());
        $this->assertSame(0, DB::table('inventory_movement_details')->count());
    }

    // =========================================================
    // أدوات
    // =========================================================

    private function account(
        string $code,
        string $name,
        int $nature,
        int $postable,
        int $active,
        ?int $parentId = null
    ): int {
        return (int) DB::table('characcount')->insertGetId([
            'accCode'    => $code,
            'accName'    => $name,
            'nature'     => $nature,
            'isPostable' => $postable,
            'IsActive'   => $active,
            'accParent'  => $parentId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function usdLine(string $side, float $foreign, float $local): array
    {
        $isDebit = $side === 'debit';

        return [
            'accountID'   => $isDebit ? $this->debitAccountId : $this->creditAccountId,
            'coinsID'     => $this->usdId,
            'exchangRate' => 530,
            'debit'       => $isDebit ? $foreign : 0,
            'credit'      => $isDebit ? 0 : $foreign,
            'localDebit'  => $isDebit ? $local : 0,
            'localCredit' => $isDebit ? 0 : $local,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function yerLine(string $side, float $amount, ?int $accountID = null): array
    {
        $isDebit = $side === 'debit';

        return [
            'accountID'   => $accountID ?? ($isDebit ? $this->debitAccountId : $this->creditAccountId),
            'coinsID'     => $this->yerId,
            'exchangRate' => 1,
            'debit'       => $isDebit ? $amount : 0,
            'credit'      => $isDebit ? 0 : $amount,
            'localDebit'  => $isDebit ? $amount : 0,
            'localCredit' => $isDebit ? 0 : $amount,
        ];
    }

    private function lines(int $entryId)
    {
        return DB::table('journal_entry_lines')
            ->where('entryID', $entryId)
            ->orderBy('entryLineID')
            ->get();
    }
}
