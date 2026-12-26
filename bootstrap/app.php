<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // ═══════════════════════════════════════════════════════
        // المصادقة الإلزامية على كل مسارات web (الفحص F-01)
        // الإصلاح: يعمل الآن في append (بعد StartSession) حتى تُقرأ
        // كوكي الجلسة قبل التحقق — كان في prepend فكانت Auth::check()
        // ترجع false دائماً ويعيد التحويل إلى /login بلا توقف.
        // ═══════════════════════════════════════════════════════
        $middleware->web(append: [
            \App\Http\Middleware\EnsureAuthenticated::class,
            \App\Http\Middleware\EnsureScreenAccess::class,
            \App\Http\Middleware\ReleaseSessionLock::class,
        ]);

        // ملاحظة أداء: EnsureWorkerAlive كان يعمل على كل طلب ويلمس الكاش/قاعدة البيانات.
        // أُخرج من مجموعة web مؤقتاً (لا يوجد Worker/طابور backups مفعّل حالياً).
        // لإعادة تفعيله: أضف \App\Http\Middleware\EnsureWorkerAlive::class مرة أخرى هنا.

        $middleware->alias([
            'can-manage-backup' => \App\Http\Middleware\CanManageBackup::class,
            'admin'             => \App\Http\Middleware\EnsureAdmin::class,
        ]);

        // السماح بمتابعة عمليات النسخ الاحتياطي وتنزيل النتائج
        // حتى أثناء وضع الصيانة (الذي يُفعَّل أثناء الاستيراد في الإنتاج)
        $middleware->preventRequestsDuringMaintenance(except: [
            'settings/system/backup/operations/*',
            'settings/system/backup/download/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\App\Exceptions\InsufficientBalanceException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok'        => false,
                    'message'   => $e->getMessage(),
                    'code'      => 'INSUFFICIENT_BALANCE',
                    'accountID' => $e->accountId,
                    'available' => $e->available,
                    'required'  => $e->required,
                ], 422);
            }
            return null;
        });

        $exceptions->render(function (\App\Exceptions\PeriodClosedException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok'      => false,
                    'message' => $e->getMessage(),
                    'code'    => 'PERIOD_CLOSED',
                ], 422);
            }
            return null;
        });
    })->create();