<?php

namespace Tests\Feature\BusinessFlow;

use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Inventory\Unit;
use App\Models\Purchases\Distribution;
use App\Models\Purchases\DistributionDetail;
use App\Models\Sales\SalesInvoice;
use App\Services\Inventory\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبار تدفق بيانات كامل E2E — شاشة الوحدات + شاشة التوزيع (14 سيناريو).
 *
 * يمر عبر المسارات HTTP الحقيقية التي يستخدمها المستخدم:
 *   1  شراء 100 كيلو بتكاليف إضافية وبدونها
 *   2  توزيع كميات والتحقق من السعر والإجمالي المعروضين
 *   3  حفظ التوزيع وظهوره في سجل التوزيعات
 *   4  إصدار فاتورة بيع بقيم صحيحة من التوزيع
 *   5  إلغاء ترحيل فاتورة شراء مُوزَّع منها (مرفوض بحماية)
 *   6  حذف فاتورة شراء (مرفوض للمرحّلة/الموزَّعة، ناجح للنظيفة)
 *   7  تعديل توزيع فيه صفان مفوتران وصفان غير مفوترين
 *   8  إصدار فاتورة بيع مباشرة من شاشة فواتير البيع
 *   9  مرتجع شراء ومرتجع بيع من فاتورة تم توزيعها وبيعها
 *   10 حركات المخزون وأرصدة المخازن بكميات وأسعار صحيحة
 *   11 تغيير السعر عند التوزيع وعند فاتورة البيع بدون خطأ
 *   12 كشف الحساب وتقارير فواتير البيع والشراء تعكس التوزيع
 *   13 الداش بورد: جدول التوزيع وجدول التوريد ببيانات صحيحة
 *   14 إضافة وحدات: نوع الوحدة ومعامل التحويل يعملان ولا يكسران النظام
 */
class UnitsDistributionE2EFlowTest extends TestCase
{
    use RefreshDatabase;

