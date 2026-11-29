<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Recruitment\Enums\ApprovalStatus;

class OfferApproval extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'offer_approvals';

    protected $fillable = [
        'company_id',
        'offer_id',
        'step_order',
        'approver_role',
        'approver_id',
        'status',
        'comments',
        'rejection_reason',
        'acted_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'step_order' => 'integer',
        'acted_at' => 'datetime',
        'status' => ApprovalStatus::class,
    ];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }
}
