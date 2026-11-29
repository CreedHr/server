<?php

namespace Modules\Recruitment\Policies;

use App\Models\User;
use Modules\Recruitment\Models\RecruitmentApplication;

class RecruitmentApplicationPolicy extends RecruitmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.view');
    }

    public function view(User $user, RecruitmentApplication $application): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.view')
            && $this->belongsToTenant($user, $application);
    }

    public function create(User $user): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.create');
    }

    public function update(User $user, RecruitmentApplication $application): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.edit')
            && $this->belongsToTenant($user, $application);
    }

    public function moveStage(User $user, RecruitmentApplication $application): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.manage_pipeline')
            && $this->belongsToTenant($user, $application);
    }
}
