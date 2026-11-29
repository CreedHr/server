<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Modules\Recruitment\Interfaces\RecruitmentVendorRepositoryInterface;
use Modules\Recruitment\Models\RecruitmentVendor;

class RecruitmentVendorRepository extends BaseRecruitmentRepository implements RecruitmentVendorRepositoryInterface
{
    protected function model(): string
    {
        return RecruitmentVendor::class;
    }

    public function getActive(array $filters = [], int $perPage = 15)
    {
        $filters['status'] = 'active';

        return $this->paginate($filters, $perPage);
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $query->where(function (Builder $q) use ($search) {
            $q->where('name', 'ilike', "%{$search}%")
                ->orWhere('code', 'ilike', "%{$search}%")
                ->orWhere('email', 'ilike', "%{$search}%");
        });
    }
}
