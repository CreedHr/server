<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CandidateProfile extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'candidate_profiles';

    protected $fillable = [
        'company_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'gender',
        'date_of_birth',
        'current_company',
        'current_position',
        'experience_years',
        'current_salary',
        'expected_salary',
        'notice_period',
        'portfolio_url',
        'linkedin_url',
        'github_url',
        'preferred_role',
        'relocate_ready',
        'skills',
        'education',
        'work_experience',
        'resume_path',
        'photo_path',
        'parsed_resume_data',
        'duplicate_hash',
        'email_verified_at',
        'verification_token',
        'city',
        'state',
        'zone',
        'pincode',
        'address',
        'country',
        'declaration_accepted_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'experience_years' => 'integer',
        'current_salary' => 'decimal:2',
        'expected_salary' => 'decimal:2',
        'education' => 'array',
        'work_experience' => 'array',
        'parsed_resume_data' => 'array',
        'email_verified_at' => 'datetime',
        'date_of_birth' => 'date',
        'relocate_ready' => 'boolean',
        'declaration_accepted_at' => 'datetime',
    ];

    protected $appends = ['full_name'];

    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(Candidate::class, 'candidate_profile_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(RecruitmentApplication::class, 'candidate_profile_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CandidateDocument::class, 'candidate_profile_id');
    }

    public function educations(): HasMany
    {
        return $this->hasMany(CandidateEducation::class, 'candidate_profile_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(CandidateNote::class, 'candidate_profile_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(
            CandidateTag::class,
            'candidate_tag_assignments',
            'candidate_profile_id',
            'tag_id'
        )->withTimestamps();
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(RecruitmentReferral::class, 'candidate_profile_id');
    }
}
