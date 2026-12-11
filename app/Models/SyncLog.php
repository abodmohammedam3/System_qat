<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncLog extends Model
{
    protected $table = 'sync_logs';

    protected $fillable = [
        'direction', 'instance', 'peer', 'status',
        'file_bytes', 'checksum', 'total_rows',
        'table_counts', 'verified_diff', 'message',
        'started_at', 'finished_at',
    ];

    protected $casts = [
        'table_counts'  => 'array',
        'verified_diff' => 'array',
        'started_at'    => 'datetime',
        'finished_at'   => 'datetime',
    ];
}
