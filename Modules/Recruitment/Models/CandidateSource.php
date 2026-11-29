<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CandidateSource extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'candidate_sources';

    protected $fillable = [
        'company_id',
        'name',
        'description',
        'status',
        'created_by',
        'updated_by',
    ];

    public function candidates(): HasMany
    {
        return $this->hasMany(Candidate::class, 'source_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(RecruitmentApplication::class, 'source_id');
    }
}
