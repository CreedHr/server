<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Recruitment\Interfaces\OfferRepositoryInterface;
use Modules\Recruitment\Models\Offer;

class OfferRepository extends BaseRecruitmentRepository implements OfferRepositoryInterface
{
    protected function model(): string
    {
        return Offer::class;
    }

    public function getWithRelations(array $filters = [], int $perPage = 15)
    {
        return $this->paginate($filters, $perPage, [
            'candidate',
            'job',
            'department',
            'approver',
            'approvals.approver',
        ]);
    }

    protected function applyFilters(Builder $query, array $filters): void
    {
        parent::applyFilters($query, $filters);

        if (! empty($filters['candidate_id']) && $filters['candidate_id'] !== 'all') {
            $query->where('candidate_id', $filters['candidate_id']);
        }
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $query->whereHas('candidate', function (Builder $q) use ($search) {
            $q->where('first_name', 'ilike', "%{$search}%")
                ->orWhere('last_name', 'ilike', "%{$search}%");
        });
    }

    public function getPendingApprovals(): Collection
    {
        return Offer::query()
            ->forTenant()
            ->where('status', 'Pending Approval')
            ->with(['candidate', 'job', 'approvals'])
            ->get();
    }

    public function getPendingRelease(): Collection
    {
        return Offer::query()
            ->forTenant()
            ->where('status', 'Approved')
            ->with(['candidate', 'job'])
            ->get();
    }
}
