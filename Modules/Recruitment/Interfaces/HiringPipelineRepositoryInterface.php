<?php

namespace Modules\Recruitment\Interfaces;

use Illuminate\Database\Eloquent\Collection;
use Modules\Recruitment\Models\HiringPipeline;

interface HiringPipelineRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getDefaultPipeline(): ?HiringPipeline;

    public function getWithStages(?int $pipelineId = null): ?HiringPipeline;

    public function getActivePipelines(): Collection;
}
