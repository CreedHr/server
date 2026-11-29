<?php

namespace Modules\Recruitment\Interfaces;

use Illuminate\Database\Eloquent\Collection;
use Modules\Recruitment\Models\RecruitmentApplication;

interface RecruitmentApplicationRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getWithRelations(array $filters = [], int $perPage = 15);

    public function generateCode(): string;

    public function getByStage(int $pipelineId): Collection;

    public function getKanbanData(int $pipelineId): array;

    public function findExisting(int $jobPostingId, int $profileId): ?RecruitmentApplication;
}
