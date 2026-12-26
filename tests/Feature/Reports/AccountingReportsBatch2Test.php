<?php

namespace Tests\Feature\Reports;

use App\Reports\ReportEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات الدفعة الثانية من مركز التقارير:
 *  - ميزان المراجعة: افتتاحي + حركة الفترة + ختامي
 *  - دفتر الأستاذ: فلتر الحساب + الرصيد التراكمي
 *  - السندات: فلتر الحساب + عمود العملة
 *  - الأرباح والخسائر: من القيود المحاسبية فقط (لا مسودات)
 *  - كشف الحساب: الإجماليات لا تكرر رصيد أول المدة
 */
class AccountingReportsBatch2Test extends TestCase
{
    use RefreshDatabase;

    protected int $coinId;
    protected int $cashId;
    protected int $capitalId;
    protected int $salesId;
    protected int $salesReturnsId;
    protected int $cogsId;
    protected int $salariesId;
    protected int $supplierId;
    protected int $inventoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        $this->coinId = (int) DB::table('coins')->insertGetId([
            'coinsName' => 'ريال يمني', 'coinsCode' => 'YER',
            'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1,
        ]);

        $assets    = $this->acc('1000', 'الأصول', null, 0, 'assets');
        $this->cashId = $this->acc('1101', 'الصندوق', $assets, 0);
        $this->inventoryId = $this->acc('1104', 'المخزون', $assets, 0);
        $this->supplierId = $this->acc('2101', 'الموردون', $assets, 0);
        $this->capitalId = $this->acc('3101', 'رأس المال', $assets, 1);

        $revenues = $this->acc('4000', 'الإيرادات', null, 1, 'revenues');
        $this->salesId = $this->acc('4101', 'إيرادات المبيعات', $revenues, 1, 'sales_revenue');
        $this->salesReturnsId = $this->acc('4201', 'مردودات المبيعات', $revenues, 0, 'sales_returns');

