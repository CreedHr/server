<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class CandidateNote extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'candidate_notes';

    protected $fillable = [
        'company_id',
        'candidate_profile_id',
        'application_id',
        'note',
        'is_private',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_private' => 'boolean',
    ];

    public function candidateProfile(): BelongsTo
    {
        return $this->belongsTo(CandidateProfile::class, 'candidate_profile_id');
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(RecruitmentApplication::class, 'application_id');
    }
}
