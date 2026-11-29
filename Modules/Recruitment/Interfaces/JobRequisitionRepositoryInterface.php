<?php

namespace Modules\Recruitment\Interfaces;

use Illuminate\Database\Eloquent\Collection;
use Modules\Recruitment\Models\JobRequisition;

interface JobRequisitionRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getWithRelations(array $filters = [], int $perPage = 15);

    public function generateCode(): string;

    public function hasJobPostings(JobRequisition $requisition): bool;

    public function getPendingApprovalsForUser(int $userId): Collection;
}
