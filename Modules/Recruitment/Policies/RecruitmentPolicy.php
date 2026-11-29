<?php

namespace Modules\Recruitment\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

abstract class RecruitmentPolicy
{
    protected function belongsToTenant(User $user, Model $model): bool
    {
        if ($user->hasRole('superadmin')) {
            return true;
        }

        if ($model->company_id ?? null) {
            $companyId = companyId();

            return $companyId && (int) $model->company_id === (int) $companyId;
        }

        if ($model->created_by ?? null) {
            return in_array($model->created_by, getCompanyAndUsersId());
        }

        return false;
    }

    protected function hasRecruitmentPermission(User $user, string $permission): bool
    {
        if ($user->hasRole('superadmin')) {
            return true;
        }

        $permissions = array_merge(
            [$permission],
            config("recruitment.permission_aliases.{$permission}", [])
        );

        foreach ($permissions as $perm) {
            try {
                if ($user->hasPermissionTo($perm)) {
                    return true;
                }
            } catch (\Spatie\Permission\Exceptions\PermissionDoesNotExist) {
                continue;
            }
        }

        return false;
    }
}
