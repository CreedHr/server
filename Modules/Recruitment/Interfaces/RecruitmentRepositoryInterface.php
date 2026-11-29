<?php

namespace Modules\Recruitment\Interfaces;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;

interface RecruitmentRepositoryInterface
{
    public function findById(int $id, array $with = []): ?Model;

    public function findByIdOrFail(int $id, array $with = []): Model;

    public function paginate(array $filters = [], int $perPage = 15, array $with = []): LengthAwarePaginator;

    public function create(array $data): Model;

    public function update(Model $model, array $data): Model;

    public function delete(Model $model): bool;
}
