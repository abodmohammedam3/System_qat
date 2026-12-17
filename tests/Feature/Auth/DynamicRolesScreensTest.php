<?php

namespace Tests\Feature\Auth;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Screen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DynamicRolesScreensTest extends TestCase
{
    use RefreshDatabase;

    public function test_programmatic_user_on_empty_tables_auto_syncs_roles_and_screens(): void
    {
        // محاكاة مسح جميع البيانات من جداول الصلاحيات والشاشات
        DB::table('role_screen')->delete();
        DB::table('role_permission')->delete();
        DB::table('screens')->delete();
        DB::table('permissions')->delete();
        DB::table('roles')->delete();
        DB::table('users')->delete();

        $this->assertSame(0, Screen::count());
        $this->assertSame(0, Role::count());

        // إنشاء مستخدم برمجياً بتمرير role نصي فقط دون role_id
        $admin = User::create([
            'name'      => 'مدير برمجي',
            'email'     => 'prog-admin@erp.local',
            'password'  => Hash::make('Secret@1234'),
            'role'      => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        // يجب أن يكون النظام قد زامن الأدوار والشاشات وربط role_id تلقائياً
        $this->assertNotNull($admin->role_id);
        $this->assertGreaterThan(0, Role::count());
        $this->assertCount(count(config('screens', [])), Screen::all());

        // فتح مصفوفة الأدوار والشاشات يعيد كل الشاشات المعرفة في config/screens.php
        $res = $this->actingAs($admin)->getJson('/settings/users/roles');
        $res->assertOk()
            ->assertJsonPath('success', true);

        $returnedScreens = collect($res->json('groups'))
            ->flatMap(fn ($g) => $g['screens'])
            ->pluck('key')
            ->all();

        $expectedScreens = collect(config('screens', []))->pluck('key')->all();
        $this->assertEqualsCanonicalizing($expectedScreens, $returnedScreens);
    }

    public function test_roles_matrix_self_heals_if_screens_table_was_wiped(): void
    {
        $admin = User::create([
            'name'      => 'مدير النظام',
            'email'     => 'admin-heal@erp.local',
            'password'  => Hash::make('Secret@1234'),
            'role'      => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        // مسح جدول الشاشات فقط بعد الإنشاء
        DB::table('role_screen')->delete();
        DB::table('screens')->delete();
        $this->assertSame(0, Screen::count());

        $res = $this->actingAs($admin)->getJson('/settings/users/roles');
        $res->assertOk()->assertJsonPath('success', true);

        $this->assertCount(count(config('screens', [])), Screen::all());
    }

    public function test_new_dynamic_role_gets_default_screens_and_enforces_permissions(): void
    {
        $admin = User::create([
            'name'      => 'مدير النظام',
            'email'     => 'admin-dyn@erp.local',
            'password'  => Hash::make('Secret@1234'),
            'role'      => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        // إنشاء دور ديناميكي جديد
        $createRoleRes = $this->actingAs($admin)->postJson('/settings/users/roles', [
            'name' => 'أمين مخزون',
        ]);
        $createRoleRes->assertCreated()->assertJsonPath('success', true);

        $roleId = $createRoleRes->json('role.id');
        $role   = Role::findOrFail($roleId);

        // التأكد من زرع كل الشاشات للدور الجديد بالقيم الافتراضية (view=true, create=false)
        $this->assertCount(Screen::count(), $role->screens()->get());
        $customersPivot = $role->screens()->where('screens.key', 'customers')->first()?->pivot;
        $this->assertNotNull($customersPivot);
        $this->assertTrue((bool) $customersPivot->view);
        $this->assertFalse((bool) $customersPivot->create);
        $this->assertFalse((bool) $customersPivot->hidden);

        // إنشاء مستخدم بهذا الدور الجديد
        $staff = User::create([
            'name'      => 'موظف مخزون',
            'email'     => 'staff@erp.local',
            'password'  => Hash::make('Secret@1234'),
            'role'      => $role->slug,
            'role_id'   => $role->id,
            'is_active' => true,
        ]);

        // الموظف يمكنه عرض شاشة العملاء (view=true)
        $this->actingAs($staff)->get('/setting/customers')->assertOk();

        // الموظف ممنوع من الإضافة (create=false) في شاشة العملاء عبر EnsureScreenAccess
        $this->actingAs($staff)->postJson('/setting/customers', [])->assertStatus(403);

        // المدير يمنح صلاحية الإضافة (create=true) للدور الجديد على شاشة العملاء
        $this->actingAs($admin)->putJson("/settings/users/roles/{$roleId}/screen", [
            'screen' => 'customers',
            'field'  => 'create',
            'value'  => true,
        ])->assertOk()->assertJsonPath('success', true);

        // إعادة جلب المصفوفة لا تلغي التخصيص
        $this->actingAs($admin)->getJson('/settings/users/roles')->assertOk();
        $updatedPivot = $role->screens()->where('screens.key', 'customers')->first()?->pivot;
        $this->assertTrue((bool) $updatedPivot->create);

        // المدير يخفي شاشة العملاء عن الدور الجديد (hidden=true)
        $this->actingAs($admin)->putJson("/settings/users/roles/{$roleId}/screen", [
            'screen' => 'customers',
            'field'  => 'hidden',
            'value'  => true,
        ])->assertOk();

        // يتم منع الموظف من فتح الشاشة بـ 403
        $this->actingAs($staff)->get('/setting/customers')->assertStatus(403);
    }

    public function test_raw_db_inserted_user_without_role_id_is_backfilled_automatically(): void
    {
        $admin = User::create([
            'name'      => 'مدير النظام',
            'email'     => 'admin-bf@erp.local',
            'password'  => Hash::make('Secret@1234'),
            'role'      => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        // إدخال مستخدم مباشرة في قاعدة البيانات بدون role_id
        $rawUserId = DB::table('users')->insertGetId([
            'name'       => 'محاسب مباشر',
            'email'      => 'raw-acc@erp.local',
            'password'   => Hash::make('Secret@1234'),
            'role'       => User::ROLE_ACCOUNTANT,
            'role_id'    => null,
            'is_active'  => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)->getJson('/settings/users/roles')->assertOk();

        $accountantRoleId = Role::where('slug', User::ROLE_ACCOUNTANT)->value('id');
        $this->assertSame($accountantRoleId, User::find($rawUserId)?->role_id);
    }

    public function test_system_settings_can_be_hidden_for_non_admin_but_not_admin(): void
    {
        $admin = User::create([
            'name'      => 'مدير النظام',
            'email'     => 'admin-sys@erp.local',
            'password'  => Hash::make('Secret@1234'),
            'role'      => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $adminRole      = Role::where('slug', User::ROLE_ADMIN)->firstOrFail();
        $accountantRole = Role::where('slug', User::ROLE_ACCOUNTANT)->firstOrFail();

        // لا يمكن إخفاء إعدادات النظام عن مدير النظام ولا إخفاء لوحة المعلومات
        $this->actingAs($admin)->putJson("/settings/users/roles/{$adminRole->id}/screen", [
            'screen' => 'systemSettings',
            'field'  => 'hidden',
            'value'  => true,
        ])->assertStatus(422);

        $this->actingAs($admin)->putJson("/settings/users/roles/{$accountantRole->id}/screen", [
            'screen' => 'dashboard',
            'field'  => 'hidden',
            'value'  => true,
        ])->assertStatus(422);

        // يمكن إخفاء إعدادات النظام عن الأدوار غير الإدارية (مثل المحاسب)
        $this->actingAs($admin)->putJson("/settings/users/roles/{$accountantRole->id}/screen", [
            'screen' => 'systemSettings',
            'field'  => 'hidden',
            'value'  => true,
        ])->assertOk()->assertJsonPath('success', true);

        $accountant = User::create([
            'name'      => 'محاسب',
            'email'     => 'acc-sys@erp.local',
            'password'  => Hash::make('Secret@1234'),
            'role'      => User::ROLE_ACCOUNTANT,
            'role_id'   => $accountantRole->id,
            'is_active' => true,
        ]);

        // المحاسب يُمنع من فتح إعدادات النظام بـ 403
        $this->actingAs($accountant)->get('/settings/system')->assertStatus(403);

        // في السايدبار (مثلاً عند فتح لوحة المعلومات)، رابط إعدادات النظام لا يظهر للمحاسب
        $dashboardRes = $this->actingAs($accountant)->get('/dashboard');
        $dashboardRes->assertOk();
        $dashboardRes->assertDontSee('/settings/system');
    }
}

