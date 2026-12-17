<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * بذر قاعدة البيانات الأساسية للنظام.
     *
     * يزرع دليل الحسابات والأدوار والصلاحيات والشاشات فقط، ويترك جدول
     * المستخدمين فارغاً عند التثبيت الأول لتظهر شاشة الإعداد الأولي (/setup)
     * للعميل في المتصفح لإنشاء حساب المدير بنفسه.
     *
     * (اختياري للمطورين: لتوليد مستخدم من الطرفية ضع SEED_ADMIN_USER=true في .env)
     */
    public function run(): void
    {
        // دليل الحسابات الكامل (الحسابات النظامية المطلوبة للترحيل)
        $this->call(ChartOfAccountsSeeder::class);

        // الأدوار والصلاحيات والشاشات الديناميكية (المستوى الثاني)
        $this->call(RolesPermissionsSeeder::class);

        if (filter_var(env('SEED_ADMIN_USER', false), FILTER_VALIDATE_BOOL)) {
            $adminEmail    = env('ADMIN_EMAIL', 'admin@erp.local');
            $generated     = ! env('ADMIN_PASSWORD');
            $adminPassword = $generated
                ? \Illuminate\Support\Str::password(16, symbols: true)
                : env('ADMIN_PASSWORD');

            User::updateOrCreate(
                ['email' => $adminEmail],
                [
                    'name'                 => 'مدير النظام',
                    'password'             => Hash::make($adminPassword),
                    'role'                 => User::ROLE_ADMIN,
                    'is_active'            => true,
                    'must_change_password' => $generated,
                ]
            );

            if ($generated) {
                $this->command?->warn('════════════════════');
                $this->command?->warn('كلمة مرور مدير النظام المولّدة (انسخها الآن — لن تُعرض مرة أخرى):');
                $this->command?->info("  {$adminPassword}");
                $this->command?->warn('سيُطلب منك تغييرها إجبارياً عند أول دخول.');
                $this->command?->warn('════════════════════');
            }
        }
    }
}
