<?php

namespace Modules\Recruitment\Controllers\Web;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\HiringPipelineRepositoryInterface;
use Modules\Recruitment\Models\HiringPipeline;
use Modules\Recruitment\Models\PipelineStage;
use Modules\Recruitment\Requests\ReorderPipelineStagesRequest;
use Modules\Recruitment\Requests\StorePipelineStageRequest;
use Modules\Recruitment\Services\HiringPipelineService;

class HiringPipelineController extends RecruitmentController
{
    public function __construct(
        protected HiringPipelineService $service,
        protected HiringPipelineRepositoryInterface $repository
    ) {}

    public function index()
    {
        return Inertia::render('hr/recruitment/pipelines/index', [
            'pipelines' => $this->repository->getActivePipelines(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'is_default' => 'nullable|boolean',
        ]);

        $this->service->create($request->only(['name', 'description', 'is_default', 'is_active']), true);

        return redirect()->back()->with('success', __('Pipeline created successfully'));
    }

    public function show(HiringPipeline $pipeline)
    {
        if ($response = $this->ensureTenantAccess($pipeline)) {
            return $response;
        }

        $pipeline->load('stages');

        return Inertia::render('hr/recruitment/pipelines/show', [
            'pipeline' => $pipeline,
        ]);
    }

    public function addStage(StorePipelineStageRequest $request, HiringPipeline $pipeline)
    {
        if ($response = $this->ensureTenantAccess($pipeline)) {
            return $response;
        }

        $this->service->addStage($pipeline, $request->validated());

        return redirect()->back()->with('success', __('Stage added successfully'));
    }

    public function reorderStages(ReorderPipelineStagesRequest $request, HiringPipeline $pipeline)
    {
        $this->service->reorderStages($pipeline, $request->stage_ids);

        return redirect()->back()->with('success', __('Stages reordered successfully'));
    }

    public function destroyStage(HiringPipeline $pipeline, PipelineStage $stage)
    {
        if ($response = $this->ensureTenantAccess($pipeline)) {
            return $response;
        }

        try {
            $this->service->deleteStage($stage);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->with('error', collect($e->errors())->flatten()->first());
        }

        return redirect()->back()->with('success', __('Stage deleted successfully'));
    }

    public function createDefault()
    {
        $this->service->createDefaultForCompany();

        return redirect()->back()->with('success', __('Default pipeline created'));
    }
}
