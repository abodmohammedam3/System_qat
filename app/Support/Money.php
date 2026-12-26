<?php

namespace App\Support;

/**
 * تنسيق القيم المالية الموحّد — للعرض فقط ولا يغيّر دقة التخزين.
 *
 * أمثلة:
 *   100     -> "100.00"
 *   100.5   -> "100.50"
 *   100.567 -> "100.57"
 */
class Money
{
    public static function format($value, int $decimals = 2): string
    {
        return number_format((float) $value, $decimals, '.', '');
    }

    /**
     * رمز عملة النظام (مثال: YER) — لعرضه في عناوين الأعمدة بدل كلمة «الأساس».
     * إن لم توجد عملة معلمة coinsSystem=1 يُرجع أول عملة، وإلا نصاً محايداً.
     */
    public static function systemCode(): string
    {
        try {
            $code = \Illuminate\Support\Facades\DB::table('coins')
                ->where('coinsSystem', 1)
                ->orderBy('coinsID')
                ->value('coinsCode');

            if (! $code) {
                $code = \Illuminate\Support\Facades\DB::table('coins')
                    ->orderBy('coinsID')
                    ->value('coinsCode');
            }

            if ($code) {
                return (string) $code;
            }
        } catch (\Throwable $e) {
            // جدول العملات غير متاح (بيئة ناقصة) — نكمل بالنص المحايد
        }

        return 'العملة المحلية';
    }
}
