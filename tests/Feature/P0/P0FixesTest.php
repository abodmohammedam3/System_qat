<?php

namespace Tests\Feature\P0;

use App\Models\Accounting\CharAccount;
use App\Models\Role;
use App\Models\User;
use App\Services\JournalEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبارات إصلاحات المرحلة الأولى (P0) — تمنع الانحدار:
 *  - الدور الديناميكي (role_id) يُحفظ فعلياً.
 *  - دور غير موجود يرجع 422 لا 500 (استيراد ValidationException).
 *  - إعادة تعيين كلمة المرور تفرض تغييرها.
 *  - تصدير البيانات محمي بالصلاحية (المشاهد ممنوع).
 *  - الحركات اليدوية: الأنواع المعتمدة فقط، بلا مصدر، وبلا صرف فوق المتاح.
 *  - القيود تبقى متوازنة بعد التقريب والتخزين.
 */
class P0FixesTest extends TestCase
{
    use RefreshDatabase;

    // =========================================================
    // المستخدمون والأدوار
    // =========================================================

    public function test_role_id_is_persisted_when_creating_a_user(): void
    {
        $role = Role::create([
            'name'      => 'مدير مخازن',
            'slug'      => 'warehouse_manager',
            'is_system' => false,
        ]);

        $response = $this->postJson('/settings/users', [
            'name'     => 'مستخدم اختبار',
            'email'    => 'role-test@example.com',
            'password' => 'Secret12345',
            'role'     => $role->name,
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email'   => 'role-test@example.com',
            'role'    => 'warehouse_manager',
            'role_id' => $role->id,
        ]);
    }

