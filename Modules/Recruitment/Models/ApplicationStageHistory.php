<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicationStageHistory extends RecruitmentModel
{
    protected $table = 'application_stage_history';

    protected $fillable = [
        'company_id',
        'application_id',
        'from_stage_id',
        'to_stage_id',
        'from_status',
        'to_status',
        'notes',
        'stage_score',
        'moved_by',
        'moved_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'stage_score' => 'decimal:2',
        'moved_at' => 'datetime',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(RecruitmentApplication::class, 'application_id');
    }

    public function fromStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'from_stage_id');
    }

    public function toStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'to_stage_id');
    }

    public function movedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moved_by');
    }
}
