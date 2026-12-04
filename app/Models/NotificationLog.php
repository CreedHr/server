<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A notification dispatch with retry bookkeeping; attempts themselves are in integration_logs. */
class NotificationLog extends Model
{
    protected $fillable = [
        'company_id', 'integration_id', 'template_key', 'channel', 'recipient', 'subject', 'body',
        'status', 'attempts', 'next_retry_at', 'error', 'payload',
    ];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'next_retry_at' => 'datetime',
    ];

    public function integration()
    {
        return $this->belongsTo(Integration::class, 'integration_id');
    }
}
