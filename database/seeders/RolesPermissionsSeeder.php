<?php

namespace Database\Seeders;

use App\Services\SystemAccessSyncService;
use Illuminate\Database\Seeder;

/**
 * المستوى الثاني — بذر الأدوار والصلاحيات الديناميكية.
 */
class RolesPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(SystemAccessSyncService::class)->syncAll(forcePermissions: true);
    }
}
