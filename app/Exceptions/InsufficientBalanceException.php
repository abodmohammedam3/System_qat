<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * يُرمى عند محاولة الصرف من حساب دفع (صندوق/بنك) بمبلغ يتجاوز الرصيد المتاح.
 * يرث من RuntimeException لضمان التوافق مع كل المستدعين الحاليين،
 * ويُحوَّل في طبقة HTTP إلى استجابة 422 صريحة.
 */
class InsufficientBalanceException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $accountId = 0,
        public readonly float $available = 0.0,
        public readonly float $required = 0.0,
    ) {
        parent::__construct($message, 422);
    }
}

