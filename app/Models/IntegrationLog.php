<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One provider call attempt: connection test, notification send, AI request or webhook delivery. */
class IntegrationLog extends Model
{
    protected $fillable = [
        'company_id', 'integration_id', 'category', 'provider', 'channel', 'event', 'recipient',
        'status', 'attempt', 'http_status', 'error', 'response', 'duration_ms', 'meta',
    ];

    protected $casts = [
        'meta' => 'array',
        'attempt' => 'integer',
        'http_status' => 'integer',
        'duration_ms' => 'integer',
    ];

    /** Never leak secrets that a provider may echo back. */
    public function getResponseAttribute(?string $value): ?string
    {
        return $value === null ? null : mb_substr($value, 0, 4000);
    }
}