    public function test_role_change_updates_role_id(): void
    {
        $role = Role::create([
            'name'      => 'مشرف',
            'slug'      => 'supervisor',
            'is_system' => false,
        ]);

        $user = User::create([
            'name'      => 'مستخدم',
            'email'     => 'update-role@example.com',
            'password'  => 'Secret12345',
            'role'      => User::ROLE_VIEWER,
            'is_active' => true,
        ]);

        $this->putJson("/settings/users/{$user->id}", [
            'name'  => 'مستخدم',
            'email' => 'update-role@example.com',
            'role'  => $role->slug,
        ])->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'id'      => $user->id,
            'role'    => 'supervisor',
            'role_id' => $role->id,
        ]);
    }

    public function test_unknown_role_returns_422_not_500(): void
    {
        $response = $this->postJson('/settings/users', [
            'name'     => 'مستخدم',
            'email'    => 'bad-role@example.com',
            'password' => 'Secret12345',
            'role'     => 'دور غير موجود',
        ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('role', $response->json('errors'));
        $this->assertDatabaseMissing('users', ['email' => 'bad-role@example.com']);
    }

    public function test_reset_password_forces_password_change(): void
    {
        $user = User::create([
            'name'      => 'مستخدم',
            'email'     => 'reset@example.com',
            'password'  => 'Secret12345',
            'role'      => User::ROLE_ACCOUNTANT,
            'is_active' => true,
        ]);

        $this->postJson("/settings/users/{$user->id}/reset-password")
            ->assertStatus(200);

        $this->assertTrue((bool) $user->fresh()->must_change_password);
    }

    // =========================================================
    // صلاحية التصدير
    // =========================================================

    public function test_viewer_cannot_export_entities(): void
    {
        $viewer = User::create([
            'name'      => 'مشاهد',
            'email'     => 'viewer@example.com',
            'password'  => 'Secret12345',
            'role'      => User::ROLE_VIEWER,
            'is_active' => true,
        ]);

        $this->actingAs($viewer)
            ->get('/admin/export/units')
            ->assertStatus(403);
    }

    public function test_accountant_can_reach_export_endpoint(): void
    {
        $accountant = User::create([
            'name'      => 'محاسب',
            'email'     => 'accountant@example.com',
            'password'  => 'Secret12345',
            'role'      => User::ROLE_ACCOUNTANT,
            'is_active' => true,
        ]);

        // الوصول مسموح (لا 403) — محتوى الملف نفسه يعتمد على الجداول.
        $status = $this->actingAs($accountant)
            ->get('/admin/export/units')
            ->getStatusCode();

        $this->assertNotSame(403, $status);
    }

    // =========================================================
    // الحركات المخزنية اليدوية
    // =========================================================

    public function test_manual_sale_and_purchase_movements_are_rejected(): void
    {
        $this->withoutMiddleware();

        $setup = $this->createInventorySetup();

        foreach (['sale', 'purchase', 'sale_return', 'purchase_return', 'sorting_out'] as $type) {
            $this->postJson('/operation/movements', [
                'movement_type' => $type,
                'movement_date' => now()->format('Y-m-d'),
                'warehouse_id'  => $setup['warehouse_id'],
                'details'       => [[
                    'item_id'      => $setup['item_id'],
                    'warehouse_id' => $setup['warehouse_id'],
                    'quantity'     => 1,
                    'unit_cost'    => 10,
                ]],
            ])->assertStatus(422);
        }

        $this->assertSame(0, DB::table('inventory_movements')->count());
    }

    public function test_manual_issue_cannot_exceed_available_quantity(): void
    {
        $this->withoutMiddleware();

        $setup = $this->createInventorySetup();

        // توريد 5 وحدات
        $this->postJson('/operation/movements', [
            'movement_type' => 'supply',
            'movement_date' => now()->format('Y-m-d'),
            'warehouse_id'  => $setup['warehouse_id'],
            'details'       => [[
                'item_id'      => $setup['item_id'],
                'warehouse_id' => $setup['warehouse_id'],
                'quantity'     => 5,
                'unit_cost'    => 10,
            ]],
        ])->assertStatus(201);

        // صرف 6 وحدات → رفض
        $response = $this->postJson('/operation/movements', [
            'movement_type' => 'issue',
            'movement_date' => now()->format('Y-m-d'),
            'warehouse_id'  => $setup['warehouse_id'],
            'details'       => [[
                'item_id'      => $setup['item_id'],
                'warehouse_id' => $setup['warehouse_id'],
                'quantity'     => 6,
                'unit_cost'    => 10,
            ]],
        ]);

        $response->assertStatus(422);

        // صرف 5 وحدات → نجاح، والرصيد صفر
        $this->postJson('/operation/movements', [
            'movement_type' => 'issue',
            'movement_date' => now()->format('Y-m-d'),
            'warehouse_id'  => $setup['warehouse_id'],
            'details'       => [[
                'item_id'      => $setup['item_id'],
                'warehouse_id' => $setup['warehouse_id'],
                'quantity'     => 5,
                'unit_cost'    => 10,
            ]],
        ])->assertStatus(201);

        $available = app(\App\Services\Inventory\InventoryService::class)
            ->availableQuantity($setup['item_id'], $setup['warehouse_id']);

        $this->assertEqualsWithDelta(0.0, $available, 0.000001);
    }

    // =========================================================
    // تقريب القيود
    // =========================================================

    public function test_journal_entry_is_balanced_after_rounding_and_storage(): void
    {
        DB::table('coins')->insert([
            'coinsName'         => 'ريال يمني',
            'coinsCode'         => 'YER',
            'coinsExchangeRate' => 1,
            'coinsSystem'       => 1,
        ]);

        $debitAccount = CharAccount::create([
            'accCode'    => '9001',
            'accName'    => 'حساب مدين',
            'nature'     => 0,
            'isPostable' => 1,
        ]);

        $creditAccountOne = CharAccount::create([
            'accCode'    => '9002',
            'accName'    => 'حساب دائن 1',
            'nature'     => 1,
            'isPostable' => 1,
        ]);

        $creditAccountTwo = CharAccount::create([
            'accCode'    => '9003',
            'accName'    => 'حساب دائن 2',
            'nature'     => 1,
            'isPostable' => 1,
        ]);

        // مبالغ بست منازل: مجموعها متوازن قبل التقريب لكن تقريب كل سطر
        // على حدة يخلق فرق قرش — يجب أن يُسوّى قبل التخزين.
        $entryID = JournalEntryService::create([
            'entryDate' => now()->toDateString(),
            'docType'   => 'test',
            'docNumber' => 'P0-ROUND-1',
            'lines'     => [
                [
                    'accountID'   => $debitAccount->accountID,
                    'localDebit'  => 10.006,
                    'localCredit' => 0,
                ],
                [
                    'accountID'   => $creditAccountOne->accountID,
                    'localDebit'  => 0,
                    'localCredit' => 5.002,
                ],
                [
                    'accountID'   => $creditAccountTwo->accountID,
                    'localDebit'  => 0,
                    'localCredit' => 5.003,
                ],
            ],
        ]);

        $this->assertNotNull($entryID);

        $totals = DB::table('journal_entry_lines')
            ->where('entryID', $entryID)
            ->selectRaw('ROUND(SUM(localDebit), 2) AS debit, ROUND(SUM(localCredit), 2) AS credit')
            ->first();

        // 10.006 → 10.01 مدين، والدائن 5.002 + 5.003 → 5.00 + 5.00 = 10.00،
        // فيُسوّى فرق القرش على أكبر سطر مدين ويُخزَّن القيد متوازناً.
        $this->assertEquals(10.00, (float) $totals->debit);
        $this->assertEquals((float) $totals->debit, (float) $totals->credit);

        // كل المبالغ المخزنة بمنزلتين فقط
        $rows = DB::table('journal_entry_lines')->where('entryID', $entryID)->get();

        foreach ($rows as $row) {
            foreach (['localDebit', 'localCredit'] as $field) {
                $this->assertSame(round((float) $row->{$field}, 2), (float) $row->{$field});
            }
        }
    }

    // =========================================================
    // أدوات
    // =========================================================

    /**
     * @return array{item_id:int, warehouse_id:int}
     */
    private function createInventorySetup(): array
    {
        $accountId = DB::table('characcount')->insertGetId([
            'accCode' => 'W-P0',
            'accName' => 'حساب مخزن اختبار',
        ]);

        $warehouseId = DB::table('stocks')->insertGetId([
            'StockName' => 'مخزن اختبار',
            'accountID' => $accountId,
        ]);

        $itemId = DB::table('items')->insertGetId([
            'itemName2' => 'صنف اختبار',
        ]);

        return ['item_id' => $itemId, 'warehouse_id' => $warehouseId];
    }
}
