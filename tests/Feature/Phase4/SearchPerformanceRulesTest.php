<?php

namespace Tests\Feature\Phase4;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * المرحلة 4 (الأداء): "لا نتائج بلا فلتر" في نقاط بحث الشاشات + تقليل الحدود.
 */
class SearchPerformanceRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function seedSalesInvoice(int $id, string $number): void
    {
        DB::table('sales_invoices')->insert([
            'sales_invoice_id' => $id,
            'invoice_number'   => $number,
            'invoice_date'     => '2026-01-01',
        ]);
    }

    protected function seedPurchaseInvoice(int $id, string $number): void
    {
        DB::table('purchase_invoices')->insert([
            'purchase_invoice_id' => $id,
            'invoice_number'      => $number,
            'invoice_date'        => '2026-01-01',
        ]);
    }

    public function test_sales_invoice_list_returns_nothing_without_search(): void
    {
        $this->seedSalesInvoice(1, 'SI-0001');

        $res = $this->getJson('/operation/sales/invoices/list?search=');

        $res->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.requires_filter', true);
    }

    public function test_sales_invoice_list_returns_results_with_search_and_caps_at_50(): void
    {
        for ($i = 1; $i <= 55; $i++) {
            $this->seedSalesInvoice($i, sprintf('SI-%04d', $i));
        }

        $res = $this->getJson('/operation/sales/invoices/list?search=SI-');

        $res->assertOk()->assertJsonPath('meta.limit', 50);
        $this->assertCount(50, $res->json('data'));
    }

    public function test_purchase_invoice_list_returns_nothing_without_search(): void
    {
        $this->seedPurchaseInvoice(1, 'PI-0001');

        $this->getJson('/operation/purchases/invoicesPurch/list?search=')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.requires_filter', true);
    }

    public function test_sales_return_list_returns_nothing_without_search(): void
    {
        $this->seedSalesInvoice(1, 'SI-0001');
        DB::table('sales_returns')->insert([
            'sales_return_id'           => 1,
            'return_number'             => 'SR-0001',
            'return_date'               => '2026-01-02',
            'original_sales_invoice_id' => 1,
        ]);

        $this->getJson('/operation/sales/returns/list?search=')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.requires_filter', true);

        $withSearch = $this->getJson('/operation/sales/returns/list?search=SR-');
        $withSearch->assertOk();
        $this->assertCount(1, $withSearch->json('data'));
    }

    public function test_purchase_return_list_returns_nothing_without_search(): void
    {
        $this->seedPurchaseInvoice(1, 'PI-0001');
        DB::table('purchase_returns')->insert([
            'purchase_return_id'              => 1,
            'return_number'                   => 'PR-0001',
            'return_date'                     => '2026-01-02',
            'original_purchase_invoice_id'    => 1,
        ]);

        $this->getJson('/operation/purchases/returns/list?search=')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.requires_filter', true);

        $withSearch = $this->getJson('/operation/purchases/returns/list?search=PR-');
        $withSearch->assertOk();
        $this->assertCount(1, $withSearch->json('data'));
    }

    public function test_movements_list_requires_at_least_one_filter(): void
    {
        $this->getJson('/operation/movements/list')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.requires_filter', true);
    }

    public function test_receipt_voucher_list_requires_search(): void
    {
        $res = $this->getJson('/operation/accounting/receiptVouchers/list?search=')
            ->assertOk();

        $json = $res->json();
        $this->assertTrue((bool) ($json['meta']['requires_filter'] ?? false));
        $this->assertSame([], $json['rows'] ?? $json['data']['rows'] ?? []);
    }
}
