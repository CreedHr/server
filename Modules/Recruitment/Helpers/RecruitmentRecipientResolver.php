<?php

namespace Modules\Recruitment\Helpers;

use App\Models\User;
use Illuminate\Support\Collection;

class RecruitmentRecipientResolver
{
    /**
     * @return Collection<int, User>
     */
    public static function hrUsers(int $companyId): Collection
    {
        $companyUserIds = User::query()
            ->where('created_by', $companyId)
            ->orWhere('id', $companyId)
            ->pluck('id');

        $permissionNames = array_unique(array_merge(
            ['recruitment.view', 'manage-candidates', 'manage-job-requisitions', 'manage-offers'],
            ...array_values(config('recruitment.permission_aliases', []))
        ));

        return User::query()
            ->whereIn('id', $companyUserIds)
            ->whereNotNull('email')
            ->where(function ($query) use ($companyId, $permissionNames) {
                $query->where('id', $companyId)
                    ->orWhereHas('permissions', fn ($q) => $q->whereIn('name', $permissionNames))
                    ->orWhereHas('roles.permissions', fn ($q) => $q->whereIn('name', $permissionNames));
            })
            ->get(['id', 'name', 'email']);
    }

    public static function companyOwner(int $companyId): ?User
    {
        return User::query()
            ->where('id', $companyId)
            ->whereNotNull('email')
            ->first(['id', 'name', 'email']);
    }
}