    protected int $cashAccountId;
    protected int $currencyId;
    protected int $supplierAccountId;
    protected array $customerAccountIds = [];
    protected array $customerIds = [];
    protected int $warehouseId;
    protected int $itemId;
    protected int $typeId;
    protected int $kiloUnitId;
    protected int $gramUnitId;
    protected int $pieceUnitId;
    protected int $boxUnitId; // غير مصنفة

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->seedBaseData();
    }

    protected function seedBaseData(): void
    {
        $this->currencyId = DB::table('coins')->insertGetId([
            'coinsName'         => 'ريال يمني',
            'coinsCode'         => 'YER',
            'coinsExchangeRate' => 1,
            'coinsSystem'       => 1,
        ]);

        $this->supplierAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'مورد E2E',
            'accCode'    => 'S900',
            'isPostable' => 1,
        ]);

        $this->cashAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'صندوق E2E',
            'accCode'    => '1101',
            'isPostable' => 1,
        ]);

        // حساب رئيسي للعملاء — كشف الحساب يعمل على أبناء حساب رئيسي
        $customersParentId = DB::table('characcount')->insertGetId([
            'accName'    => 'العملاء E2E',
            'accCode'    => '11',
            'accLevel'   => 1,
            'isPostable' => 0,
        ]);

        foreach ([1, 2, 3, 4] as $i) {
            $this->customerAccountIds[$i] = DB::table('characcount')->insertGetId([
                'accName'    => "عميل E2E {$i}",
                'accCode'    => "C90{$i}",
                'accParent'  => $customersParentId,
                'accLevel'   => 2,
                'isPostable' => 1,
            ]);

            $this->customerIds[$i] = DB::table('customers')->insertGetId([
                'CustomersName2' => "عميل E2E {$i}",
                'accountID'      => $this->customerAccountIds[$i],
            ]);
        }

        $warehouseAccountId = DB::table('characcount')->insertGetId([
            'accName'    => 'حساب مخزن E2E',
            'accCode'    => 'W900',
            'isPostable' => 1,
        ]);

        $this->warehouseId = DB::table('stocks')->insertGetId([
            'StockName' => 'مخزن E2E',
            'accountID' => $warehouseAccountId,
        ]);

        foreach ([
            ['accCode' => '4100', 'accName' => 'المبيعات',             'nature' => 1, 'system_key' => 'sales_revenue'],
            ['accCode' => '5100', 'accName' => 'تكلفة البضاعة المباعة', 'nature' => 0, 'system_key' => 'cost_of_goods_sold'],
            ['accCode' => '4200', 'accName' => 'مردود المبيعات',        'nature' => 0, 'system_key' => 'sales_returns'],
            ['accCode' => '4210', 'accName' => 'مردود المشتريات',       'nature' => 0, 'system_key' => 'purchase_returns'],
            ['accCode' => '2300', 'accName' => 'مصاريف مشتريات مستحقة', 'nature' => 1, 'system_key' => 'AccruedPurchaseCosts'],
        ] as $acc) {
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

        $this->itemId = DB::table('items')->insertGetId([
            'itemName2' => 'صنف E2E',
            'is_active' => 1,
        ]);

        $this->typeId = DB::table('type')->insertGetId([
            'name'      => 'نوع E2E',
            'is_active' => 1,
        ]);
    }

    // =========================================================
    // السيناريو 14: شاشة الوحدات — النوع ومعامل التحويل
    // =========================================================
    protected function seedUnitsViaApi(): void
    {
        $this->postJson('/setting/inventory/units', [
            'UnitName'          => 'كيلو',
            'unit_type'         => 'weight',
            'conversion_factor' => 1000,
        ])->assertStatus(200)->assertJsonPath('success', true);

        $this->postJson('/setting/inventory/units', [
            'UnitName'          => 'جرام',
            'unit_type'         => 'weight',
            'conversion_factor' => 1,
        ])->assertStatus(200);

        $this->postJson('/setting/inventory/units', [
            'UnitName'          => 'حبة',
            'unit_type'         => 'counting',
            'conversion_factor' => 1,
        ])->assertStatus(200);

        $this->postJson('/setting/inventory/units', [
            'UnitName'          => 'صندوق',
            'unit_type'         => 'unclassified',
            'conversion_factor' => 1,
        ])->assertStatus(200);

        $this->kiloUnitId  = (int) Unit::where('UnitName', 'كيلو')->value('UnitID');
        $this->gramUnitId  = (int) Unit::where('UnitName', 'جرام')->value('UnitID');
        $this->pieceUnitId = (int) Unit::where('UnitName', 'حبة')->value('UnitID');
        $this->boxUnitId   = (int) Unit::where('UnitName', 'صندوق')->value('UnitID');

        $this->assertEquals('weight', Unit::find($this->kiloUnitId)->unit_type);
        $this->assertEquals('counting', Unit::find($this->pieceUnitId)->unit_type);
        $this->assertEquals('unclassified', Unit::find($this->boxUnitId)->unit_type);
    }

    public function test_units_screen_type_and_factor_work_without_breaking_system(): void
    {
        $this->seedUnitsViaApi();

        // نوع غير صالح → 422
        $this->postJson('/setting/inventory/units', [
            'UnitName'          => 'وحدة خاطئة',
            'unit_type'         => 'length',
            'conversion_factor' => 1,
        ])->assertStatus(422)->assertJsonPath('success', false);

        // القائمة الكاملة تعرض unit_type (عقد الواجهة للتوزيع)
        $list = $this->getJson('/setting/inventory/units/list?full=1')->assertOk();
        $rows = collect($list->json('data'));
        $this->assertEquals('weight', $rows->firstWhere('UnitName', 'كيلو')['unit_type']);
        $this->assertEquals('counting', $rows->firstWhere('UnitName', 'حبة')['unit_type']);

        // تعديل معامل التحويل فقط (بدون تغيير الاسم) → يجب أن ينجح —
        // العيب القديم: حارس الحفظ في الواجهة كان يمنع هذا التعديل
        $res = $this->putJson("/setting/inventory/units/{$this->gramUnitId}", [
            'UnitName'          => 'جرام',
            'unit_type'         => 'weight',
            'conversion_factor' => 2,
        ])->assertStatus(200)->assertJsonPath('success', true);

        $this->assertEquals(2.0, (float) Unit::find($this->gramUnitId)->conversion_factor);

        // إرجاع المعامل إلى 1 لعدم تأثيره على بقية التدفق
        $this->putJson("/setting/inventory/units/{$this->gramUnitId}", [
            'UnitName'          => 'جرام',
            'unit_type'         => 'weight',
            'conversion_factor' => 1,
        ])->assertStatus(200);

        // تصنيف وحدة غير مصنفة لاحقاً (تغيير النوع) → ينجح
        $this->putJson("/setting/inventory/units/{$this->boxUnitId}", [
            'UnitName'          => 'صندوق',
            'unit_type'         => 'counting',
            'conversion_factor' => 1,
        ])->assertStatus(200);
        $this->assertEquals('counting', Unit::find($this->boxUnitId)->unit_type);

        // إعادتها إلى غير مصنفة لاختبار رفض التحويل في التدفق
        $this->putJson("/setting/inventory/units/{$this->boxUnitId}", [
            'UnitName'          => 'صندوق',
            'unit_type'         => 'unclassified',
            'conversion_factor' => 1,
        ])->assertStatus(200);
    }

    // =========================================================
    // التدفق الكامل E2E (السيناريوهات 1–13)
    // =========================================================
    public function test_full_e2e_flow_purchase_distribution_sales_returns_reports(): void
    {
        $inventory = app(InventoryService::class);

        /* ══════════ السيناريو 14 (تهيئة الوحدات) ══════════ */
        $this->seedUnitsViaApi();

        /* ══════════ السيناريو 1: شراء 100 كيلو ══════════ */
        // فاتورة بتكاليف إضافية: 100 كيلو × 10,000 = 1,000,000 + ضريبة 10,000 + أخرى 5,000
        $resA = $this->postJson('/operation/purchases/invoicesPurch', [
            'invoice_number'         => 'E2E-PINV-001',
            'invoice_date'           => '2026-11-29',
            'account_id'             => $this->supplierAccountId,
            'warehouse_id'           => $this->warehouseId,
            'coin_id'                => $this->currencyId,
            'exchange_rate'          => 1,
            'payment_method'         => 1,
            'tax_cost'               => 10000,
            'other_cost'             => 5000,
            'other_cost_description' => 'نقل',
            'details'                => [
                [
                    'item_id'  => $this->itemId,
                    'unit_id'  => $this->kiloUnitId,
                    'quantity' => 100,
                    'price'    => 10000,
                    'discount' => 0,
                ],
            ],
        ])->assertStatus(201)->assertJsonPath('is_posted', true);

        $invoiceAId = (int) $resA->json('purchase_invoice_id');

        // فاتورة بلا تكاليف إضافية: 20 كيلو × 12,000
        $resB = $this->postJson('/operation/purchases/invoicesPurch', [
            'invoice_number' => 'E2E-PINV-002',
            'invoice_date'   => '2026-11-29',
            'account_id'     => $this->supplierAccountId,
            'warehouse_id'   => $this->warehouseId,
            'coin_id'        => $this->currencyId,
            'exchange_rate'  => 1,
            'payment_method' => 1,
            'details'        => [
                [
                    'item_id'  => $this->itemId,
                    'unit_id'  => $this->kiloUnitId,
                    'quantity' => 20,
                    'price'    => 12000,
                    'discount' => 0,
                ],
            ],
        ])->assertStatus(201);

        $invoiceBId = (int) $resB->json('purchase_invoice_id');

        // تكلفة الوحدة تشمل التكاليف الإضافية: (1,000,000 + 15,000) ÷ 100 = 10,150
        $batchA = InventoryMovementDetail::query()
            ->whereHas('movement', fn ($q) => $q
                ->where('source_type', InventoryMovement::SOURCE_PURCHASE_INVOICE)
                ->where('source_id', $invoiceAId))
            ->firstOrFail();
        $this->assertEqualsWithDelta(100.0, (float) $batchA->quantity, 0.0001);
        $this->assertEqualsWithDelta(10150.0, (float) $batchA->unit_cost, 0.01);
        $this->assertEquals($this->kiloUnitId, (int) $batchA->unit_id);

        // الرصيد بعد الشراء: 120 كيلو
        $this->assertEqualsWithDelta(120.0, $inventory->availableQuantity($this->itemId, $this->warehouseId, $this->kiloUnitId), 0.0001);

        /* ══════════ السيناريو 2 + 3: توزيع + سجل التوزيعات ══════════ */
        // 20 حبة × 250 جم @ 15,000 → 5 كيلو | 10 كيلو @ 12,000 → 10 كيلو
        $distRes = $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-11-29',
            'notes'             => 'توزيع E2E الأول',
            'details'           => [
                [
                    'movement_detail_id' => $batchA->movement_detail_id,
                    'customer_id'        => $this->customerIds[1],
                    'type_id'            => $this->typeId,
                    'unit_id'            => $this->pieceUnitId,
                    'unit_weight'        => 250,
                    'quantity'           => 20,
                    'sale_price'         => 15000,
                ],
                [
                    'movement_detail_id' => $batchA->movement_detail_id,
                    'customer_id'        => $this->customerIds[2],
                    'type_id'            => $this->typeId,
                    'unit_id'            => $this->kiloUnitId,
                    'quantity'           => 10,
                    'sale_price'         => 12000,
                ],
            ],
        ])->assertOk()->assertJsonPath('success', true);

        $dist1Id = (int) $distRes->json('id');

        $rows1 = DistributionDetail::where('distribution_id', $dist1Id)->get();
        $this->assertCount(2, $rows1);

        $pieceRow = $rows1->firstWhere('customer_id', $this->customerIds[1]);
        $this->assertEqualsWithDelta(5.0, (float) $pieceRow->quantity_base, 0.0001, '20 حبة × 250 جم = 5 كيلو');
        $this->assertEqualsWithDelta(2537.5, (float) $pieceRow->unit_cost, 0.01, 'تكلفة الحبة = 10,150 × 0.25');
        $this->assertEqualsWithDelta(300000.0, (float) $pieceRow->total, 0.01, 'الإجمالي = 20 × 15,000');

        $kiloRow = $rows1->firstWhere('customer_id', $this->customerIds[2]);
        $this->assertEqualsWithDelta(10.0, (float) $kiloRow->quantity_base, 0.0001);
        $this->assertEqualsWithDelta(120000.0, (float) $kiloRow->total, 0.01);

        // حركة توزيع حقيقية بالخصم بوحدة الدفعة
        $distMovement = InventoryMovement::query()
            ->where('source_type', InventoryMovement::SOURCE_DISTRIBUTION)
            ->where('source_id', $dist1Id)
            ->firstOrFail();
        $this->assertEquals(InventoryMovement::TYPE_DISTRIBUTION, $distMovement->movement_type);
        $this->assertEqualsWithDelta(152250.0, (float) $distMovement->total, 0.01, 'خصم 15 كيلو × 10,150');

        // الرصيد بعد التوزيع: 120 − 15 = 105
        $this->assertEqualsWithDelta(105.0, $inventory->availableQuantity($this->itemId, $this->warehouseId, $this->kiloUnitId), 0.0001);

        // العرض (نافذة التوزيع بعد الحفظ): السعر والإجمالي الصحيحان
        $show = $this->getJson("/operation/purchases/distribution/{$dist1Id}")->assertOk();
        $showRows = collect($show->json('details'));
        $shownPiece = $showRows->firstWhere('customer_id', $this->customerIds[1]);
        $this->assertEqualsWithDelta(15000.0, (float) $shownPiece['sale_price'], 0.01);
        $this->assertEqualsWithDelta(300000.0, (float) $shownPiece['total_sale'], 0.01);
        $this->assertEqualsWithDelta(152250.0, (float) $show->json('summary.total_cost'), 0.01);
        $this->assertEqualsWithDelta(420000.0, (float) $show->json('summary.total_sale'), 0.01);
        $this->assertEquals(2, (int) $show->json('summary.customers_count'));

        // سجل التوزيعات (تاب السجل): صف واحد بإجماليات صحيحة
        $history = $this->getJson('/operation/purchases/distribution/list/all')->assertOk();
        $historyRow = collect($history->json('data'))->firstWhere('id', $dist1Id);
        $this->assertNotNull($historyRow);
        $this->assertEqualsWithDelta(152250.0, (float) $historyRow['total_cost'], 0.01);
        $this->assertEqualsWithDelta(420000.0, (float) $historyRow['total_sale'], 0.01);
        $this->assertEquals(2, (int) $historyRow['details_count']);
        $this->assertEquals('مسودة', $historyRow['status_label']);

        /* ══════════ السيناريو 4: فاتورة بيع من التوزيع بقيم صحيحة ══════════ */
        $issueRes = $this->postJson('/operation/purchases/distribution/issue-invoice', [
            'customer_id'        => $this->customerIds[1],
            'distribution_ids'   => [$dist1Id],
            'payment_method'     => 1,
            'payment_account_id' => $this->cashAccountId,
        ])->assertOk()->assertJsonPath('success', true);

        $salesInvoiceId1 = (int) $issueRes->json('sales_invoice_id');
        $salesInvoice1 = SalesInvoice::findOrFail($salesInvoiceId1);
        $this->assertEqualsWithDelta(300000.0, (float) $salesInvoice1->total_in_invoice_currency, 0.01);

        $saleDetail = DB::table('sales_invoice_details')
            ->where('sales_invoice_id', $salesInvoiceId1)->first();
        $this->assertEqualsWithDelta(20.0, (float) $saleDetail->quantity, 0.0001);
        $this->assertEqualsWithDelta(15000.0, (float) $saleDetail->price, 0.01);
        $this->assertEquals($this->pieceUnitId, (int) $saleDetail->unit_id, 'الوحدة من صف التوزيع (حبة)');

        // حركة بيع توزيع توثيقية (لا خصم مزدوج)
        $this->assertDatabaseHas('inventory_movements', [
            'source_type' => InventoryMovement::SOURCE_SALES_INVOICE,
            'source_id'   => $salesInvoiceId1,
            'movement_type' => InventoryMovement::TYPE_SALE_DISTRIBUTION,
        ]);

        // الرصيد لم يتغير (الخصم تم عند التوزيع): 105
        $this->assertEqualsWithDelta(105.0, $inventory->availableQuantity($this->itemId, $this->warehouseId, $this->kiloUnitId), 0.0001);

        // حالة التوزيع: إصدار جزئي لعميل1 فقط (صف من 2) → يبقى مسودة بحماية الإصدار الجزئي
        $this->assertEquals(1, DistributionDetail::where('distribution_id', $dist1Id)->whereNotNull('sales_invoice_id')->count());
        $this->assertEquals(Distribution::STATUS_DRAFT, Distribution::find($dist1Id)->status);

        // إصدار فاتورة عميل2 (10 كيلو) → التوزيع يصبح مفوتراً بالكامل
        $issueRes2 = $this->postJson('/operation/purchases/distribution/issue-invoice', [
            'customer_id'        => $this->customerIds[2],
            'distribution_ids'   => [$dist1Id],
            'payment_method'     => 1,
            'payment_account_id' => $this->cashAccountId,
        ])->assertOk()->assertJsonPath('success', true);

        $salesInvoiceId2 = (int) $issueRes2->json('sales_invoice_id');
        $salesInvoice2 = SalesInvoice::findOrFail($salesInvoiceId2);
        $this->assertEqualsWithDelta(120000.0, (float) $salesInvoice2->total_in_invoice_currency, 0.01);

        $saleDetail2 = DB::table('sales_invoice_details')
            ->where('sales_invoice_id', $salesInvoiceId2)->first();
        $this->assertEqualsWithDelta(10.0, (float) $saleDetail2->quantity, 0.0001);
        $this->assertEqualsWithDelta(12000.0, (float) $saleDetail2->price, 0.01);

        $this->assertEquals(2, DistributionDetail::where('distribution_id', $dist1Id)->whereNotNull('sales_invoice_id')->count());
        $this->assertEquals(Distribution::STATUS_INVOICED, Distribution::find($dist1Id)->status);

        // قيود فاتورتي الشراء باقية بعد إصدار فاتورتي البيع — كان
        // deleteByDocNumber يمسح قيود مستند آخر بنفس الرقم التسلسلي
        $this->assertSame(
            2,
            DB::table('journal_entries')->whereIn('docType', \App\Models\Purchases\PurchaseInvoice::journalDocTypeLabels())->count(),
            'قيود فاتورتي الشراء لم تُمسَ عند إصدار فواتير البيع'
        );
        $this->assertSame(
            2,
            DB::table('journal_entries')->whereIn('docType', \App\Models\Sales\SalesInvoice::journalDocTypeLabels())->count(),
            'قيدان لفاتورتي البيع من التوزيع موجودان'
        );

        /* ══════════ السيناريو 5: إلغاء ترحيل فاتورة شراء مُوزَّع منها ══════════ */
        // الصفوف مفوترة → الرفض برسالة فواتير المبيعات؛ حماية assertNoDownstreamDependencies
        $this->postJson("/operation/purchases/invoicesPurch/{$invoiceAId}/unpost")
            ->assertStatus(422)->assertJsonPath('message', function ($msg) {
                return str_contains($msg, 'لا يمكن إلغاء ترحيل') && str_contains($msg, 'تعتمد عليها');
            });
        $this->assertDatabaseHas('purchase_invoices', [
            'purchase_invoice_id' => $invoiceAId,
            'is_posted'           => 1,
        ], );

        /* ══════════ السيناريو 6: حذف فاتورة شراء ══════════ */
        // المرحّلة → مرفوضة
        $this->deleteJson("/operation/purchases/invoicesPurch/{$invoiceBId}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'مرحّلة'));

        // إلغاء الترحيل ثم الحذف (لا توزيعات عليها) → ناجح
        $this->postJson("/operation/purchases/invoicesPurch/{$invoiceBId}/unpost")->assertOk();
        $this->deleteJson("/operation/purchases/invoicesPurch/{$invoiceBId}")->assertOk();

        $this->assertDatabaseMissing('purchase_invoices', ['purchase_invoice_id' => $invoiceBId]);
        $this->assertDatabaseMissing('purchase_invoice_details', ['purchase_invoice_id' => $invoiceBId]);
        $this->assertDatabaseMissing('inventory_movements', [
            'source_type' => InventoryMovement::SOURCE_PURCHASE_INVOICE,
            'source_id'   => $invoiceBId,
        ]);

        // الرصيد بعد حذف الفاتورة B: 105 − 20 = 85
        $this->assertEqualsWithDelta(85.0, $inventory->availableQuantity($this->itemId, $this->warehouseId, $this->kiloUnitId), 0.0001);

        // قيد الفاتورة B حُذف معها، وقيد A وفواتير البيع باقية
        $this->assertSame(
            1,
            DB::table('journal_entries')->whereIn('docType', \App\Models\Purchases\PurchaseInvoice::journalDocTypeLabels())->count(),
            'قيد الفاتورة المحذوفة ذهب معها وقيد A باقٍ'
        );
        $this->assertSame(
            2,
            DB::table('journal_entries')->whereIn('docType', \App\Models\Sales\SalesInvoice::journalDocTypeLabels())->count(),
            'قيود فواتير البيع باقية'
        );

        /* ══════════ رفض وحدة غير مصنفة في التوزيع (تصميم unit_type) ══════════ */
        $detailsCountBefore = DistributionDetail::count();
        $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-11-29',
            'details'           => [
                [
                    'movement_detail_id' => $batchA->movement_detail_id,
                    'customer_id'        => $this->customerIds[2],
                    'type_id'            => $this->typeId,
                    'unit_id'            => $this->boxUnitId, // غير مصنفة ≠ وحدة الدفعة
                    'quantity'           => 2,
                    'sale_price'         => 9000,
                ],
            ],
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'راجع المدير'));

        $this->assertEquals($detailsCountBefore, DistributionDetail::count(), 'لا تُكتب صفوف عند الرفض');

        /* ══════════ السيناريو 7: تعديل توزيع فيه صفان مفوتران ══════════ */
        // توزيع 2 من الفاتورة A: 4 صفوف — صفان لعميل3 وصفان لعميل4
        $dist2Res = $this->postJson('/operation/purchases/distribution/save', [
            'distribution_date' => '2026-11-29',
            'details'           => [
                [
                    'movement_detail_id' => $batchA->movement_detail_id,
                    'customer_id'        => $this->customerIds[3],
                    'type_id'            => $this->typeId,
                    'unit_id'            => $this->pieceUnitId,
                    'unit_weight'        => 300,
                    'quantity'           => 5,
                    'sale_price'         => 14000,
                ],
                [
                    'movement_detail_id' => $batchA->movement_detail_id,
                    'customer_id'        => $this->customerIds[3],
                    'type_id'            => $this->typeId,
                    'unit_id'            => $this->kiloUnitId,
                    'quantity'           => 2,
                    'sale_price'         => 11000,
                ],
                [
                    'movement_detail_id' => $batchA->movement_detail_id,
                    'customer_id'        => $this->customerIds[4],
                    'type_id'            => $this->typeId,
                    'unit_id'            => $this->pieceUnitId,
                    'unit_weight'        => 200,
                    'quantity'           => 5,
                    'sale_price'         => 13000,
                ],
                [
                    'movement_detail_id' => $batchA->movement_detail_id,
                    'customer_id'        => $this->customerIds[4],
                    'type_id'            => $this->typeId,
                    'unit_id'            => $this->kiloUnitId,
                    'quantity'           => 3,
                    'sale_price'         => 12000,
                ],
            ],
        ])->assertOk()->assertJsonPath('success', true);

        $dist2Id = (int) $dist2Res->json('id');

        // إصدار فاتورة لصفوف عميل3 فقط (صفان) — عميل4 لم تُصدر له فاتورة
        $dist2Rows = DistributionDetail::where('distribution_id', $dist2Id)->get();
        $cust3DetailIds = $dist2Rows->where('customer_id', $this->customerIds[3])->pluck('id')->all();

        $this->postJson('/operation/purchases/distribution/issue-invoice', [
            'customer_id'        => $this->customerIds[3],
            'distribution_ids'   => [$dist2Id],
            'detail_ids'         => $cust3DetailIds,
            'payment_method'     => 1,
            'payment_account_id' => $this->cashAccountId,
        ])->assertOk()->assertJsonPath('success', true);

        $invoicedRowsCount = DistributionDetail::where('distribution_id', $dist2Id)
            ->whereNotNull('sales_invoice_id')->count();
        $this->assertEquals(2, $invoicedRowsCount, 'صفان مفوتران فقط');

        // تعديل بيانات عميل4 (الصفان غير المفوترين): تغيير الكمية والسعر
        $cust4Rows = DistributionDetail::where('distribution_id', $dist2Id)
            ->where('customer_id', $this->customerIds[4])
            ->get()->keyBy(fn ($r) => (int) $r->unit_id);

        $cust4PieceRow = $cust4Rows->get($this->pieceUnitId);
        $cust4KiloRow  = $cust4Rows->get($this->kiloUnitId);

        $this->putJson("/operation/purchases/distribution/distribution/{$dist2Id}/customer/{$this->customerIds[4]}/update", [
            'items' => [
                [
                    'id'         => $cust4PieceRow->id,
                    'quantity'   => 6,
                    'sale_price' => 13500,
                ],
                [
                    'id'         => $cust4KiloRow->id,
                    'quantity'   => 4,
                    'sale_price' => 12500,
                ],
            ],
        ])->assertOk()->assertJsonPath('success', true);

        // الصفوف المفوترة بقيت سليمة، والصفوف المعدلة حُدثت بالكمية الأساسية والإجمالي
        $dist2RowsAfter = DistributionDetail::where('distribution_id', $dist2Id)->get();
        $this->assertCount(4, $dist2RowsAfter, 'لا حذف للصفوف المفوترة');

        $cust3PieceAfter = $dist2RowsAfter->firstWhere('id', $cust3DetailIds[0]);
        $this->assertEqualsWithDelta(5.0, (float) $cust3PieceAfter->quantity, 0.0001);
        $this->assertEqualsWithDelta(14000.0, (float) $cust3PieceAfter->sale_price, 0.01);
        $this->assertNotNull($cust3PieceAfter->sales_invoice_id);

        $cust4PieceAfter = $dist2RowsAfter->firstWhere('id', $cust4PieceRow->id);
        $this->assertEqualsWithDelta(6.0, (float) $cust4PieceAfter->quantity, 0.0001);
        $this->assertEqualsWithDelta(13500.0, (float) $cust4PieceAfter->sale_price, 0.01);
        $this->assertEqualsWithDelta(81000.0, (float) $cust4PieceAfter->total, 0.01, 'الإجمالي أعيد حسابه 6 × 13,500');
        $this->assertEqualsWithDelta(1.2, (float) $cust4PieceAfter->quantity_base, 0.0001, '6 × 200 جم = 1.2 كيلو');
        $this->assertNull($cust4PieceAfter->sales_invoice_id);

        $cust4KiloAfter = $dist2RowsAfter->firstWhere('id', $cust4KiloRow->id);
        $this->assertEqualsWithDelta(4.0, (float) $cust4KiloAfter->quantity, 0.0001);
        $this->assertEqualsWithDelta(50000.0, (float) $cust4KiloAfter->total, 0.01);

        // حركة التوزيع أُعيد بناؤها: (5×0.3) + 2 + (6×0.2) + 4 = 8.7 كيلو
        $dist2Movement = InventoryMovement::query()
            ->where('source_type', InventoryMovement::SOURCE_DISTRIBUTION)
            ->where('source_id', $dist2Id)
            ->firstOrFail();
        $dist2Qty = $dist2Movement->details()->sum('quantity');
        $this->assertEqualsWithDelta(8.7, (float) $dist2Qty, 0.0001, 'حركة المخزون طابقت الصفوف المعدلة');

        // الرصيد: 85 (بعد حذف الفاتورة B) − 8.7 (توزيع 2) = 76.3 — خصم توزيع 1 (15) محسوب مسبقاً في الـ 85
        $this->assertEqualsWithDelta(76.3, $inventory->availableQuantity($this->itemId, $this->warehouseId, $this->kiloUnitId), 0.0001);

        /* ══════════ السيناريو 8 + 11: فاتورة بيع مباشرة بسعر مُغير ══════════ */
        $directSaleRes = $this->postJson('/operation/sales/invoices', [
            'invoice_number' => 'E2E-SINV-001',
            'invoice_date'   => '2026-11-29',
            'account_id'     => $this->customerAccountIds[2],
            'payment_method' => 1,
            'coin_id'        => $this->currencyId,
            'exchange_rate'  => 1,
            'statement'      => 'بيع مباشر E2E',
            'details'        => [
                [
                    'item_id'             => $this->itemId,
                    'type_id'             => $this->typeId,
                    'unit_id'             => $this->kiloUnitId,
                    'warehouse_id'        => $this->warehouseId,
                    'supplier_account_id' => $this->supplierAccountId, // دفعة الفاتورة A تتبع المورد
                    'quantity'            => 10,
                    'price'               => 13500, // سعر مُغيَّر عن الافتراضي
                    'cost_price'          => 10150,
                    'discount'            => 0,
                ],
            ],
        ])->assertStatus(201);

        $directSaleId = (int) $directSaleRes->json('sales_invoice_id')
            ?? (int) $directSaleRes->json('data.sales_invoice_id');

        $directSale = SalesInvoice::findOrFail($directSaleId);
        $this->assertEqualsWithDelta(135000.0, (float) $directSale->total_in_invoice_currency, 0.01);

        // الرصيد بعد البيع المباشر: 76.3 − 10 = 66.3
        $this->assertEqualsWithDelta(66.3, $inventory->availableQuantity($this->itemId, $this->warehouseId, $this->kiloUnitId), 0.0001);

        /* ══════════ السيناريو 9: مرتجعات من فاتورة موزَّعة ومباعة ══════════ */
        $purchaseDetailId = DB::table('purchase_invoice_details')
            ->where('purchase_invoice_id', $invoiceAId)->value('purchase_invoice_detail_id');

        // مرتجع شراء 10 كيلو من الفاتورة A الموزَّع منها
        $pReturnRes = $this->postJson('/operation/purchases/returns', [
            'return_number'                => 'E2E-PRET-001',
            'return_date'                  => '2026-11-29',
            'original_purchase_invoice_id' => $invoiceAId,
            'account_id'                   => $this->supplierAccountId,
            'payment_method'               => 1,
            'coin_id'                      => $this->currencyId,
            'exchange_rate'                => 1,
            'details'                      => [
                [
                    'purchase_invoice_detail_id' => $purchaseDetailId,
                    'unit_id'                    => $this->kiloUnitId,
                    'quantity'                   => 10,
                    'price'                      => 10000,
                    'discount'                   => 0,
                ],
            ],
        ])->assertStatus(201);

        $pReturnId = (int) ($pReturnRes->json('purchase_return_id')
            ?? $pReturnRes->json('data.purchase_return_id'));

        // مرتجع الشراء يُرحّل تلقائياً عند الحفظ (حفظ + ترحيل تلقائي في الخدمة)
        $this->assertDatabaseHas('purchase_returns', [
            'purchase_return_id' => $pReturnId,
            'is_posted'          => 1,
        ]);

        // الرصيد بعد مرتجع الشراء: 66.3 − 10 = 56.3
        $this->assertEqualsWithDelta(56.3, $inventory->availableQuantity($this->itemId, $this->warehouseId, $this->kiloUnitId), 0.0001);

        // قيد مرتجع الشراء انشأ ولم يمس قيود غيره بنفس الرقم التسلسلي
        $this->assertSame(
            1,
            DB::table('journal_entries')->whereIn('docType', \App\Models\Purchases\PurchaseReturn::journalDocTypeLabels())->count(),
            'قيد مرتجع الشراء موجود'
        );
        $this->assertSame(
            4,
            DB::table('journal_entries')->whereIn('docType', \App\Models\Sales\SalesInvoice::journalDocTypeLabels())->count(),
            'قيود فواتير البيع الأربع لم تُمسَ عند ترحيل مرتجع الشراء'
        );

        // مرتجع بيع من الفاتورة المباشرة (10 كيلو) — يعود للمخزن
        $saleDetailId = DB::table('sales_invoice_details')
            ->where('sales_invoice_id', $directSaleId)->value('sales_invoice_detail_id');

        $sReturnRes = $this->postJson('/operation/sales/returns', [
            'return_number'             => 'E2E-SRET-001',
            'return_date'               => '2026-11-29',
            'original_sales_invoice_id' => $directSaleId,
            'account_id'                => $this->customerAccountIds[2],
            'payment_method'            => 1,
            'coin_id'                   => $this->currencyId,
            'exchange_rate'             => 1,
            'details'                   => [
                [
                    'sales_invoice_detail_id' => $saleDetailId,
                    'quantity'                => 10,
                    'price'                   => 13500,
                    'discount'                => 0,
                ],
            ],
        ])->assertStatus(201);

        $sReturnId = (int) ($sReturnRes->json('sales_return_id')
            ?? $sReturnRes->json('data.sales_return_id'));

        // مرتجع البيع يُرحّل تلقائياً عند الحفظ أيضاً
        $this->assertDatabaseHas('sales_returns', [
            'sales_return_id' => $sReturnId,
            'is_posted'       => 1,
        ]);

        // الرصيد بعد مرتجع البيع: 56.3 + 10 = 66.3
        $this->assertEqualsWithDelta(66.3, $inventory->availableQuantity($this->itemId, $this->warehouseId, $this->kiloUnitId), 0.0001);

        /* ══════════ السيناريو 10: أرصدة المخازن وحركاتها ══════════ */
        // شاشة أرصدة الدفعات تعيد الرصيد المتبقي الحيّ لكل حاوية دفعة:
        //   100 (شراء) − 10 (مرتجع شراء) − 15 (توزيع 1) − 8.7 (توزيع 2)
        //   − 10 (بيع مباشر مرتبط بهذه الدفعة) = 56.3
        // ومرتجع البيع (10) يدخل دفعة جديدة مرتبطة بحركة البيع نفسها، فيبقى
        // إجمالي المخزون 56.3 + 10 = 66.3 — وهو نفس رصيد المحرك المؤكد أعلاه.
        // (قبل ربط البيع المباشر بدفعة المصدر كان صرف البيع لا يُخصم من الدفعة
        //  لأن نوعه مختلف عن نوع دفعة الشراء، فكانت الشاشة تُظهر 66.3 للدفعة
        //  وتغفل خروج البيع؛ الآن صار توزيع الدفعات مطابقاً لرصيد المحرك.)
        $balances = $this->getJson('/operation/movements/helpers/stock-balances')->assertOk();
        $purchaseBatchRow = collect($balances->json('data'))->first(fn ($r) =>
            (int) $r['item_id'] === $this->itemId
            && (int) $r['warehouse_id'] === $this->warehouseId
            && (int) $r['unit_id'] === $this->kiloUnitId
            && $r['type_id'] === null
            && abs((float) $r['quantity'] - 56.3) < 0.0001
        );
        $this->assertNotNull($purchaseBatchRow, 'دفعة الشراء ظاهرة في شاشة الأرصدة');
        $this->assertEqualsWithDelta(56.3, (float) $purchaseBatchRow['quantity'], 0.0001, 'الرصيد المتبقي لدفعة الشراء بعد مرتجع الشراء والتوزيعين والبيع المباشر');

        // إجمالي الأرصدة المعروضة = رصيد المحرك (المتبقي من الدفعة + دفعة مرتجع البيع)
        $screenTotal = collect($balances->json('data'))
            ->filter(fn ($r) => (int) $r['item_id'] === $this->itemId
                && (int) $r['warehouse_id'] === $this->warehouseId
                && (int) $r['unit_id'] === $this->kiloUnitId)
            ->sum(fn ($r) => (float) $r['quantity']);
        $this->assertEqualsWithDelta(66.3, (float) $screenTotal, 0.0001, 'إجمالي أرصدة الشاشة يطابق رصيد المحرك');

        // دفعة مرتجع البيع (10) ظاهرة كدفعة مستقلة مرتبطة بحركة البيع
        $returnedLotRow = collect($balances->json('data'))->first(fn ($r) =>
            (int) $r['item_id'] === $this->itemId
            && (int) $r['warehouse_id'] === $this->warehouseId
            && (int) $r['unit_id'] === $this->kiloUnitId
            && abs((float) $r['quantity'] - 10) < 0.0001
        );
        $this->assertNotNull($returnedLotRow, 'دفعة مرتجع البيع ظاهرة في شاشة الأرصدة');
        $this->assertEqualsWithDelta(10150.0, (float) $purchaseBatchRow['unit_cost'], 0.01, 'تكلفة الدفعة شاملة التكاليف');

        // سلسلة الأرصدة عبر المحرك الحقيقي (تم التحقق منها في كل خطوة أعلاه):
        // شراء 120 → حذف فاتورة B (−20) → توزيع 1 (−15) → توزيع 2 (−8.7)
        // → بيع مباشر (−10) → مرتجع شراء (−10) → مرتجع بيع (+10) = 66.3
        $this->assertEqualsWithDelta(66.3, $inventory->availableQuantity($this->itemId, $this->warehouseId, $this->kiloUnitId), 0.0001);

        // أنواع الحركات الظاهرة في السلسلة
        $this->assertDatabaseHas('inventory_movements', [
            'source_type' => InventoryMovement::SOURCE_PURCHASE_INVOICE,
            'source_id'   => $invoiceAId,
            'movement_type' => InventoryMovement::TYPE_PURCHASE,
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'source_type' => InventoryMovement::SOURCE_PURCHASE_RETURN,
            'source_id'   => $pReturnId,
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'source_type' => InventoryMovement::SOURCE_SALES_RETURN,
            'source_id'   => $sReturnId,
        ]);

        /* ══════════ السيناريو 12: كشف الحساب وتقارير الفواتير ══════════ */
        // فاتورة البيع من التوزيع تظهر في كشف حساب عميل1 بمبلغ 300,000
        // فاتورة التوزيع تُؤرَّخ بتاريخ التوزيع الفعلي (لا now)، فيجب أن يقع
        // ضمن نطاق كشف الحساب. النطاق مغطى لليوم احتياطاً.
        $stmt = $this->getJson("/reports/data/account-statement?account_id={$this->customerAccountIds[1]}&date_from=2026-11-01&date_to=" . now()->toDateString())
            ->assertOk();
        $this->assertTrue((bool) ($stmt->json('success') ?? true));
        $stmtRows = collect($stmt->json('rows') ?? collect($stmt->json('data.rows') ?? []));
        $this->assertNotEmpty($stmtRows, 'كشف الحساب فيه حركات');
        $stmtFlat = $stmtRows->toJson();
        $this->assertStringContainsString('300000', str_replace([',', '.00'], '', $stmtFlat), 'مبلغ فاتورة البيع 300,000 في الكشف');

        // تقرير فواتير الشراء يعكس الفاتورة A بتكاليفها (1,015,000)
        // الخدمة تولد رقماً تسلسلياً داخلياً — الرصيد مع التكاليف هو المهم
        $pReport = $this->getJson('/reports/data/purchase-invoices?date_from=2026-11-01&date_to=2026-11-30')->assertOk();
        $pFlat = json_encode($pReport->json());
        $this->assertStringContainsString('1015000', str_replace([',', '.00'], '', $pFlat), 'الإجمالي شامل التكاليف');
        $this->assertStringContainsString('S900', $pFlat, 'المورد ظاهر في التقرير');

        // تقرير فواتير البيع يعكس فاتورة التوزيع والمباشرة.
        // فواتير التوزيع تُؤرَّخ بتاريخ الإصدار (اليوم) لا بتاريخ التوزيع،
        // لذا النطاق يغطي اليوم؛ وضيق النطاق كان يُسقط فاتورة الـ300,000.
        $sReport = $this->getJson('/reports/data/sales-invoices?date_from=2026-11-01&date_to=' . now()->toDateString())->assertOk();
        $sFlat = str_replace([',', '.00'], '', json_encode($sReport->json()));
        $this->assertStringContainsString('300000', $sFlat);
        $this->assertStringContainsString('135000', $sFlat);

        /* ══════════ السيناريو 13: الداش بورد (توزيع + توريد) ══════════ */
        $dashData = $this->getJson('/dashboard/data')->assertOk();
        $distributionRows = collect($dashData->json('data.distribution') ?? []);
        $this->assertNotEmpty($distributionRows, 'جدول التوزيع في الداش بورد غير فارغ');

        // صفوف توزيع 1 (كل سطر تفصيل = صف) — مجموع line_total = 152,250
        $dist1Code = Distribution::find($dist1Id)->code;
        // كود التوزيع رقم متسلسل قصير ("1") — المطابقة النصية المباشرة كانت
        // تلتقط «مرتجع شراء رقم 1» أيضاً. نطابق عبارة التوزيع كاملة.
        $dist1Marker = 'توزيع رقم ' . $dist1Code;
        $dist1DashRows = $distributionRows->filter(fn ($r) => str_contains((string) ($r['statement'] ?? ''), $dist1Marker));
        $this->assertFalse($dist1DashRows->isEmpty(), "توزيع E2E ({ $dist1Code}) ظاهر في جدول التوزيع");
        $this->assertEqualsWithDelta(
            152250.0,
            $dist1DashRows->sum(fn ($r) => (float) $r['line_total']),
            0.01,
            'مجموع قيمة أسطر التوزيع في الداش بورد صحيح'
        );

        // جدول التوريد: سطر فاتورة الشراء (100 كيلو × 10,150 شاملة التكاليف)
        $supplyRows = collect($dashData->json('data.supply') ?? []);
        $this->assertNotEmpty($supplyRows, 'جدول التوريد غير فارغ');
        $supplyRow = $supplyRows->first(fn ($r) =>
            ($r['movement_type'] ?? '') === 'purchase'
            && abs(((float) ($r['quantity'] ?? 0)) - 100.0) < 0.0001
        );
        $this->assertNotNull($supplyRow, 'فاتورة الشراء (100 كيلو) ظاهرة في جدول التوريد');
        $this->assertEqualsWithDelta(1015000.0, (float) $supplyRow['line_total'], 0.01, 'قيمة التوريد شاملة التكاليف');

        $dashDaily = $this->getJson('/dashboard/distribution/daily?date=2026-11-29')->assertOk();
        $this->assertTrue((bool) ($dashDaily->json('success') ?? true));

        /* ══════════ السيناريو 11 (سعر التوزيع): تعديل سعر صف غير مفوتر عبر save ══════════ */
        // توزيع 2 مسودة (فوترة جزئية) — تعديل سعر صف عميل4 فقط، الصفوف المفوترة تحفظها الخدمة
        $cust4PieceRow = DistributionDetail::find($cust4PieceRow->id);
        $cust4KiloRow  = DistributionDetail::find($cust4KiloRow->id);

        $this->postJson('/operation/purchases/distribution/save', [
            'id'                => $dist2Id,
            'distribution_date' => '2026-11-29',
            'details'           => [
                [
                    'movement_detail_id' => $cust4PieceRow->movement_detail_id,
                    'customer_id'        => $this->customerIds[4],
                    'type_id'            => $cust4PieceRow->type_id,
                    'unit_id'            => $cust4PieceRow->unit_id,
                    'unit_weight'        => $cust4PieceRow->unit_weight,
                    'quantity'           => 6,
                    'sale_price'         => 14500, // سعر جديد بدون خطأ
                ],
                [
                    'movement_detail_id' => $cust4KiloRow->movement_detail_id,
                    'customer_id'        => $this->customerIds[4],
                    'type_id'            => $cust4KiloRow->type_id,
                    'unit_id'            => $cust4KiloRow->unit_id,
                    'quantity'           => 4,
                    'sale_price'         => 12500,
                ],
            ],
        ])->assertOk()->assertJsonPath('success', true);

        // save() يحذف الصفوف غير المفوترة ويعيد إنشاءها بمعرفات جديدة — نبحث بالصفات
        $pieceRowAfter = DistributionDetail::where('distribution_id', $dist2Id)
            ->where('customer_id', $this->customerIds[4])
            ->where('unit_id', $cust4PieceRow->unit_id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(14500.0, (float) $pieceRowAfter->sale_price, 0.01);
        $this->assertEqualsWithDelta(87000.0, (float) $pieceRowAfter->total, 0.01, 'الإجمالي أعيد حسابه 6 × 14,500');

        // الصفوف المفوترة لعيل 3 بقيت سليمة بعد إعادة الحفظ
        $cust3Still = DistributionDetail::find($cust3DetailIds[0]);
        $this->assertEqualsWithDelta(14000.0, (float) $cust3Still->sale_price, 0.01);
        $this->assertNotNull($cust3Still->sales_invoice_id);

        // الحماية: توزيع مفوتر بالكامل (توزيع 1) — الحفظ مرفوض
        $this->postJson('/operation/purchases/distribution/save', [
            'id'                => $dist1Id,
            'distribution_date' => '2026-11-29',
            'details'           => [
                [
                    'movement_detail_id' => $batchA->movement_detail_id,
                    'customer_id'        => $this->customerIds[1],
                    'type_id'            => $this->typeId,
                    'unit_id'            => $this->pieceUnitId,
                    'unit_weight'        => 250,
                    'quantity'           => 20,
                    'sale_price'         => 16000,
                ],
            ],
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'مفوتر'));
    }
}
