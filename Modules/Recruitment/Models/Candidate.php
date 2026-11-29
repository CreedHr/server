<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Candidate extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'candidates';

    protected $fillable = [
        'company_id',
        'job_id',
        'campus_drive_id',
        'candidate_profile_id',
        'source_id',
        'first_name',
        'last_name',
        'email',
        'email_verified_at',
        'verification_token',
        'duplicate_hash',
        'phone',
        'current_company',
        'current_position',
        'experience_years',
        'current_salary',
        'expected_salary',
        'notice_period',
        'resume_path',
        'parsed_resume_data',
        'cover_letter_path',
        'skills',
        'education',
        'portfolio_url',
        'linkedin_url',
        'referral_employee_id',
        'status',
        'application_date',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'application_date' => 'date',
        'email_verified_at' => 'datetime',
        'parsed_resume_data' => 'array',
        'current_salary' => 'decimal:2',
        'expected_salary' => 'decimal:2',
    ];

    protected $appends = ['full_name'];

    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(CandidateProfile::class, 'candidate_profile_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(CandidateSource::class, 'source_id');
    }

    public function referralEmployee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referral_employee_id');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(Interview::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function recruitmentApplications(): HasMany
    {
        return $this->hasMany(RecruitmentApplication::class, 'candidate_id');
    }
}
