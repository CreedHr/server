<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobSkill extends RecruitmentModel
{
    protected $table = 'job_skills';

    protected $fillable = [
        'company_id',
        'job_posting_id',
        'skill_name',
        'skill_level',
        'is_required',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_required' => 'boolean',
    ];

    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_posting_id');
    }
}
