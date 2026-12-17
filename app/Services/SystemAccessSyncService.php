<?php

namespace App\Services;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Screen;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * خدمة المزامنة الذاتية للأدوار والصلاحيات والشاشات (Self-Healing).
 *
 * تضمن عدم ظهور شاشة الصلاحيات فارغة أبداً بعد التثبيت الجديد، أو تفريغ
 * قاعدة البيانات، أو إنشاء مستخدم برمجياً، أو إضافة شاشات جديدة في
 * config/screens.php.
 */
class SystemAccessSyncService
{
    /**
     * يضمن وجود البيانات الأساسية (الأدوار والشاشات) عند فراغ الجداول.
     */
    public function ensureSynced(): void
    {
        if (! Schema::hasTable('screens') || ! Schema::hasTable('roles')) {
            return;
        }

        $screensCount = Screen::query()->count();
        $rolesCount   = Role::query()->count();

        if ($screensCount === 0 || $rolesCount === 0) {
            $this->syncAll();
        }
    }

    /**
     * مزامنة شاملة لكل من الشاشات والأدوار والصلاحيات وربط المستخدمين.
     */
    public function syncAll(bool $forcePermissions = false): void
    {
        $this->syncScreens();
        $this->syncRolesAndPermissions($forcePermissions);
        $this->backfillUsersRoleId();
    }

    /**
     * مزامنة جدول screens من config/screens.php دون المساس بتخصيصات role_screen.
     */
    public function syncScreens(): void
    {
        if (! Schema::hasTable('screens')) {
            return;
        }

        foreach (config('screens', []) as $i => $row) {
            Screen::updateOrCreate(
                ['key' => $row['key']],
                [
                    'name'   => $row['name'],
                    'group'  => $row['group'],
                    'locked' => (bool) ($row['locked'] ?? false),
                    'sort'   => $i,
                ]
            );
        }
    }

    /**
     * ضمان وجود الأدوار النظامية الأساسية والصلاحيات من config/permissions.php.
     */
    public function syncRolesAndPermissions(bool $forcePermissions = false): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions')) {
            return;
        }

        $admin = Role::firstOrCreate(
            ['slug' => User::ROLE_ADMIN],
            ['name' => 'مدير النظام', 'is_system' => true]
        );
        $accountant = Role::firstOrCreate(
            ['slug' => User::ROLE_ACCOUNTANT],
            ['name' => 'محاسب', 'is_system' => true]
        );
        $viewer = Role::firstOrCreate(
            ['slug' => User::ROLE_VIEWER],
            ['name' => 'مشاهد فقط', 'is_system' => true]
        );

        $all = collect(config('permissions', []))
            ->filter(fn ($v) => is_array($v))
            ->flatMap(fn (array $actions) => array_values($actions))
            ->unique()
            ->values();

        $permissions = $all->map(fn (string $slug) => Permission::updateOrCreate(
            ['slug' => $slug],
            ['module' => str($slug)->before('.')->toString()]
        ));

        // مدير النظام يملك كل الصلاحيات دائماً
        $admin->permissions()->sync($permissions->pluck('id'));

        $operationalModules = [
            'purchase_invoices',
            'purchase_returns',
            'sales_invoices',
            'sales_returns',
            'payment_vouchers',
            'receipt_vouchers',
        ];

        $accountantSlugs = $permissions
            ->filter(fn (Permission $p) => in_array($p->module, $operationalModules, true))
            ->pluck('slug');

        if ($forcePermissions || $accountant->wasRecentlyCreated || ! $accountant->permissions()->exists()) {
            $accountant->permissions()->sync(
                Permission::whereIn('slug', $accountantSlugs)->pluck('id')
            );
        }

        $viewerSlugs = $accountantSlugs
            ->filter(fn (string $slug) => str($slug)->endsWith('.view') || str($slug)->endsWith('.print'));

        if ($forcePermissions || $viewer->wasRecentlyCreated || ! $viewer->permissions()->exists()) {
            $viewer->permissions()->sync(
                Permission::whereIn('slug', $viewerSlugs)->pluck('id')
            );
        }
    }

    /**
     * ربط أي مستخدم لا يملك role_id بالدور المطابق لعمود role النصي.
     */
    public function backfillUsersRoleId(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'role_id') || ! Schema::hasTable('roles')) {
            return;
        }

        $roles = Role::query()->pluck('id', 'slug');

        foreach ($roles as $slug => $roleId) {
            User::query()
                ->where('role', $slug)
                ->whereNull('role_id')
                ->update(['role_id' => $roleId]);
        }
    }

    /**
     * تهيئة صفوف افتراضية في role_screen لدور جديد بحيث يتطابق سلوك الميدلوير
     * مع ما يظهر في المصفوفة (عرض فقط مفعل افتراضياً والبقية معطلة).
     */
    public function seedDefaultScreensForRole(Role $role): void
    {
        if (! Schema::hasTable('screens') || ! Schema::hasTable('role_screen')) {
            return;
        }

        $screenIds = Screen::query()->pluck('id');
        if ($screenIds->isEmpty()) {
            return;
        }

        $defaults = [];
        foreach ($screenIds as $screenId) {
            $defaults[$screenId] = [
                'view'   => true,
                'create' => false,
                'update' => false,
                'delete' => false,
                'print'  => false,
                'hidden' => false,
            ];
        }

        $role->screens()->syncWithoutDetaching($defaults);
    }
}

