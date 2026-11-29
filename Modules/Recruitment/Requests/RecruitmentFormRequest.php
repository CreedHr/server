<?php

namespace Modules\Recruitment\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Database\Eloquent\Model;

abstract class RecruitmentFormRequest extends FormRequest
{
    protected function hasPermission(string $permission): bool
    {
        $user = $this->user();

        if (! $user) {
            return false;
        }

        if ($user->hasRole('superadmin')) {
            return true;
        }

        try {
            return $user->hasPermissionTo($permission);
        } catch (\Spatie\Permission\Exceptions\PermissionDoesNotExist) {
            return false;
        }
    }

    protected function belongsToTenant(?Model $model): bool
    {
        if (! $model) {
            return false;
        }

        if ($model->company_id && companyId()) {
            return (int) $model->company_id === (int) companyId();
        }

        if ($model->created_by) {
            return in_array($model->created_by, getCompanyAndUsersId());
        }

        return false;
    }

    protected function companyUserIds(): array
    {
        return getCompanyAndUsersId();
    }
}
