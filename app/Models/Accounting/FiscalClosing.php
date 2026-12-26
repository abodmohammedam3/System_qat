<?php

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FiscalClosing extends Model
{
    protected $table = 'fiscal_closings';

    protected $fillable = [
        'type', 'period_start', 'period_end', 'status',
        'closed_by', 'closed_at', 'reopened_by', 'reopened_at',
        'carry_entry_id', 'opening_entry_id', 'notes', 'reopen_notes',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end'   => 'date',
        'closed_at'    => 'datetime',
        'reopened_at'  => 'datetime',
    ];

    public function accounts(): HasMany
    {
        return $this->hasMany(FiscalClosingAccount::class, 'closing_id');
    }
}
