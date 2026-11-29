<?php

namespace Modules\Recruitment\Models;

use App\Models\Department;
use App\Models\JobLocation;
use App\Models\JobType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Recruitment\Enums\JobPostingStatus;
use Modules\Recruitment\Enums\WorkMode;

class JobPosting extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'job_postings';

    protected $fillable = [
        'company_id',
        'requisition_id',
        'hiring_pipeline_id',
        'job_code',
        'title',
        'seo_slug',
        'job_type_id',
        'location_id',
        'work_mode',
        'department_id',
        'min_experience',
        'max_experience',
        'min_salary',
        'max_salary',
        'description',
        'requirements',
        'benefits',
        'application_deadline',
        'expires_at',
        'is_published',
        'publish_date',
        'is_featured',
        'is_internal',
        'openings_count',
        'views_count',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'application_deadline' => 'date',
        'expires_at' => 'datetime',
        'publish_date' => 'datetime',
        'is_published' => 'boolean',
        'is_featured' => 'boolean',
        'is_internal' => 'boolean',
        'openings_count' => 'integer',
        'views_count' => 'integer',
        'min_salary' => 'decimal:2',
        'max_salary' => 'decimal:2',
        'status' => JobPostingStatus::class,
        'work_mode' => WorkMode::class,
    ];

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(JobRequisition::class);
    }

    public function hiringPipeline(): BelongsTo
    {
        return $this->belongsTo(HiringPipeline::class, 'hiring_pipeline_id');
    }

    public function jobType(): BelongsTo
    {
        return $this->belongsTo(JobType::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(JobLocation::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(Candidate::class, 'job_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(RecruitmentApplication::class, 'job_posting_id');
    }

    public function skills(): HasMany
    {
        return $this->hasMany(JobSkill::class, 'job_posting_id');
    }

    public function interviewRounds(): HasMany
    {
        return $this->hasMany(InterviewRound::class, 'job_id');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(Interview::class, 'job_id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class, 'job_id');
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(RecruitmentReferral::class, 'job_posting_id');
    }
}
