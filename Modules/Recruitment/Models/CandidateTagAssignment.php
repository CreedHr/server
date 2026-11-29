<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CandidateTagAssignment extends RecruitmentModel
{
    protected $table = 'candidate_tag_assignments';

    protected $fillable = [
        'company_id',
        'candidate_profile_id',
        'tag_id',
        'created_by',
    ];

    public function candidateProfile(): BelongsTo
    {
        return $this->belongsTo(CandidateProfile::class, 'candidate_profile_id');
    }

    public function tag(): BelongsTo
    {
        return $this->belongsTo(CandidateTag::class, 'tag_id');
    }
}
