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
}
