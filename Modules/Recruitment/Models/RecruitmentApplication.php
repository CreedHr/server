<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Recruitment\Enums\ApplicationStatus;

class RecruitmentApplication extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'recruitment_applications';

    protected $fillable = [
        'company_id',
        'job_posting_id',
        'campus_drive_id',
        'candidate_profile_id',
        'candidate_id',
        'pipeline_id',
        'current_stage_id',
        'source_id',
        'referral_employee_id',
        'vendor_id',
        'application_code',
        'status',
        'applied_at',
        'overall_score',
        'cover_letter',
        'resume_path',
        'custom_fields',
        'country',
        'state',
        'zone',
        'city',
        'rejected_at',
        'rejection_reason',
        'hired_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'applied_at' => 'date',
        'overall_score' => 'decimal:2',
        'custom_fields' => 'array',
        'rejected_at' => 'datetime',
        'hired_at' => 'datetime',
        'status' => ApplicationStatus::class,
    ];

    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_posting_id');
    }

    public function campusDrive(): BelongsTo
    {
        return $this->belongsTo(CampusDrive::class, 'campus_drive_id');
    }

    public function candidateProfile(): BelongsTo
    {
        return $this->belongsTo(CandidateProfile::class, 'candidate_profile_id');
    }

    public function legacyCandidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class, 'candidate_id');
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(HiringPipeline::class, 'pipeline_id');
    }

    public function currentStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'current_stage_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(CandidateSource::class, 'source_id');
    }

    public function referralEmployee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referral_employee_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(RecruitmentVendor::class, 'vendor_id');
    }

    public function stageHistory(): HasMany
    {
        return $this->hasMany(ApplicationStageHistory::class, 'application_id')->orderByDesc('moved_at');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CandidateDocument::class, 'application_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(CandidateNote::class, 'application_id');
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(RecruitmentReferral::class, 'application_id');
    }
}
