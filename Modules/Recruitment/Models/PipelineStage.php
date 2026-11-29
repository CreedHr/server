<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Recruitment\Enums\PipelineStageType;

class PipelineStage extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'pipeline_stages';

    protected $fillable = [
        'company_id',
        'pipeline_id',
        'name',
        'slug',
        'stage_type',
        'sort_order',
        'passing_score',
        'is_mandatory',
        'is_terminal',
        'color',
        'auto_email_config',
        'interviewer_ids',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'passing_score' => 'decimal:2',
        'is_mandatory' => 'boolean',
        'is_terminal' => 'boolean',
        'auto_email_config' => 'array',
        'interviewer_ids' => 'array',
        'stage_type' => PipelineStageType::class,
    ];

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(HiringPipeline::class, 'pipeline_id');
    }

    public function applicationsAtStage(): HasMany
    {
        return $this->hasMany(RecruitmentApplication::class, 'current_stage_id');
    }

    public function stageHistoryFrom(): HasMany
    {
        return $this->hasMany(ApplicationStageHistory::class, 'from_stage_id');
    }

    public function stageHistoryTo(): HasMany
    {
        return $this->hasMany(ApplicationStageHistory::class, 'to_stage_id');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(Interview::class, 'pipeline_stage_id');
    }
}
