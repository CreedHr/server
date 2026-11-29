<?php

namespace Modules\Recruitment\Controllers\Api;

use App\Models\JobRequisition;
use Illuminate\Http\Request;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\JobRequisitionRepositoryInterface;
use Modules\Recruitment\Requests\ProcessRequisitionApprovalRequest;
use Modules\Recruitment\Requests\StoreJobRequisitionRequest;
use Modules\Recruitment\Requests\UpdateJobRequisitionRequest;
use Modules\Recruitment\Resources\JobRequisitionResource;
use Modules\Recruitment\Services\JobRequisitionService;

class JobRequisitionController extends RecruitmentController
{
    public function __construct(
        protected JobRequisitionService $service,
        protected JobRequisitionRepositoryInterface $repository
    ) {}

    public function index(Request $request)
    {
        $paginator = $this->repository->getWithRelations(
            $this->filtersFromRequest($request),
            (int) ($request->input('per_page', 15))
        );

        return JobRequisitionResource::collection($paginator);
    }

    public function show(JobRequisition $jobRequisition)
    {
        if ($response = $this->ensureTenantAccess($jobRequisition)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $jobRequisition->load(['jobCategory', 'department', 'approvals.approver']);

        return new JobRequisitionResource($jobRequisition);
    }

    public function store(StoreJobRequisitionRequest $request)
    {
        $requisition = $this->service->create($request->validated());

        return (new JobRequisitionResource($requisition))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateJobRequisitionRequest $request, JobRequisition $jobRequisition)
    {
        if ($response = $this->ensureTenantAccess($jobRequisition)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $requisition = $this->service->update($jobRequisition, $request->validated());

        return new JobRequisitionResource($requisition);
    }

    public function destroy(JobRequisition $jobRequisition)
    {
        if ($response = $this->ensureTenantAccess($jobRequisition)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $this->service->delete($jobRequisition);

        return response()->json(['message' => 'Deleted']);
    }

    public function submit(JobRequisition $jobRequisition)
    {
        if ($response = $this->ensureTenantAccess($jobRequisition)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return new JobRequisitionResource($this->service->submitForApproval($jobRequisition));
    }

    public function processApproval(ProcessRequisitionApprovalRequest $request, JobRequisition $jobRequisition)
    {
        $requisition = $this->service->processApproval(
            $jobRequisition,
            (int) $request->step_order,
            $request->decision,
            $request->comments,
            $request->approver_id
        );

        return new JobRequisitionResource($requisition);
    }
}
