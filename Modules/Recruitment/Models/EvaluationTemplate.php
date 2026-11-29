<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class EvaluationTemplate extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'evaluation_templates';

    protected $fillable = [
        'company_id',
        'name',
        'description',
        'interview_type',
        'is_active',
        'is_default',
        'passing_score',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'passing_score' => 'decimal:2',
    ];

    public function categories(): HasMany
    {
        return $this->hasMany(EvaluationTemplateCategory::class, 'template_id')->orderBy('sort_order');
    }

    public function feedbackRecords(): HasMany
    {
        return $this->hasMany(InterviewFeedback::class, 'evaluation_template_id');
    }
}
