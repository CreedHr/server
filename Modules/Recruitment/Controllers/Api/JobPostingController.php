<?php

namespace Modules\Recruitment\Controllers\Api;

use App\Models\JobPosting;
use Illuminate\Http\Request;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\JobPostingRepositoryInterface;
use Modules\Recruitment\Requests\StoreJobPostingRequest;
use Modules\Recruitment\Requests\UpdateJobPostingRequest;
use Modules\Recruitment\Resources\JobPostingResource;
use Modules\Recruitment\Services\JobPostingService;

class JobPostingController extends RecruitmentController
{
    public function __construct(
        protected JobPostingService $service,
        protected JobPostingRepositoryInterface $repository
    ) {}

    public function index(Request $request)
    {
        return JobPostingResource::collection(
            $this->repository->getWithRelations(
                $this->filtersFromRequest($request),
                (int) $request->input('per_page', 15)
            )
        );
    }

    public function show(JobPosting $jobPosting)
    {
        if ($this->ensureTenantAccess($jobPosting)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $jobPosting->load(['skills', 'hiringPipeline.stages', 'requisition']);

        return new JobPostingResource($jobPosting);
    }

    public function store(StoreJobPostingRequest $request)
    {
        $posting = $this->service->create($request->validated());

        return (new JobPostingResource($posting))->response()->setStatusCode(201);
    }

    public function update(UpdateJobPostingRequest $request, JobPosting $jobPosting)
    {
        if ($this->ensureTenantAccess($jobPosting)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return new JobPostingResource($this->service->update($jobPosting, $request->validated()));
    }

    public function destroy(JobPosting $jobPosting)
    {
        if ($this->ensureTenantAccess($jobPosting)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $jobPosting->delete();

        return response()->json(['message' => 'Deleted']);
    }

    public function publish(JobPosting $jobPosting)
    {
        if ($this->ensureTenantAccess($jobPosting)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return new JobPostingResource($this->service->publish($jobPosting));
    }
}
