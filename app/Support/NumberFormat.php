<?php

namespace App\Support;

/**
 * تنسيق الأرقام الموحّد على الخادم.
 *
 * القواعد (المشكلة 13):
 *  - المبالغ والأسعار والكميات: منزلتان عشريتان فقط مثل 100.00 (مع فواصل الآلاف).
 *  - أسعار الصرف: بلا أصفار زائدة حتى 6 منازل مثل 1 و1.25 و1.234568.
 */
class NumberFormat
{
    /** مبلغ/سعر: منزلتان عشريتان ثابتتان (100.00) */
    public static function amount($value, int $decimals = 2): string
    {
        $n = is_numeric($value) ? (float) $value : 0.0;
        return number_format(round($n, $decimals), $decimals, '.', ',');
    }

    /** كمية: منزلتان عشريتان افتراضيًا (يمكن تمرير 3 عند الحاجة) */
    public static function quantity($value, int $decimals = 2): string
    {
        return self::amount($value, $decimals);
    }

    /** سعر صرف: بلا أصفار زائدة (1.000000 → 1) */
    public static function rate($value): string
    {
        $n = is_numeric($value) ? (float) $value : 0.0;
        $s = number_format(round($n, 6), 6, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        return $s === '' || $s === '-0' ? '0' : $s;
    }

    /** تحويل نص منسّق إلى رقم */
    public static function parse($value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }
        $clean = str_replace(',', '', (string) $value);
        return is_numeric($clean) ? (float) $clean : 0.0;
    }
}
