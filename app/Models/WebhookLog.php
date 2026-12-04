<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookLog extends Model
{
    protected $fillable = [
        'company_id', 'endpoint_id', 'event', 'status', 'attempts', 'http_status', 'error', 'response', 'duration_ms',
    ];

    protected $casts = ['attempts' => 'integer', 'http_status' => 'integer', 'duration_ms' => 'integer'];
}
