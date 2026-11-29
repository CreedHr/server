<?php

namespace Modules\Recruitment\Controllers\Api;

use App\Models\Interview;
use Illuminate\Http\Request;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\InterviewRepositoryInterface;
use Modules\Recruitment\Requests\ScheduleInterviewRequest;
use Modules\Recruitment\Resources\InterviewResource;
use Modules\Recruitment\Services\InterviewService;

class InterviewController extends RecruitmentController
{
    public function __construct(
        protected InterviewService $service,
        protected InterviewRepositoryInterface $repository
    ) {}

    public function index(Request $request)
    {
        return InterviewResource::collection(
            $this->repository->getWithRelations(
                $this->filtersFromRequest($request),
                (int) $request->input('per_page', 15)
            )
        );
    }

    public function show(Interview $interview)
    {
        if ($this->ensureTenantAccess($interview)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $interview->load(['candidate', 'job', 'panels.interviewer', 'feedback']);

        return new InterviewResource($interview);
    }

    public function store(ScheduleInterviewRequest $request)
    {
        $interview = $this->service->schedule($request->validated());

        return (new InterviewResource($interview))->response()->setStatusCode(201);
    }

    public function calendar(Request $request)
    {
        $date = $request->input('date', now()->toDateString());

        return InterviewResource::collection(
            $this->repository->getScheduledForDate($date, ['candidate', 'job', 'panels.interviewer'])
        );
    }
}
