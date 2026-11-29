<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Recruitment\Interfaces\RecruitmentRepositoryInterface;

abstract class BaseRecruitmentRepository implements RecruitmentRepositoryInterface
{
    abstract protected function model(): string;

    protected function query(): Builder
    {
        $query = ($this->model())::query();

        if (method_exists($this->model(), 'scopeWithPermissionCheck')) {
            $query = $query->withPermissionCheck();
        } elseif (method_exists($this->model(), 'scopeForTenant')) {
            $query = $query->forTenant();
        }

        return $query;
    }

    public function findById(int $id, array $with = []): ?Model
    {
        return $this->query()->with($with)->find($id);
    }

    public function findByIdOrFail(int $id, array $with = []): Model
    {
        return $this->query()->with($with)->findOrFail($id);
    }

    public function paginate(array $filters = [], int $perPage = 15, array $with = []): LengthAwarePaginator
    {
        $query = $this->query()->with($with);

        $this->applyFilters($query, $filters);

        $sortBy = $filters['sort_by'] ?? 'id';
        $sortDir = $filters['sort_dir'] ?? 'desc';
        $query->orderBy($sortBy, $sortDir);

        return $query->paginate($filters['per_page'] ?? $perPage);
    }

    public function create(array $data): Model
    {
        return ($this->model())::create($data);
    }

    public function update(Model $model, array $data): Model
    {
        $model->update($data);

        return $model->fresh();
    }

    public function delete(Model $model): bool
    {
        return (bool) $model->delete();
    }

    protected function applyFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['search'])) {
            $this->applySearch($query, $filters['search']);
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
    }

    protected function applySearch(Builder $query, string $search): void
    {
        //
    }
}
