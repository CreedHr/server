<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Recruitment\Enums\PipelineStageType;

class InterviewRound extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'interview_rounds';

    protected $fillable = [
        'company_id',
        'job_id',
        'pipeline_stage_id',
        'name',
        'stage_type',
        'sequence_number',
        'passing_score',
        'is_mandatory',
        'auto_email_template',
        'description',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'passing_score' => 'decimal:2',
        'is_mandatory' => 'boolean',
        'stage_type' => PipelineStageType::class,
    ];

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_id');
    }

    public function pipelineStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'pipeline_stage_id');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(Interview::class, 'round_id');
    }
}
