<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Modules\Recruitment\Interfaces\CollegeRepositoryInterface;
use Modules\Recruitment\Models\College;

class CollegeRepository extends BaseRecruitmentRepository implements CollegeRepositoryInterface
{
    protected function model(): string
    {
        return College::class;
    }

    public function getWithRelations(array $filters = [], int $perPage = 15)
    {
        return $this->paginate($filters, $perPage, [
            'creator',
        ])->withQueryString();
    }

    protected function applyFilters(Builder $query, array $filters): void
    {
        parent::applyFilters($query, $filters);

        foreach (['country', 'state', 'zone', 'city', 'tier'] as $field) {
            if (! empty($filters[$field]) && $filters[$field] !== 'all') {
                $query->where($field, $filters[$field]);
            }
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== 'all' && $filters['is_active'] !== '') {
            $query->where('is_active', (bool) $filters['is_active']);
        }
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $query->where(function (Builder $q) use ($search) {
            $q->where('name', 'ilike', "%{$search}%")
                ->orWhere('code', 'ilike', "%{$search}%")
                ->orWhere('city', 'ilike', "%{$search}%")
                ->orWhere('hq_name', 'ilike', "%{$search}%");
        });
    }

    public function generateCode(): string
    {
        $count = College::query()->forTenant()->count() + 1;

        return 'CLG-'.companyId().'-'.str_pad((string) $count, 3, '0', STR_PAD_LEFT);
    }
}
