<?php

namespace Modules\Recruitment\Controllers\Web;

use App\Models\Candidate;
use App\Models\CandidateSource;
use App\Models\JobPosting;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\RecruitmentApplicationRepositoryInterface;
use Modules\Recruitment\Models\PipelineStage;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Requests\MoveApplicationStageRequest;
use Modules\Recruitment\Requests\StoreRecruitmentApplicationRequest;
use Modules\Recruitment\Services\RecruitmentApplicationService;

class RecruitmentApplicationController extends RecruitmentController
{
    public function __construct(
        protected RecruitmentApplicationService $service,
        protected RecruitmentApplicationRepositoryInterface $repository
    ) {}

    public function index(Request $request)
    {
        $applications = $this->repository->getWithRelations(
            $this->filtersFromRequest($request),
            (int) ($request->per_page ?? 15)
        );

        return Inertia::render('hr/recruitment/applications/index', [
            'applications' => $applications,
            'jobPostings' => JobPosting::whereIn('created_by', getCompanyAndUsersId())
                ->select('id', 'title', 'job_code')->get(),
            'sources' => CandidateSource::whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name')->get(),
            'filters' => $request->all(['search', 'status', 'job_posting_id', 'pipeline_id', 'per_page']),
        ]);
    }

    public function kanban(Request $request, int $pipelineId)
    {
        $kanban = $this->repository->getKanbanData($pipelineId);

        return Inertia::render('hr/recruitment/applications/kanban', [
            'kanban' => $kanban,
            'pipelineId' => $pipelineId,
        ]);
    }

    public function store(StoreRecruitmentApplicationRequest $request)
    {
        $job = JobPosting::findOrFail($request->job_posting_id);

        if ($response = $this->ensureTenantAccess($job)) {
            return $response;
        }

        $this->service->apply($job, $request->validated());

        return redirect()->back()->with('success', __('Application submitted successfully'));
    }

    public function moveStage(MoveApplicationStageRequest $request, RecruitmentApplication $application)
    {
        $stage = PipelineStage::findOrFail($request->stage_id);

        $this->service->moveToStage(
            $application,
            $stage,
            $request->notes,
            $request->stage_score
        );

        return redirect()->back()->with('success', __('Application stage updated'));
    }

    public function reject(Request $request, RecruitmentApplication $application)
    {
        if ($response = $this->ensureTenantAccess($application)) {
            return $response;
        }

        $request->validate(['reason' => 'required|string|max:2000']);

        $this->service->reject($application, $request->reason);

        return redirect()->back()->with('success', __('Application rejected'));
    }

    public function show(RecruitmentApplication $application)
    {
        if ($response = $this->ensureTenantAccess($application)) {
            return $response;
        }

        $application->load([
            'candidateProfile.tags',
            'candidateProfile.notes.creator',
            'jobPosting',
            'pipeline.stages',
            'currentStage',
            'stageHistory.fromStage',
            'stageHistory.toStage',
            'stageHistory.movedByUser',
        ]);

        return Inertia::render('hr/recruitment/applications/show', [
            'application' => $application,
        ]);
    }
}
