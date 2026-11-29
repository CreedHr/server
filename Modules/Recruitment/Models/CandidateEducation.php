<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CandidateEducation extends RecruitmentModel
{
    protected $table = 'candidate_educations';

    protected $fillable = [
        'company_id',
        'candidate_profile_id',
        'qualification',
        'stream',
        'college_name',
        'university',
        'passing_year',
        'percentage',
        'cgpa',
        'active_backlogs',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'passing_year' => 'integer',
        'percentage' => 'decimal:2',
        'cgpa' => 'decimal:2',
        'active_backlogs' => 'integer',
    ];

    public function candidateProfile(): BelongsTo
    {
        return $this->belongsTo(CandidateProfile::class, 'candidate_profile_id');
    }
}
