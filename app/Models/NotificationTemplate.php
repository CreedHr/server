<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Message template per channel; company rows override the platform defaults (company_id = null). */
class NotificationTemplate extends Model
{
    protected $fillable = ['company_id', 'key', 'channel', 'subject', 'body', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];
}
