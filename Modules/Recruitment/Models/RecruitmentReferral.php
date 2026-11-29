<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class RecruitmentReferral extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'recruitment_referrals';

    protected $fillable = [
        'company_id',
        'referring_employee_id',
        'application_id',
        'candidate_profile_id',
        'job_posting_id',
        'referral_code',
        'candidate_name',
        'candidate_email',
        'candidate_phone',
        'notes',
        'status',
        'bonus_amount',
        'bonus_paid_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'bonus_amount' => 'decimal:2',
        'bonus_paid_at' => 'datetime',
    ];

    public function referringEmployee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referring_employee_id');
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(RecruitmentApplication::class, 'application_id');
    }

    public function candidateProfile(): BelongsTo
    {
        return $this->belongsTo(CandidateProfile::class, 'candidate_profile_id');
    }

    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_posting_id');
    }
}
