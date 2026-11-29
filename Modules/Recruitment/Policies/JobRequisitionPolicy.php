<?php

namespace Modules\Recruitment\Policies;

use App\Models\User;
use Modules\Recruitment\Models\JobRequisition;

class JobRequisitionPolicy extends RecruitmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.view');
    }

    public function view(User $user, JobRequisition $requisition): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.view')
            && $this->belongsToTenant($user, $requisition);
    }

    public function create(User $user): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.create');
    }

    public function update(User $user, JobRequisition $requisition): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.edit')
            && $this->belongsToTenant($user, $requisition);
    }

    public function delete(User $user, JobRequisition $requisition): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.delete')
            && $this->belongsToTenant($user, $requisition);
    }

    public function approve(User $user, JobRequisition $requisition): bool
    {
        return $this->hasRecruitmentPermission($user, 'recruitment.edit')
            && $this->belongsToTenant($user, $requisition);
    }
}
