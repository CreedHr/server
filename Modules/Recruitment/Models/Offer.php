<?php

namespace Modules\Recruitment\Models;

use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Offer extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'offers';

    protected $fillable = [
        'company_id',
        'candidate_id',
        'job_id',
        'campus_drive_id',
        'offer_date',
        'position',
        'department_id',
        'salary',
        'bonus',
        'equity',
        'benefits',
        'compensation_breakup',
        'start_date',
        'joining_date',
        'joining_confirmed_at',
        'expiration_date',
        'offer_letter_path',
        'status',
        'response_date',
        'released_at',
        'decline_reason',
        'current_approval_step',
        'created_by',
        'updated_by',
        'approved_by',
    ];

    protected $casts = [
        'offer_date' => 'date',
        'start_date' => 'date',
        'joining_date' => 'date',
        'joining_confirmed_at' => 'datetime',
        'expiration_date' => 'date',
        'response_date' => 'date',
        'released_at' => 'datetime',
        'compensation_breakup' => 'array',
        'salary' => 'decimal:2',
        'bonus' => 'decimal:2',
        'current_approval_step' => 'integer',
    ];

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(OfferApproval::class);
    }
}
