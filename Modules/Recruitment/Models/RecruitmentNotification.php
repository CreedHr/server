<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\MorphTo;

class RecruitmentNotification extends RecruitmentModel
{
    protected $table = 'recruitment_notifications';

    protected $fillable = [
        'company_id',
        'notifiable_type',
        'notifiable_id',
        'channel',
        'event',
        'recipient',
        'subject',
        'body',
        'payload',
        'status',
        'sent_at',
        'failed_at',
        'failure_reason',
        'attempts',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'payload' => 'array',
        'sent_at' => 'datetime',
        'failed_at' => 'datetime',
        'attempts' => 'integer',
    ];

    public function notifiable(): MorphTo
    {
        return $this->morphTo();
    }
}
