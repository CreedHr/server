<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class HiringPipeline extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'hiring_pipelines';

    protected $fillable = [
        'company_id',
        'name',
        'description',
        'is_default',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function stages(): HasMany
    {
        return $this->hasMany(PipelineStage::class, 'pipeline_id')->orderBy('sort_order');
    }

    public function jobPostings(): HasMany
    {
        return $this->hasMany(JobPosting::class, 'hiring_pipeline_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(RecruitmentApplication::class, 'pipeline_id');
    }
}
