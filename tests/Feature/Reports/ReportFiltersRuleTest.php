<?php

namespace Tests\Feature\Reports;

use App\Reports\ReportEngine;
use App\Reports\ReportRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات قاعدة مركز التقارير (المرحلة الثانية — الدفعة الأولى):
 *  - لا بيانات قبل إدخال الفلاتر الإلزامية
 *  - رمز عملة النظام بدل كلمة «الأساس» في عناوين الأعمدة
 *  - حذف عمود «عدد الصفوف» من تقرير فواتير العملاء من التوزيع
 *  - طباعة بلا ERP وبلا «صفحة 1» الثابتة مع عرض قيم الفلاتر مقروءة
 */
class ReportFiltersRuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        DB::table('coins')->insert([
            'coinsName' => 'ريال يمني', 'coinsCode' => 'YER',
            'coinsExchangeRate' => 1, 'coinsSystem' => 1, 'is_active' => 1,
        ]);
    }

    public function test_report_returns_no_data_without_required_filters(): void
    {
        $result = ReportEngine::execute('trial-balance', []);

        $this->assertSame([], $result['rows']);
        $this->assertSame([], $result['totals']);
        $this->assertTrue($result['meta']['requires_filters'] ?? false);
        $this->assertContains('من تاريخ', $result['meta']['missing_filters']);
        $this->assertContains('إلى تاريخ', $result['meta']['missing_filters']);
        $this->assertStringContainsString('الفلاتر المطلوبة', (string) $result['meta']['message']);
    }

    public function test_partial_dates_are_still_rejected(): void
    {
        $result = ReportEngine::execute('trial-balance', ['date_from' => '2026-01-01']);

        $this->assertSame([], $result['rows']);
        $this->assertTrue($result['meta']['requires_filters'] ?? false);
        $this->assertSame(['إلى تاريخ'], $result['meta']['missing_filters']);
    }

    public function test_single_account_statement_requires_account_filter(): void
    {
        $result = ReportEngine::execute('single-account-statement', [
            'date_from' => '2026-01-01',
            'date_to'   => '2026-01-31',
        ]);

        $this->assertSame([], $result['rows']);
        $this->assertTrue($result['meta']['requires_filters'] ?? false);
        $this->assertContains('الحساب', $result['meta']['missing_filters']);
    }

    public function test_column_labels_show_system_currency_code_not_base_word(): void
    {
        $code = \App\Support\Money::systemCode();
        $this->assertSame('YER', $code);

        foreach (['distribution-profit', 'distribution-summary', 'distribution-invoices', 'profit-loss'] as $key) {
            $labels = array_column(ReportRegistry::get($key)->columns(), 'label');

            foreach ($labels as $label) {
                $this->assertStringNotContainsString('أساس', $label, "التقرير {$key}: ما زال يستخدم كلمة أساس");
            }

            $this->assertTrue(
                collect($labels)->contains(fn ($l) => str_contains($l, 'YER')),
                "التقرير {$key}: عنوان عمود لا يحمل رمز العملة YER"
            );
        }
    }

    public function test_distribution_invoices_has_no_items_count_column(): void
    {
        $keys = array_column(ReportRegistry::get('distribution-invoices')->columns(), 'key');

        $this->assertNotContains('items_count', $keys);
    }

    public function test_print_page_has_no_erp_and_real_page_number(): void
    {
        $response = $this->get('/reports/print/trial-balance?date_from=2026-01-01&date_to=2026-01-31');

        $response->assertOk();
        $response->assertDontSee('ERP');
        $response->assertSee('صفحة 1 من 1');
        $response->assertSee('من تاريخ');
        $response->assertSee('2026-01-01');
    }

    public function test_print_paginates_rows_with_accurate_page_numbers(): void
    {
        $cash = (int) DB::table('characcount')->insertGetId([
            'accCode' => '1101', 'accName' => 'الصندوق', 'nature' => 0, 'isPostable' => 1, 'IsActive' => 1,
        ]);
        $customer = (int) DB::table('characcount')->insertGetId([
            'accCode' => '1103', 'accName' => 'العملاء', 'nature' => 0, 'isPostable' => 1, 'IsActive' => 1,
        ]);

        $coinId = (int) DB::table('coins')->value('coinsID');

        // 25 سند قبض → صفحتان بحد 20 صفاً لكل صفحة
        for ($i = 1; $i <= 25; $i++) {
            DB::table('receipt_vouchers')->insert([
                'voucherNumber'   => 'RC-' . $i,
                'voucherDate'     => '2026-05-01',
                'debitAccountID'  => $cash,
                'creditAccountID' => $customer,
                'coinsID'         => $coinId,
                'amount'          => 100,
                'exchangeRate'    => 1,
                'localAmount'     => 100,
                'paymentMethod'   => 1,
            ]);
        }

        $response = $this->get('/reports/print/vouchers?date_from=2026-05-01&date_to=2026-05-31');

        $response->assertOk();
        $response->assertSee('صفحة 1 من 2');
        $response->assertSee('صفحة 2 من 2');
        $response->assertDontSee('صفحة 3 من');
        $this->assertSame(2, substr_count($response->getContent(), 'class="print-page"'));
    }

    public function test_data_endpoint_enforces_required_filters(): void
    {
        $response = $this->getJson('/reports/data/profit-loss')->assertOk();

        $response->assertJsonPath('success', true);
        $response->assertJsonPath('rows', []);
        $response->assertJsonPath('meta.requires_filters', true);
    }
}
