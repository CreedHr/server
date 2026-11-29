<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EvaluationTemplateCategory extends RecruitmentModel
{
    protected $table = 'evaluation_template_categories';

    protected $fillable = [
        'company_id',
        'template_id',
        'category_key',
        'category_label',
        'weight',
        'max_score',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'weight' => 'decimal:2',
        'max_score' => 'integer',
        'sort_order' => 'integer',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(EvaluationTemplate::class, 'template_id');
    }
}
