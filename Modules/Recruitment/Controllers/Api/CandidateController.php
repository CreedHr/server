<?php

namespace Modules\Recruitment\Controllers\Api;

use Illuminate\Http\Request;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\CandidateProfileRepositoryInterface;
use Modules\Recruitment\Interfaces\RecruitmentApplicationRepositoryInterface;
use Modules\Recruitment\Models\CandidateProfile;
use Modules\Recruitment\Models\PipelineStage;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Requests\MoveApplicationStageRequest;
use Modules\Recruitment\Requests\StoreCandidateProfileRequest;
use Modules\Recruitment\Resources\CandidateProfileResource;
use Modules\Recruitment\Resources\RecruitmentApplicationResource;
use Modules\Recruitment\Services\CandidateProfileService;
use Modules\Recruitment\Services\RecruitmentApplicationService;

class CandidateController extends RecruitmentController
{
    public function __construct(
        protected CandidateProfileService $profileService,
        protected CandidateProfileRepositoryInterface $profileRepository,
        protected RecruitmentApplicationRepositoryInterface $applicationRepository,
        protected RecruitmentApplicationService $applicationService
    ) {}

    public function index(Request $request)
    {
        return CandidateProfileResource::collection(
            $this->profileRepository->getWithRelations(
                $this->filtersFromRequest($request),
                (int) $request->input('per_page', 15)
            )
        );
    }

    public function show(CandidateProfile $candidateProfile)
    {
        if ($this->ensureTenantAccess($candidateProfile)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $candidateProfile->load(['tags', 'documents', 'applications.jobPosting']);

        return new CandidateProfileResource($candidateProfile);
    }

    public function store(StoreCandidateProfileRequest $request)
    {
        $profile = $this->profileService->create($request->validated());

        return (new CandidateProfileResource($profile))->response()->setStatusCode(201);
    }

    public function applications(Request $request)
    {
        return RecruitmentApplicationResource::collection(
            $this->applicationRepository->getWithRelations(
                $this->filtersFromRequest($request),
                (int) $request->input('per_page', 15)
            )
        );
    }

    public function showApplication(RecruitmentApplication $application)
    {
        if ($this->ensureTenantAccess($application)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $application->load(['candidateProfile', 'jobPosting', 'currentStage', 'stageHistory']);

        return new RecruitmentApplicationResource($application);
    }

    public function moveStage(MoveApplicationStageRequest $request, RecruitmentApplication $application)
    {
        $stage = PipelineStage::findOrFail($request->stage_id);
        $updated = $this->applicationService->moveToStage(
            $application,
            $stage,
            $request->notes,
            $request->stage_score
        );

        return new RecruitmentApplicationResource($updated);
    }

    public function kanban(int $pipelineId)
    {
        return response()->json([
            'data' => $this->applicationRepository->getKanbanData($pipelineId),
        ]);
    }
}
