<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/** يُرمى عند محاولة إضافة/تعديل/حذف قيد بتاريخ يقع داخل فترة مقفلة. */
class PeriodClosedException extends RuntimeException
{
    public function __construct(
        public readonly string $entryDate,
        public readonly int|string|null $closingId = null,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "لا يمكن تنفيذ العملية: التاريخ {$entryDate} يقع داخل فترة مقفلة. أعد فتح الفترة أولًا.",
            422
        );
    }
}
