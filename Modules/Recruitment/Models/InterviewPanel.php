<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class InterviewPanel extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'interview_panels';

    protected $fillable = [
        'company_id',
        'interview_id',
        'interviewer_id',
        'role',
        'is_lead',
        'feedback_required',
        'feedback_submitted',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_lead' => 'boolean',
        'feedback_required' => 'boolean',
        'feedback_submitted' => 'boolean',
    ];

    public function interview(): BelongsTo
    {
        return $this->belongsTo(Interview::class);
    }

    public function interviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'interviewer_id');
    }
}
