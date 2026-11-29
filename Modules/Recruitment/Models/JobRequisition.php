<?php

namespace Modules\Recruitment\Models;

use App\Models\Department;
use App\Models\JobCategory;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Recruitment\Enums\RequisitionStatus;

class JobRequisition extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'job_requisitions';

    protected $fillable = [
        'company_id',
        'requisition_code',
        'title',
        'job_category_id',
        'department_id',
        'requested_by',
        'positions_count',
        'budget_min',
        'budget_max',
        'skills_required',
        'education_required',
        'experience_required',
        'description',
        'responsibilities',
        'status',
        'approved_by',
        'approval_date',
        'rejection_reason',
        'reopened_at',
        'reopened_by',
        'on_hold_reason',
        'current_approval_step',
        'priority',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'approval_date' => 'datetime',
        'reopened_at' => 'datetime',
        'budget_min' => 'decimal:2',
        'budget_max' => 'decimal:2',
        'current_approval_step' => 'integer',
        'status' => RequisitionStatus::class,
    ];

    public function jobCategory(): BelongsTo
    {
        return $this->belongsTo(JobCategory::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    public function jobPostings(): HasMany
    {
        return $this->hasMany(JobPosting::class, 'requisition_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(RequisitionApproval::class, 'requisition_id');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(RecruitmentActivityLog::class, 'subject_id')
            ->where('subject_type', self::class);
    }
}
