<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CandidateTag extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'candidate_tags';

    protected $fillable = [
        'company_id',
        'name',
        'color',
        'created_by',
        'updated_by',
    ];

    public function profiles(): BelongsToMany
    {
        return $this->belongsToMany(
            CandidateProfile::class,
            'candidate_tag_assignments',
            'tag_id',
            'candidate_profile_id'
        )->withTimestamps();
    }
}
