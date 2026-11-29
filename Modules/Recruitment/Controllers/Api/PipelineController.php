<?php

namespace Modules\Recruitment\Controllers\Api;

use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\HiringPipelineRepositoryInterface;
use Modules\Recruitment\Models\HiringPipeline;
use Modules\Recruitment\Resources\HiringPipelineResource;
use Modules\Recruitment\Services\HiringPipelineService;

class PipelineController extends RecruitmentController
{
    public function __construct(
        protected HiringPipelineRepositoryInterface $repository,
        protected HiringPipelineService $service
    ) {}

    public function index()
    {
        return HiringPipelineResource::collection($this->repository->getActivePipelines());
    }

    public function show(HiringPipeline $pipeline)
    {
        if ($this->ensureTenantAccess($pipeline)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $pipeline->load('stages');

        return new HiringPipelineResource($pipeline);
    }
}
