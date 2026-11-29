<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Recruitment\Interfaces\JobRequisitionRepositoryInterface;
use Modules\Recruitment\Models\JobRequisition;

class JobRequisitionRepository extends BaseRecruitmentRepository implements JobRequisitionRepositoryInterface
{
    protected function model(): string
    {
        return JobRequisition::class;
    }

    public function getWithRelations(array $filters = [], int $perPage = 15)
    {
        return $this->paginate($filters, $perPage, [
            'jobCategory',
            'department.branch',
            'creator',
            'approver',
            'approvals.approver',
        ]);
    }

    protected function applyFilters(Builder $query, array $filters): void
    {
        parent::applyFilters($query, $filters);

        if (! empty($filters['priority']) && $filters['priority'] !== 'all') {
            $query->where('priority', $filters['priority']);
        }
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $query->where(function (Builder $q) use ($search) {
            $q->where('title', 'ilike', "%{$search}%")
                ->orWhere('requisition_code', 'ilike', "%{$search}%");
        });
    }

    public function generateCode(): string
    {
        $count = JobRequisition::query()->forTenant()->count() + 1;

        return 'REQ-'.companyId().'-'.str_pad((string) $count, 4, '0', STR_PAD_LEFT);
    }

    public function hasJobPostings(JobRequisition $requisition): bool
    {
        return $requisition->jobPostings()->exists();
    }

    public function getPendingApprovalsForUser(int $userId): Collection
    {
        return JobRequisition::query()
            ->forTenant()
            ->where('status', 'Pending')
            ->whereHas('approvals', function (Builder $q) use ($userId) {
                $q->where('approver_id', $userId)->where('status', 'Pending');
            })
            ->with(['approvals', 'department', 'creator'])
            ->get();
    }
}
