<?php

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;

class FiscalClosingAccount extends Model
{
    protected $table = 'fiscal_closing_accounts';

    protected $fillable = [
        'closing_id', 'account_id',
        'period_debit', 'period_credit', 'total_debit', 'total_credit', 'closing_balance',
    ];

    protected $casts = [
        'period_debit'    => 'decimal:2',
        'period_credit'   => 'decimal:2',
        'total_debit'     => 'decimal:2',
        'total_credit'    => 'decimal:2',
        'closing_balance' => 'decimal:2',
    ];
}
