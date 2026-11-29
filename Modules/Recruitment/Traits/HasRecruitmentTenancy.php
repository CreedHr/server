<?php

namespace Modules\Recruitment\Traits;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

trait HasRecruitmentTenancy
{
    public static function bootHasRecruitmentTenancy(): void
    {
        static::creating(function ($model) {
            if (Auth::check()) {
                if (empty($model->created_by)) {
                    $model->created_by = Auth::id();
                }
                if (empty($model->company_id)) {
                    $model->company_id = companyId();
                }
            }
        });

        static::updating(function ($model) {
            if (Auth::check()) {
                $model->updated_by = Auth::id();
            }
        });
    }

    public function scopeForCompany(Builder $query, ?int $companyId = null): Builder
    {
        $companyId = $companyId ?? companyId();

        return $query->where('company_id', $companyId);
    }

    public function scopeForTenant(Builder $query): Builder
    {
        if (! Auth::check()) {
            return $query;
        }

        $companyId = companyId();

        return $companyId
            ? $query->where('company_id', $companyId)
            : $query;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
