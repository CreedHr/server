<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class InterviewFeedback extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'interview_feedback';

    protected $fillable = [
        'company_id',
        'interview_id',
        'evaluation_template_id',
        'interviewer_id',
        'technical_rating',
        'communication_rating',
        'cultural_fit_rating',
        'overall_rating',
        'category_scores',
        'weighted_score',
        'strengths',
        'weaknesses',
        'comments',
        'recommendation',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'category_scores' => 'array',
        'weighted_score' => 'decimal:2',
    ];

    public function interview(): BelongsTo
    {
        return $this->belongsTo(Interview::class);
    }

    public function evaluationTemplate(): BelongsTo
    {
        return $this->belongsTo(EvaluationTemplate::class, 'evaluation_template_id');
    }

    public function getInterviewerNamesAttribute(): string
    {
        if (! $this->interviewer_id) {
            return '';
        }

        $interviewerIds = explode(',', (string) $this->interviewer_id);

        return User::whereIn('id', $interviewerIds)->pluck('name')->implode(', ');
    }

    public function getInterviewerIdsArrayAttribute(): array
    {
        if (! $this->interviewer_id) {
            return [];
        }

        return array_filter(explode(',', (string) $this->interviewer_id));
    }
}
