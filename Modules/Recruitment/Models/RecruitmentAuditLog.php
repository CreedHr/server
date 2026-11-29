<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class RecruitmentAuditLog extends RecruitmentModel
{
    protected $table = 'recruitment_audit_logs';

    protected $fillable = [
        'company_id',
        'auditable_type',
        'auditable_id',
        'action',
        'old_values',
        'new_values',
        'url',
        'ip_address',
        'user_agent',
        'user_id',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
