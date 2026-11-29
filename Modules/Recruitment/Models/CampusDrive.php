<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Recruitment\Enums\CampusDriveStatus;

class CampusDrive extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'campus_drives';

    protected $fillable = [
        'company_id',
        'college_id',
        'pipeline_id',
        'drive_code',
        'title',
        'campus_type',
        'hiring_type',
        'description',
        'eligibility_criteria',
        'registration_start_date',
        'registration_end_date',
        'drive_date',
        'venue',
        'coordinator_name',
        'coordinator_email',
        'coordinator_mobile',
        'public_token',
        'status',
        'country',
        'state',
        'zone',
        'city',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'status' => CampusDriveStatus::class,
        'registration_start_date' => 'date',
        'registration_end_date' => 'date',
        'drive_date' => 'date',
    ];

    public function college(): BelongsTo
    {
        return $this->belongsTo(College::class, 'college_id');
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(HiringPipeline::class, 'pipeline_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(RecruitmentApplication::class, 'campus_drive_id');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(Interview::class, 'campus_drive_id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class, 'campus_drive_id');
    }

    public function acceptsApplications(): bool
    {
        $status = $this->status instanceof CampusDriveStatus
            ? $this->status
            : CampusDriveStatus::tryFrom((string) $this->status);

        if (! $status || ! $status->acceptsApplications()) {
            return false;
        }

        $today = now()->startOfDay();

        if ($this->registration_start_date && $today->lt($this->registration_start_date->startOfDay())) {
            return false;
        }

        if ($this->registration_end_date && $today->gt($this->registration_end_date->endOfDay())) {
            return false;
        }

        return true;
    }
}
