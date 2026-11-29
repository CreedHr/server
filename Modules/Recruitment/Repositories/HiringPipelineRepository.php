<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Collection;
use Modules\Recruitment\Interfaces\HiringPipelineRepositoryInterface;
use Modules\Recruitment\Models\HiringPipeline;

class HiringPipelineRepository extends BaseRecruitmentRepository implements HiringPipelineRepositoryInterface
{
    protected function model(): string
    {
        return HiringPipeline::class;
    }

    public function getDefaultPipeline(): ?HiringPipeline
    {
        return $this->query()
            ->where('is_default', true)
            ->where('is_active', true)
            ->with('stages')
            ->first();
    }

    public function getWithStages(?int $pipelineId = null): ?HiringPipeline
    {
        if (! $pipelineId) {
            return $this->getDefaultPipeline();
        }

        return $this->query()->with('stages')->find($pipelineId);
    }

    public function getActivePipelines(): Collection
    {
        return $this->query()
            ->where('is_active', true)
            ->with('stages')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }
}
