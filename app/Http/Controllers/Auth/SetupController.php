<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SystemAccessSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * شاشة الإعداد الأولي للنظام (First-Time Setup).
 *
 * تظهر تلقائياً فقط عندما يكون جدول users فارغاً بالكامل (عند التثبيت الأول
 * للعميل) ليتمكن من إنشاء حساب مدير النظام الأول من المتصفح دون الحاجة لأي
 * أوامر طرفية، وتُغلق نهائياً بمجرد وجود أول مستخدم.
 */
class SetupController extends Controller
{
    public function show(): View|RedirectResponse
    {
        if (User::query()->exists()) {
            return redirect()->route('login');
        }

        return view('auth.setup');
    }

    public function store(Request $request): RedirectResponse
    {
        if (User::query()->exists()) {
            return redirect()->route('login')
                ->with('error', 'تم إعداد النظام مسبقاً — سجّل الدخول بحسابك');
        }

        $validated = $request->validate([
            'name'     => ['required', 'string', 'max:100'],
            'email'    => ['required', 'string', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'name.required'      => 'الاسم مطلوب',
            'email.required'     => 'البريد الإلكتروني مطلوب',
            'email.email'        => 'صيغة البريد الإلكتروني غير صحيحة',
            'email.unique'       => 'هذا البريد مسجل بالفعل',
            'password.required'  => 'كلمة المرور مطلوبة',
            'password.min'       => 'كلمة المرور يجب أن تكون 8 أحرف على الأقل',
            'password.confirmed' => 'تأكيد كلمة المرور غير مطابق',
        ]);

        $user = DB::transaction(function () use ($validated) {
            if (User::query()->lockForUpdate()->exists()) {
                return null;
            }

            app(SystemAccessSyncService::class)->syncAll();

            return User::create([
                'name'                 => $validated['name'],
                'email'                => $validated['email'],
                'password'             => Hash::make($validated['password']),
                'role'                 => User::ROLE_ADMIN,
                'is_active'            => true,
                'must_change_password' => false,
                'last_login_at'        => now(),
            ]);
        });

        if (! $user) {
            return redirect()->route('login')
                ->with('error', 'تم إعداد النظام مسبقاً — سجّل الدخول بحسابك');
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')
            ->with('success', 'تم إنشاء حساب مدير النظام وتفعيل الصلاحيات بنجاح');
    }
}