        $expenses = $this->acc('5000', 'المصروفات', null, 0, 'expenses');
        $costOfSales = $this->acc('5100', 'تكلفة المبيعات', $expenses, 0, 'cost_of_sales');
        $this->cogsId = $this->acc('5101', 'تكلفة البضاعة المباعة', $costOfSales, 0, 'cost_of_goods_sold');
        $operating = $this->acc('5200', 'المصروفات التشغيلية', $expenses, 0, 'operating_expenses');
        $this->salariesId = $this->acc('5201', 'الرواتب والأجور', $operating, 0, 'salaries_wages');
    }

    // =========================================================
    // 1) ميزان المراجعة
    // =========================================================

    public function test_trial_balance_shows_opening_movements_and_closing(): void
    {
        // قبل الفترة: 1000 صندوق / رأس مال
        $this->postEntry('2026-01-05', [
            [$this->cashId, 1000, 0],
            [$this->capitalId, 0, 1000],
        ]);

        // خلال الفترة: بيع نقدي 300 + مصروف رواتب 100
        $this->postEntry('2026-02-10', [
            [$this->cashId, 300, 0],
            [$this->salesId, 0, 300],
        ]);
        $this->postEntry('2026-02-15', [
            [$this->salariesId, 100, 0],
            [$this->cashId, 0, 100],
        ]);

        $result = ReportEngine::execute('trial-balance', [
            'date_from' => '2026-02-01',
            'date_to'   => '2026-02-28',
        ]);

        $rows = collect($result['rows'])->keyBy('id');

        $cash = $rows[$this->cashId];
        $this->assertEqualsWithDelta(1000.0, (float) $cash['opening_debit'], 0.01);
        $this->assertEqualsWithDelta(300.0, (float) $cash['debit'], 0.01);
        $this->assertEqualsWithDelta(100.0, (float) $cash['credit'], 0.01);
        $this->assertEqualsWithDelta(1200.0, (float) $cash['closing_debit'], 0.01);

        $capital = $rows[$this->capitalId];
        $this->assertEqualsWithDelta(1000.0, (float) $capital['opening_credit'], 0.01);
        $this->assertEqualsWithDelta(1000.0, (float) $capital['closing_credit'], 0.01);

        $sales = $rows[$this->salesId];
        $this->assertEqualsWithDelta(300.0, (float) $sales['credit'], 0.01);
        $this->assertEqualsWithDelta(300.0, (float) $sales['closing_credit'], 0.01);

        $salaries = $rows[$this->salariesId];
        $this->assertEqualsWithDelta(100.0, (float) $salaries['debit'], 0.01);
        $this->assertEqualsWithDelta(100.0, (float) $salaries['closing_debit'], 0.01);

        // التوازن: مدين = دائن في الحركة والافتتاحي والختامي
        $this->assertEqualsWithDelta($result['totals']['debit'], $result['totals']['credit'], 0.01);
        $this->assertEqualsWithDelta(400.0, (float) $result['totals']['debit'], 0.01);
        $this->assertEqualsWithDelta($result['totals']['opening_debit'], $result['totals']['opening_credit'], 0.01);
        $this->assertEqualsWithDelta($result['totals']['closing_debit'], $result['totals']['closing_credit'], 0.01);
    }

    // =========================================================
    // 2) دفتر الأستاذ: فلتر الحساب + الرصيد التراكمي
    // =========================================================

    public function test_general_ledger_filters_account_and_shows_running_balance(): void
    {
        $this->postEntry('2026-01-05', [
            [$this->cashId, 1000, 0],
            [$this->capitalId, 0, 1000],
        ]);
        $this->postEntry('2026-02-10', [
            [$this->cashId, 300, 0],
            [$this->salesId, 0, 300],
        ]);
        $this->postEntry('2026-02-15', [
            [$this->salariesId, 100, 0],
            [$this->cashId, 0, 100],
        ]);

        $result = ReportEngine::execute('general-ledger', [
            'date_from'  => '2026-01-01',
            'date_to'    => '2026-02-28',
            'account_id' => (string) $this->cashId,
        ]);

        $this->assertCount(3, $result['rows']);
        $this->assertEqualsWithDelta(1000.0, (float) $result['rows'][0]['balance'], 0.01);
        $this->assertEqualsWithDelta(1300.0, (float) $result['rows'][1]['balance'], 0.01);
        $this->assertEqualsWithDelta(1200.0, (float) $result['rows'][2]['balance'], 0.01);

        $this->assertEqualsWithDelta(1300.0, (float) $result['totals']['debit'], 0.01);
        $this->assertEqualsWithDelta(100.0, (float) $result['totals']['credit'], 0.01);

        // كل الصفوف تخص الحساب المحدد
        foreach ($result['rows'] as $row) {
            $this->assertStringContainsString('الصندوق', $row['account']);
        }
    }

    // =========================================================
    // 3) السندات: فلتر الحساب + عمود العملة
    // =========================================================

    public function test_vouchers_filter_by_account_and_show_currency(): void
    {
        $customerId = $this->acc('1103', 'العملاء', null, 0);

        DB::table('receipt_vouchers')->insert([
            'voucherNumber'  => 'RC-001',
            'voucherDate'    => '2026-03-01',
            'debitAccountID' => $this->cashId,
            'creditAccountID'=> $customerId,
            'coinsID'        => $this->coinId,
            'amount'         => 500,
            'exchangeRate'   => 1,
            'localAmount'    => 500,
            'paymentMethod'  => 1,
        ]);

        DB::table('payment_vouchers')->insert([
            'voucherNumber'         => 'PV-001',
            'voucherDate'           => '2026-03-02',
            'beneficiaryAccountID'  => $this->supplierId,
            'paymentAccountID'      => $this->cashId,
            'coinsID'               => $this->coinId,
            'amount'                => 200,
            'exchangeRate'          => 1,
            'localAmount'           => 200,
            'paymentMethod'         => 1,
        ]);

        $byCash = ReportEngine::execute('vouchers', [
            'date_from'  => '2026-03-01',
            'date_to'    => '2026-03-31',
            'account_id' => (string) $this->cashId,
        ]);

        $this->assertCount(2, $byCash['rows']);
        $this->assertEqualsWithDelta(700.0, (float) $byCash['totals']['local_amount'], 0.01);
        foreach ($byCash['rows'] as $row) {
            $this->assertSame('YER', $row['currency']);
        }

        // فلتر حساب المورد: سند الصرف فقط
        $bySupplier = ReportEngine::execute('vouchers', [
            'date_from'  => '2026-03-01',
            'date_to'    => '2026-03-31',
            'account_id' => (string) $this->supplierId,
        ]);

        $this->assertCount(1, $bySupplier['rows']);
        $this->assertSame('PV-001', $bySupplier['rows'][0]['voucher_no']);
    }

    // =========================================================
    // 4) الأرباح والخسائر من القيود
    // =========================================================

    public function test_profit_loss_is_built_from_journal_entries_only(): void
    {
        // مبيعات 1000
        $this->postEntry('2026-02-01', [
            [$this->cashId, 1000, 0],
            [$this->salesId, 0, 1000],
        ]);
        // مرتجع مبيعات 100
        $this->postEntry('2026-02-02', [
            [$this->salesReturnsId, 100, 0],
            [$this->cashId, 0, 100],
        ]);
        // تكلفة مبيعات 400
        $this->postEntry('2026-02-03', [
            [$this->cogsId, 400, 0],
            [$this->inventoryId, 0, 400],
        ]);
        // مصروف رواتب 150
        $this->postEntry('2026-02-04', [
            [$this->salariesId, 150, 0],
            [$this->cashId, 0, 150],
        ]);

        // فاتورة بيع غير مرحّلة (بلا قيد) يجب ألا تدخل في القائمة
        DB::table('sales_invoices')->insert([
            'invoice_number'  => 'UNPOSTED-1',
            'invoice_date'    => '2026-02-10',
            'account_id'      => $this->cashId,
            'payment_method'  => 1,
            'coin_id'         => $this->coinId,
            'items_total'     => 9999,
            'discount_total'  => 0,
        ]);

        $result = ReportEngine::execute('profit-loss', [
            'date_from' => '2026-02-01',
            'date_to'   => '2026-02-28',
        ]);

        $this->assertEqualsWithDelta(900.0, (float) $result['totals']['net_revenue'], 0.01);
        $this->assertEqualsWithDelta(400.0, (float) $result['totals']['net_cogs'], 0.01);
        $this->assertEqualsWithDelta(500.0, (float) $result['totals']['gross_profit'], 0.01);
        $this->assertEqualsWithDelta(150.0, (float) $result['totals']['expenses'], 0.01);
        $this->assertEqualsWithDelta(350.0, (float) $result['totals']['net_profit'], 0.01);

        $lines = collect($result['rows']);
        $salesRow = $lines->firstWhere('line', '4101 - إيرادات المبيعات');
        $returnsRow = $lines->firstWhere('line', '4201 - مردودات المبيعات');

        $this->assertNotNull($salesRow);
        $this->assertEqualsWithDelta(1000.0, (float) $salesRow['amount'], 0.01);
        $this->assertNotNull($returnsRow);
        $this->assertEqualsWithDelta(-100.0, (float) $returnsRow['amount'], 0.01);
    }

    // =========================================================
    // 5) كشف الحساب: الإجماليات لا تكرر الافتتاحي
    // =========================================================

    public function test_account_statement_totals_exclude_opening_row(): void
    {
        $parent = $this->acc('1100', 'الصناديق', null, 0);

        // نحوّل حساب الصندوق ليكون ابناً للحساب الرئيسي للاختبار
        DB::table('characcount')->where('accountID', $this->cashId)->update(['accParent' => $parent]);

        $this->postEntry('2026-01-01', [
            [$this->cashId, 1000, 0],
            [$this->capitalId, 0, 1000],
        ]);
        $this->postEntry('2026-02-10', [
            [$this->cashId, 500, 0],
            [$this->salesId, 0, 500],
        ]);
        $this->postEntry('2026-02-15', [
            [$this->salariesId, 300, 0],
            [$this->cashId, 0, 300],
        ]);

        $result = ReportEngine::execute('account-statement', [
            'account_parent' => (string) $parent,
            'account_from'   => (string) $this->cashId,
            'account_to'     => (string) $this->cashId,
            'date_from'      => '2026-02-01',
            'date_to'        => '2026-02-28',
        ]);

        $this->assertSame('opening', $result['rows'][0]['doc_type']);
        $this->assertEqualsWithDelta(1000.0, (float) $result['rows'][0]['balance'], 0.01);

        $this->assertEqualsWithDelta(500.0, (float) $result['totals']['debit'], 0.01);
        $this->assertEqualsWithDelta(300.0, (float) $result['totals']['credit'], 0.01);
        $this->assertEqualsWithDelta(1200.0, (float) $result['totals']['balance'], 0.01);
    }

    // =========================================================
    // أدوات
    // =========================================================

    private function acc(string $code, string $name, ?int $parent, int $nature, ?string $systemKey = null): int
    {
        return (int) DB::table('characcount')->insertGetId([
            'accCode'    => $code,
            'accName'    => $name,
            'accParent'  => $parent,
            'accLevel'   => $parent ? 2 : 1,
            'nature'     => $nature,
            'isPostable' => 1,
            'IsActive'   => 1,
            'system_key' => $systemKey,
        ]);
    }

    /**
     * قيد يومية متوازن: كل سطر [accountID, debit, credit].
     */
    private function postEntry(string $date, array $lines): int
    {
        $total = 0.0;
        foreach ($lines as [, $d]) {
            $total += (float) $d;
        }

        $entryId = (int) DB::table('journal_entries')->insertGetId([
            'entryNo'     => (string) (DB::table('journal_entries')->count() + 1),
            'entryDate'   => $date,
            'docType'     => 'قيد يومية',
            'docNumber'   => 'J-' . $date,
            'description2'=> 'قيد اختبار',
            'totalAmount' => $total,
        ]);

        foreach ($lines as [$accountId, $debit, $credit]) {
            DB::table('journal_entry_lines')->insert([
                'entryID'     => $entryId,
                'accountID'   => $accountId,
                'coinsID'     => $this->coinId,
                'exchangRate' => 1,
                'debit'       => $debit,
                'credit'      => $credit,
                'localDebit'  => $debit,
                'localCredit' => $credit,
            ]);
        }

        return $entryId;
    }
}
