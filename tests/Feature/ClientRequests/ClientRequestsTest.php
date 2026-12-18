<?php

namespace Tests\Feature\ClientRequests;

use App\Reports\Accounting\AccountStatementReport;
use App\Reports\Accounting\GeneralLedgerReport;
use App\Services\ChartAccountScope;
use App\Services\Dashboard\DashboardService;
use App\Services\DocumentNumbering;
use App\Http\Controllers\accounting\CharAccountController;
use App\Http\Controllers\accounting\CoinController;
use App\Models\Accounting\CharAccount;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * اختبارات الطلبات الجديدة (1، 4، 7، 8، 9، 13، 18، 24) على قاعدة الاختبار فقط.
 */
class ClientRequestsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        Cache::flush();
        ChartAccountScope::flush();
    }

    private function makeCoins(): array
    {
        $yer = DB::table('coins')->insertGetId([
            'coinsName' => 'ريال يمني', 'coinsCode' => 'YER',
            'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1,
        ]);
        $usd = DB::table('coins')->insertGetId([
            'coinsName' => 'دولار أمريكي', 'coinsCode' => 'USD',
            'coinsExchangeRate' => 50, 'coinsSystem' => 0, 'is_active' => 1,
        ]);

        return [$yer, $usd];
    }

    private function makeAccounts(): array
    {
        $parent = DB::table('characcount')->insertGetId([
            'accCode' => '1100', 'accName' => 'الأصول', 'accLevel' => 1,
            'accParent' => null, 'nature' => 0, 'isPostable' => 0,
        ]);
        $child = DB::table('characcount')->insertGetId([
            'accCode' => '1101', 'accName' => 'الصندوق', 'accLevel' => 2,
            'accParent' => $parent, 'nature' => 0, 'isPostable' => 1,
        ]);

        return [$parent, $child];
    }

    private function seedMixedCurrencyEntries(int $childId, int $yerId, int $usdId): void
    {
        $entryUsd = DB::table('journal_entries')->insertGetId([
            'entryNo' => 1, 'entryDate' => '2026-01-15',
            'docType' => 'journal', 'docNumber' => 'J-USD',
            'description2' => 'حركة بالدولار', 'totalAmount' => 500,
        ]);
        DB::table('journal_entry_lines')->insert([
            'entryID' => $entryUsd, 'accountID' => $childId, 'coinsID' => $usdId,
            'exchangRate' => 50, 'debit' => 10, 'credit' => 0,
            'localDebit' => 500, 'localCredit' => 0,
        ]);

        $entryYer = DB::table('journal_entries')->insertGetId([
            'entryNo' => 2, 'entryDate' => '2026-01-16',
            'docType' => 'journal', 'docNumber' => 'J-YER',
            'description2' => 'حركة بالريال', 'totalAmount' => 100,
        ]);
        DB::table('journal_entry_lines')->insert([
            'entryID' => $entryYer, 'accountID' => $childId, 'coinsID' => $yerId,
            'exchangRate' => 1, 'debit' => 100, 'credit' => 0,
            'localDebit' => 100, 'localCredit' => 0,
        ]);
    }

    // ── الطلب 4: تنسيق المبالغ بمنزلتين ──
    public function test_money_formats_to_two_decimals(): void
    {
        $this->assertSame('100.00', Money::format(100));
        $this->assertSame('100.50', Money::format(100.5));
        $this->assertSame('100.57', Money::format(100.567));
        $this->assertSame('0.00', Money::format(null));
    }

    // ── الطلب 1: قراءة SAR مع توافق RSA ──
    public function test_sar_exchange_rate_prefers_sar_and_falls_back_to_rsa(): void
    {
        DB::table('coins')->insert([
            ['coinsName' => 'ريال سعودي', 'coinsCode' => 'SAR', 'coinsExchangeRate' => 140, 'coinsSystem' => 0, 'is_active' => 1],
            ['coinsName' => 'ريال سعودي قديم', 'coinsCode' => 'RSA', 'coinsExchangeRate' => 150, 'coinsSystem' => 0, 'is_active' => 1],
        ]);

        $service = (new \ReflectionClass(DashboardService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(DashboardService::class, 'sarExchangeRate');
        $method->setAccessible(true);

        $this->assertEqualsWithDelta(140.0, (float) $method->invoke($service), 0.0001);

        DB::table('coins')->where('coinsCode', 'SAR')->delete();
        ChartAccountScope::flush();

        $this->assertEqualsWithDelta(150.0, (float) $method->invoke($service), 0.0001);
    }

    // ── الطلبات 7/8: فلاتر العملات ومنع جمع العملات ──
    public function test_account_statement_currency_filter_and_original_currency_display(): void
    {
        [$yer, $usd] = $this->makeCoins();
        [$parentId, $childId] = $this->makeAccounts();
        $this->seedMixedCurrencyEntries($childId, $yer, $usd);
        ChartAccountScope::flush();

        $result = (new AccountStatementReport())->run([
            'account_parent' => $parentId,
            'currency_id' => $usd,
        ]);

        $dataRows = array_values(array_filter($result['rows'], fn ($r) => ($r['doc_type'] ?? '') !== 'opening'));
        $this->assertCount(1, $dataRows);
        $this->assertSame('USD', $dataRows[0]['currency']);
        $this->assertEqualsWithDelta(10, (float) $dataRows[0]['debit'], 0.0001);
        $this->assertEqualsWithDelta(10, (float) $result['totals']['debit'], 0.0001);

        // بدون فلتر عملة: كل صف بعملته الأصلية ولا تُجمع عملتان مختلفتان
        $all = (new AccountStatementReport())->run(['account_parent' => $parentId]);
        $allData = array_values(array_filter($all['rows'], fn ($r) => ($r['doc_type'] ?? '') !== 'opening'));
        $this->assertCount(2, $allData);
        $codes = array_map(fn ($r) => $r['currency'], $allData);
        $this->assertContains('USD', $codes);
        $this->assertContains('YER', $codes);
    }

    public function test_account_statement_unifies_to_system_currency_with_historical_local_amounts(): void
    {
        [$yer, $usd] = $this->makeCoins();
        [$parentId, $childId] = $this->makeAccounts();
        $this->seedMixedCurrencyEntries($childId, $yer, $usd);
        ChartAccountScope::flush();

        $result = (new AccountStatementReport())->run([
            'account_parent' => $parentId,
            'report_currency' => $yer, // عملة النظام
        ]);

        $dataRows = array_values(array_filter($result['rows'], fn ($r) => ($r['doc_type'] ?? '') !== 'opening'));
        $this->assertCount(2, $dataRows);
        foreach ($dataRows as $row) {
            $this->assertSame('YER', $row['currency']);
        }
        // 500 (محفوظ محلياً للدولار بسعر 50) + 100 (ريال) = 600
        $this->assertEqualsWithDelta(600, (float) $result['totals']['debit'], 0.0001);
    }

    public function test_account_statement_rejects_foreign_unified_currency_with_mixed_currencies(): void
    {
        [$yer, $usd] = $this->makeCoins();
        [$parentId, $childId] = $this->makeAccounts();
        $this->seedMixedCurrencyEntries($childId, $yer, $usd);
        ChartAccountScope::flush();

        $result = (new AccountStatementReport())->run([
            'account_parent' => $parentId,
            'report_currency' => $usd,
        ]);

        $this->assertSame([], $result['rows']);
        $this->assertArrayHasKey('message', $result['meta']);
        $this->assertStringContainsString('لا يمكن التحويل الموحد', $result['meta']['message']);
    }

    public function test_account_statement_rejects_invalid_currency_filter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new AccountStatementReport())->run([
            'account_parent' => 'all',
            'currency_id' => '999999',
        ]);
    }

    public function test_general_ledger_supports_currency_filter_and_currency_column(): void
    {
        [$yer, $usd] = $this->makeCoins();
        [$parentId, $childId] = $this->makeAccounts();
        $this->seedMixedCurrencyEntries($childId, $yer, $usd);

        $report = new GeneralLedgerReport();
        $columns = array_column($report->columns(), 'key');
        $this->assertContains('currency', $columns);
        $this->assertContains('currency_id', array_column($report->filters(), 'key'));

        $result = $report->run(['currency_id' => $usd]);
        $this->assertCount(1, $result['rows']);
        $this->assertSame('USD', $result['rows'][0]['currency']);
        $this->assertEqualsWithDelta(10, (float) $result['rows'][0]['debit'], 0.0001);
    }

    // ── الطلب 5: منع تغيير عملة النظام عند وجود حركات ──
    public function test_system_currency_cannot_be_changed_when_movements_exist(): void
    {
        [$yer, $usd] = $this->makeCoins();
        [$parentId, $childId] = $this->makeAccounts();
        $this->seedMixedCurrencyEntries($childId, $yer, $usd);

        $controller = app(CoinController::class);

        // محاولة جعل الدولار عملة النظام
        $makeUsdSystem = $controller->update(Request::create('/setting/accounting/coins/' . $usd, 'PUT', [
            'coinsName' => 'دولار أمريكي',
            'coinsCode' => 'USD',
            'coinsExchangeRate' => 1,
            'coinsSystem' => 1,
            'is_active' => 1,
        ]), $usd);
        $this->assertSame(422, $makeUsdSystem->getStatusCode());
        $this->assertStringContainsString('لا يمكن تغيير عملة النظام', $makeUsdSystem->getData(true)['message']);

        // محاولة إلغاء عملة النظام الحالية
        $removeSystem = $controller->update(Request::create('/setting/accounting/coins/' . $yer, 'PUT', [
            'coinsName' => 'ريال يمني',
            'coinsCode' => 'YER',
            'coinsExchangeRate' => 1,
            'coinsSystem' => 0,
            'is_active' => 1,
        ]), $yer);
        $this->assertSame(422, $removeSystem->getStatusCode());
        $this->assertStringContainsString('لا يمكن إلغاء عملة النظام', $removeSystem->getData(true)['message']);

        // لم تتغير العملة النظامية في قاعدة البيانات
        $this->assertSame('YER', DB::table('coins')->where('coinsSystem', 1)->value('coinsCode'));
    }

    // ── الطلب 12: إخفاء العملات غير النشطة من الاختيارات الجديدة ──
    public function test_inactive_currencies_are_hidden_from_new_document_choices(): void
    {
        DB::table('coins')->insert([
            ['coinsName' => 'عملة نشطة', 'coinsCode' => 'ACT', 'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1],
            ['coinsName' => 'عملة معطلة', 'coinsCode' => 'DIS', 'coinsExchangeRate' => 2, 'coinsSystem' => 0, 'is_active' => 0],
        ]);

        $active = $this->getJson('/setting/accounting/coins/list?active_only=1')->assertOk()->json('data');
        $this->assertSame(['ACT'], array_column($active, 'coinsCode'));

        $all = $this->getJson('/setting/accounting/coins/list')->assertOk()->json('data');
        $this->assertCount(2, $all);
    }

    // ── الطلب 13: إخفاء المعطّل في نوافذ الاختيار فقط ──
    public function test_lookups_show_only_active_records_when_active_only_is_requested(): void
    {
        $accActive = DB::table('characcount')->insertGetId(['accCode' => 'C101', 'accName' => 'عميل نشط', 'isPostable' => 1]);
        $accInactive = DB::table('characcount')->insertGetId(['accCode' => 'C102', 'accName' => 'عميل معطل', 'isPostable' => 1]);

        DB::table('customers')->insert([
            ['CustomersName2' => 'عميل نشط', 'accountID' => $accActive, 'is_active' => 1],
            ['CustomersName2' => 'عميل معطل', 'accountID' => $accInactive, 'is_active' => 0],
        ]);

        $sAcc = DB::table('characcount')->insertGetId(['accCode' => 'S101', 'accName' => 'مورد نشط', 'isPostable' => 1]);
        $sAcc2 = DB::table('characcount')->insertGetId(['accCode' => 'S102', 'accName' => 'مورد معطل', 'isPostable' => 1]);
        DB::table('suppliers')->insert([
            ['supName' => 'مورد نشط', 'accountID' => $sAcc, 'is_active' => 1],
            ['supName' => 'مورد معطل', 'accountID' => $sAcc2, 'is_active' => 0],
        ]);

        DB::table('type')->insert([
            ['name' => 'نوع نشط', 'is_active' => 1],
            ['name' => 'نوع معطل', 'is_active' => 0],
        ]);

        DB::table('units')->insert([
            ['UnitName' => 'وحدة نشطة', 'conversion_factor' => 1, 'unit_type' => 'counting', 'is_active' => 1],
            ['UnitName' => 'وحدة معطلة', 'conversion_factor' => 1, 'unit_type' => 'counting', 'is_active' => 0],
        ]);

        DB::table('items')->insert([
            ['itemName2' => 'صنف نشط', 'is_active' => 1],
            ['itemName2' => 'صنف معطل', 'is_active' => 0],
        ]);

        // العملاء
        $activeCustomers = $this->getJson('/setting/customers/search?active_only=1')->assertOk()->json('data');
        $this->assertCount(1, $activeCustomers);
        $this->assertSame('عميل نشط', $activeCustomers[0]['CustomersName2']);

        $allCustomers = $this->getJson('/setting/customers/search')->assertOk()->json('data');
        $this->assertCount(2, $allCustomers);

        // الموردون
        $activeSuppliers = $this->getJson('/setting/suppliers/search?active_only=1')->assertOk()->json('data');
        $this->assertCount(1, $activeSuppliers);

        // الأنواع والوحدات
        $types = $this->getJson('/setting/inventory/types/list?full=1&active_only=1')->assertOk()->json('data');
        $this->assertSame(['نوع نشط'], array_column($types, 'name'));

        $units = $this->getJson('/setting/inventory/units/list?full=1&active_only=1')->assertOk()->json('data');
        $this->assertCount(1, $units);

        // الأصناف: نشط فقط افتراضياً، و include_inactive يعيد المعطل
        $activeItems = $this->getJson('/setting/inventory/items/search')->assertOk()->json('data');
        $this->assertSame(['صنف نشط'], array_column($activeItems, 'itemName2'));

        $allItems = $this->getJson('/setting/inventory/items/search?include_inactive=1')->assertOk()->json('data');
        $this->assertCount(2, $allItems);

        // العملات (الطلب 12): المعطلة لا تظهر في اختيارات الإنشاء الجديدة
        DB::table('coins')->insert([
            ['coinsName' => 'عملة نشطة', 'coinsCode' => 'ACT', 'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1],
            ['coinsName' => 'عملة معطلة', 'coinsCode' => 'DIS', 'coinsExchangeRate' => 2, 'coinsSystem' => 0, 'is_active' => 0],
        ]);

        $activeCoins = $this->getJson('/setting/accounting/coins/list?active_only=1')->assertOk()->json('data');
        $this->assertSame(['ACT'], array_column($activeCoins, 'coinsCode'));

        $allCoins = $this->getJson('/setting/accounting/coins/list')->assertOk()->json('data');
        $this->assertCount(2, $allCoins);
    }

    // ── الطلب 18: ترقيم الخادم للعملاء والموردين ──
    public function test_customers_and_suppliers_lists_are_paginated_on_server(): void
    {
        $acc = DB::table('characcount')->insertGetId(['accCode' => 'C900', 'accName' => 'حساب عملاء', 'isPostable' => 0]);

        for ($i = 1; $i <= 12; $i++) {
            $cAcc = DB::table('characcount')->insertGetId(['accCode' => 'C90' . $i, 'accName' => 'عميل ' . $i, 'isPostable' => 1]);
            DB::table('customers')->insert(['CustomersName2' => 'عميل ' . $i, 'accountID' => $cAcc, 'is_active' => 1]);

            $sAcc = DB::table('characcount')->insertGetId(['accCode' => 'S90' . $i, 'accName' => 'مورد ' . $i, 'isPostable' => 1]);
            DB::table('suppliers')->insert(['supName' => 'مورد ' . $i, 'accountID' => $sAcc, 'is_active' => 1]);
        }

        $customers = $this->getJson('/setting/customers/list?page=2&per_page=10')->assertOk()->json();
        $this->assertTrue($customers['success']);
        $this->assertSame(2, $customers['meta']['current_page']);
        $this->assertSame(2, $customers['meta']['last_page']);
        $this->assertSame(10, $customers['meta']['per_page']);
        $this->assertSame(12, $customers['meta']['total']);
        $this->assertStringContainsString('11', $customers['html']); // ترقيم الصفوف يبدأ من 11 بالصفحة الثانية

        $suppliers = $this->getJson('/setting/suppliers/list?page=2&per_page=10')->assertOk()->json();
        $this->assertTrue($suppliers['success']);
        $this->assertSame(12, $suppliers['meta']['total']);
        $this->assertSame(2, $suppliers['meta']['last_page']);
        $this->assertStringContainsString('suppliersPaginationInfo', $suppliers['html']);
    }

    // ── الطلب 24: إعادة استخدام آخر رقم فاتورة فقط عند الحذف النهائي وبلا مراجع ──
    public function test_invoice_number_is_reused_only_when_last_invoice_was_deleted_without_references(): void
    {
        DB::table('document_counters')->insert(['doc_key' => 'purchase_invoices', 'last_number' => 5]);

        // 1) لا صف للرقم 5 ولا مراجع ⇒ المعاينة والإصدار يعيدان 5
        $this->assertSame(5, DocumentNumbering::nextForDisplay('purchase_invoices'));
        $this->assertSame(5, DocumentNumbering::allocateReusable('purchase_invoices'));

        // 2) العداد الآن 5 والصف غير موجود (لم تُنشأ فاتورة) ⇒ ما زال يعيد 5
        $this->assertSame(5, DocumentNumbering::allocateReusable('purchase_invoices'));

        // 3) عند وجود قيد محاسبي يشير للرقم 5 ⇒ لا يُعاد استخدامه بل يصبح 6
        DB::table('journal_entries')->insert([
            'entryNo' => 1, 'entryDate' => '2026-02-01',
            'docType' => 'purchase_invoice', 'docNumber' => '5',
            'description2' => 'قيد فاتورة شراء محذوفة', 'totalAmount' => 100,
        ]);

        $this->assertSame(6, DocumentNumbering::nextForDisplay('purchase_invoices'));
        $this->assertSame(6, DocumentNumbering::allocateReusable('purchase_invoices'));
    }

    public function test_invoice_number_reuse_is_blocked_by_inventory_movement_reference(): void
    {
        DB::table('document_counters')->insert(['doc_key' => 'sales_invoices', 'last_number' => 8]);

        $acc = DB::table('characcount')->insertGetId(['accCode' => 'W900', 'accName' => 'حساب مخزن', 'isPostable' => 1]);
        $stock = DB::table('stocks')->insertGetId(['StockName' => 'مخزن اختبار', 'accountID' => $acc, 'is_active' => 1]);

        DB::table('inventory_movements')->insert([
            'display_id' => '1', 'movement_type' => 'sale', 'direction' => 'out',
            'movement_date' => '2026-02-01', 'document_number' => '8',
            'warehouse_id' => $stock, 'statement' => 'حركة بيع', 'source_type' => 'sales_invoice',
            'source_id' => 99, 'total' => 10,
        ]);

        $this->assertSame(9, DocumentNumbering::nextForDisplay('sales_invoices'));
        $this->assertSame(9, DocumentNumbering::allocateReusable('sales_invoices'));
    }

    // ── الطلب 9: حرس المستويات والحسابات غير المسموح بها ──
    public function test_chart_of_accounts_guards_levels_and_system_accounts(): void
    {
        $parent = DB::table('characcount')->insertGetId([
            'accCode' => '2000', 'accName' => 'التزامات', 'accLevel' => 1,
            'accParent' => null, 'nature' => 1, 'isPostable' => 0,
        ]);
        $child = DB::table('characcount')->insertGetId([
            'accCode' => '2101', 'accName' => 'موردون تحليلي', 'accLevel' => 2,
            'accParent' => $parent, 'nature' => 1, 'isPostable' => 1,
        ]);
        $cashParent = DB::table('characcount')->insertGetId([
            'accCode' => '1100', 'accName' => 'الصندوق', 'accLevel' => 1,
            'accParent' => null, 'nature' => 0, 'isPostable' => 0, 'system_key' => 'cash',
        ]);

        $controller = app(CharAccountController::class);

        // مستوى غير موجود في قاعدة البيانات
        $treeBad = $controller->tree(Request::create('/settings/accounting/chartOfAccounts/tree', 'GET', ['level' => 9]));
        $this->assertSame(422, $treeBad->getStatusCode());
        $this->assertFalse($treeBad->getData(true)['success']);

        // المستوى الموجود (1) مسموح
        $treeOk = $controller->tree(Request::create('/settings/accounting/chartOfAccounts/tree', 'GET', ['level' => 1]));
        $this->assertSame(200, $treeOk->getStatusCode());

        $parentModel = CharAccount::findOrFail($parent);
        $childModel = CharAccount::findOrFail($child);
        $cashModel = CharAccount::findOrFail($cashParent);

        // مستوى غير متوقع لحساب تحليلي
        $badLevel = $controller->analyticalAccounts(
            Request::create("/settings/accounting/chartOfAccounts/{$parent}/analytical", 'GET', ['level' => 3]),
            $parentModel
        );
        $this->assertSame(422, $badLevel->getStatusCode());
        $this->assertFalse($badLevel->getData(true)['success']);

        $okLevel = $controller->analyticalAccounts(
            Request::create("/settings/accounting/chartOfAccounts/{$parent}/analytical", 'GET', ['level' => 2]),
            $parentModel
        );
        $this->assertSame(200, $okLevel->getStatusCode());

        // طلب حساب تحليلي لهذا الأب (isPostable=1) مرفوض
        $onPostable = $controller->analyticalAccounts(
            Request::create("/settings/accounting/chartOfAccounts/{$child}/analytical", 'GET'),
            $childModel
        );
        $this->assertSame(422, $onPostable->getStatusCode());
        $this->assertFalse($onPostable->getData(true)['success']);

        // رقم فرعي تحت حساب تحليلي مرفوض
        $codeUnderPostable = $controller->nextCode($childModel->accountID);
        $this->assertSame(422, $codeUnderPostable->getStatusCode());
        $this->assertFalse($codeUnderPostable->getData(true)['success']);

        // رقم فرعي تحت حساب نظامي (الصندوق) مرفوض
        $codeUnderSystem = $controller->nextCode($cashModel->accountID);
        $this->assertSame(422, $codeUnderSystem->getStatusCode());
        $this->assertFalse($codeUnderSystem->getData(true)['success']);
    }
}
