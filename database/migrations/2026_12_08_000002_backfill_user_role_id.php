<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ربط المستخدمين القدامى بأدوارهم الديناميكية.
 *
 * كان الحفظ لا يمرّر role_id (غير موجود في $fillable)، فبقي مستخدمون
 * بلا ربط رغم تطابق عمود role النصي مع slug الدور. الربط مطلوب حتى
 * تُطبَّق مصفوفة الشاشات والصلاحيات الديناميكية فعلياً.
 *
 * لا يغيّر الدور النصي ولا يمس أي بيانات أخرى، ويتجاهل أي مستخدم
 * لا يوجد له دور مطابق.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('roles')->pluck('id', 'slug');

        foreach ($roles as $slug => $roleId) {
            DB::table('users')
                ->whereNull('role_id')
                ->where('role', $slug)
                ->update(['role_id' => $roleId]);
        }
    }

    public function down(): void
    {
        // لا يمكن تحديد من كان role_id فارغاً أصلاً بعد التعبئة —
        // لا تراجع تلقائي حتى لا نمس ربطاً صحيحاً.
    }
};
