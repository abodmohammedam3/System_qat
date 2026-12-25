<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Purchases\PurchaseInvoice;
use App\Services\Purchases\PurchaseInvoiceService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * سيدر بيانات تجريبية لشاشة التوزيع (اختياري — لا يُستدعى من DatabaseSeeder):
 *
 *   php artisan db:seed --class=DistributionDemoSeeder
 *
 * يضيف:
 *  - 30 عميلًا (كل عميل بحساب محاسبي فرعي تحت «العملاء»)
 *  - 30 فاتورة شراء مرحّلة لصنف ووحدة ومستودع ومورد موجودين في النظام
 *
 * آمن للتكرار: لا يكرر العملاء ولا الفواتير إن وُجدوا (وسم الفواتير DEMO-SEED).
 */
class DistributionDemoSeeder extends Seeder
{
    private const CUSTOMERS_COUNT = 30;
    private const INVOICES_COUNT = 30;
    private const MARKER = 'DEMO-SEED';

    public function run(): void
    {
        $customersParent = DB::table('characcount')
            ->where('system_key', 'customers')
            ->first();

        if (! $customersParent) {
            $this->command?->error('حساب «العملاء» غير موجود — شغّل أولًا: php artisan db:seed');
            return;
        }

        $createdCustomers = $this->seedCustomers($customersParent);
        $createdInvoices = $this->seedPurchaseInvoices();

        $this->command?->info("العملاء التجريبيون: أُضيف {$createdCustomers} (المطلوب " . self::CUSTOMERS_COUNT . ')');
        $this->command?->info("فواتير الشراء التجريبية: أُضيفت {$createdInvoices} (المطلوب " . self::INVOICES_COUNT . ')');
    }

    private function seedCustomers(object $parent): int
    {
        $created = 0;

        for ($i = 1; $i <= self::CUSTOMERS_COUNT; $i++) {
            $name = sprintf('عميل تجريبي %02d', $i);
            $accCode = $parent->accCode . str_pad((string) (9000 + $i), 4, '0', STR_PAD_LEFT);

            $accountId = DB::table('characcount')->where('accCode', $accCode)->value('accountID');

            if (! $accountId) {
                $accountId = DB::table('characcount')->insertGetId([
                    'accCode'    => $accCode,
                    'accName'    => $name,
                    'accParent'  => $parent->accountID,
                    'accLevel'   => ((int) $parent->accLevel) + 1,
                    'nature'     => 0,
                    'isPostable' => 1,
                    'IsActive'   => 1,
                    'is_system'  => 0,
                ]);
            }

            $exists = Customer::query()->where('CustomersName2', $name)->exists();

            if (! $exists) {
                Customer::query()->create([
                    'CustomersName2' => $name,
                    'accountID'      => $accountId,
                    'CusPhone'       => '77' . str_pad((string) (1000000 + $i * 37), 7, '0', STR_PAD_LEFT),
                    'CusAddress'     => 'صنعاء',
                    'is_active'      => 1,
                ]);
                $created++;
            }
        }

        return $created;
    }

    private function seedPurchaseInvoices(): int
    {
        if (DB::table('purchase_invoices')->where('reference', self::MARKER)->exists()) {
            return 0;
        }

        $supplierAccountId = DB::table('suppliers')->where('is_active', 1)->value('accountID');
        $coin = DB::table('coins')->orderByDesc('coinsSystem')->first();
        $warehouse = DB::table('stocks')->orderBy('StockID')->first();
        $item = DB::table('items')->where('is_active', 1)->orderBy('itemID')->first();
        $unit = DB::table('units')->where('UnitName', 'like', '%كيلو%')->first()
            ?? DB::table('units')->orderBy('UnitID')->first();

        if (! $supplierAccountId || ! $coin || ! $warehouse || ! $item || ! $unit) {
            $this->command?->error('بيانات أساسية ناقصة (مورد / عملة / مستودع / صنف / وحدة).');
            return 0;
        }

        $service = app(PurchaseInvoiceService::class);
        $created = 0;
        $start = Carbon::create(2026, 12, 1);

        for ($i = 1; $i <= self::INVOICES_COUNT; $i++) {
            $quantity = 10 + (($i * 7) % 25); // 10..34 كيلو
            $price = 5000;

            $service->create([
                'invoice_date'   => $start->copy()->addDays(($i - 1) % 20)->format('Y-m-d'),
                'account_id'     => $supplierAccountId,
                'payment_method' => PurchaseInvoice::PAYMENT_CREDIT,
                'coin_id'        => $coin->coinsID,
                'warehouse_id'   => $warehouse->StockID,
                'exchange_rate'  => 1,
                'reference'      => self::MARKER,
                'statement'      => sprintf('فاتورة شراء تجريبية %02d', $i),
                'details'        => [[
                    'item_id'  => $item->itemID,
                    'unit_id'  => $unit->UnitID,
                    'quantity' => $quantity,
                    'price'    => $price,
                    'discount' => 0,
                ]],
            ]);

            $created++;
        }

        return $created;
    }
}
