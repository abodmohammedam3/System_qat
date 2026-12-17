<?php

namespace Database\Seeders;

use App\Services\SystemAccessSyncService;
use Illuminate\Database\Seeder;

/**
 * يزرع جدول screens من config/screens.php (المصدر الوحيد).
 * يشغَّل تلقائياً بعد كل تحديث للسجل — idempotent عبر updateOrCreate.
 */
class ScreensSeeder extends Seeder
{
    public function run(): void
    {
        app(SystemAccessSyncService::class)->syncScreens();
    }
}
