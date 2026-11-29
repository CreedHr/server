<?php

namespace Modules\Recruitment\Controllers\Web;

use App\Models\Department;
use App\Models\JobCategory;
use App\Models\JobRequisition;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\JobRequisitionRepositoryInterface;
use Modules\Recruitment\Requests\ProcessRequisitionApprovalRequest;
use Modules\Recruitment\Requests\StoreJobRequisitionRequest;
use Modules\Recruitment\Requests\UpdateJobRequisitionRequest;
use Modules\Recruitment\Services\JobRequisitionService;

class JobRequisitionController extends RecruitmentController
{
    public function __construct(
        protected JobRequisitionService $service,
        protected JobRequisitionRepositoryInterface $repository
    ) {}

    public function index(Request $request)
    {
        $jobRequisitions = $this->repository->getWithRelations(
            $this->filtersFromRequest($request),
            (int) ($request->per_page ?? 10)
        );

        return Inertia::render('hr/recruitment/job-requisitions/index', [
            'jobRequisitions' => $jobRequisitions,
            'jobCategories' => JobCategory::whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name')->get(),
            'departments' => Department::with('branch')
                ->whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name', 'branch_id')->get(),
            'filters' => $request->all(['search', 'status', 'priority', 'per_page']),
        ]);
    }

    public function store(StoreJobRequisitionRequest $request)
    {
        $this->service->create($request->validated());

        return redirect()->back()->with('success', __('Job requisition created successfully'));
    }

    public function update(UpdateJobRequisitionRequest $request, JobRequisition $jobRequisition)
    {
        if ($response = $this->ensureTenantAccess($jobRequisition)) {
            return $response;
        }

        $this->service->update($jobRequisition, $request->validated());

        return redirect()->back()->with('success', __('Job requisition updated successfully'));
    }

    public function destroy(JobRequisition $jobRequisition)
    {
        if ($response = $this->ensureTenantAccess($jobRequisition)) {
            return $response;
        }

        try {
            $this->service->delete($jobRequisition);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', __('Job requisition deleted successfully'));
    }

    public function updateStatus(Request $request, JobRequisition $jobRequisition)
    {
        if ($response = $this->ensureTenantAccess($jobRequisition)) {
            return $response;
        }

        $request->validate([
            'status' => 'required|in:Draft,Pending,Pending Approval,Approved,Rejected,On Hold,Closed',
        ]);

        $status = $request->status === 'Pending Approval' ? 'Pending' : $request->status;

        match ($status) {
            'Pending' => $this->service->submitForApproval($jobRequisition),
            'On Hold' => $this->service->putOnHold($jobRequisition, $request->input('reason', '')),
            'Closed' => $this->service->close($jobRequisition),
            default => $jobRequisition->update([
                'status' => $status,
                'approved_by' => $status === 'Approved' ? creatorId() : $jobRequisition->approved_by,
                'approval_date' => $status === 'Approved' ? now() : $jobRequisition->approval_date,
            ]),
        };

        return redirect()->back()->with('success', __('Job requisition status updated successfully'));
    }

    public function submit(JobRequisition $jobRequisition)
    {
        if ($response = $this->ensureTenantAccess($jobRequisition)) {
            return $response;
        }

        $this->service->submitForApproval($jobRequisition);

        return redirect()->back()->with('success', __('Requisition submitted for approval'));
    }

    public function processApproval(ProcessRequisitionApprovalRequest $request, JobRequisition $jobRequisition)
    {
        $this->service->processApproval(
            $jobRequisition,
            (int) $request->step_order,
            $request->decision,
            $request->comments,
            $request->approver_id
        );

        return redirect()->back()->with('success', __('Approval processed successfully'));
    }

    public function reopen(Request $request, JobRequisition $jobRequisition)
    {
        if ($response = $this->ensureTenantAccess($jobRequisition)) {
            return $response;
        }

        $this->service->reopen($jobRequisition, $request->input('reason'));

        return redirect()->back()->with('success', __('Requisition reopened'));
    }
}
