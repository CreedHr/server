<?php

namespace Modules\Recruitment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Recruitment\Enums\InterviewStatus;

class Interview extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'interviews';

    protected $fillable = [
        'company_id',
        'candidate_id',
        'job_id',
        'campus_drive_id',
        'round_id',
        'round_name',
        'round_sequence',
        'mode',
        'result',
        'pipeline_stage_id',
        'interview_type_id',
        'scheduled_date',
        'scheduled_time',
        'duration',
        'location',
        'meeting_link',
        'interviewers',
        'status',
        'feedback_submitted',
        'reminder_sent_at',
        'rescheduled_from_id',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'scheduled_date' => 'date',
        'interviewers' => 'array',
        'feedback_submitted' => 'boolean',
        'reminder_sent_at' => 'datetime',
        'status' => InterviewStatus::class,
    ];

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_id');
    }

    public function campusDrive(): BelongsTo
    {
        return $this->belongsTo(CampusDrive::class, 'campus_drive_id');
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(InterviewRound::class, 'round_id');
    }

    public function pipelineStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'pipeline_stage_id');
    }

    public function interviewType(): BelongsTo
    {
        return $this->belongsTo(\App\Models\InterviewType::class);
    }

    public function rescheduledFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rescheduled_from_id');
    }

    public function rescheduledTo(): HasMany
    {
        return $this->hasMany(self::class, 'rescheduled_from_id');
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(InterviewFeedback::class);
    }

    public function panels(): HasMany
    {
        return $this->hasMany(InterviewPanel::class);
    }
}
