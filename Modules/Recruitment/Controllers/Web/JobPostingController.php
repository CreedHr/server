<?php

namespace Modules\Recruitment\Controllers\Web;

use App\Models\Department;
use App\Models\JobLocation;
use App\Models\JobPosting;
use App\Models\JobRequisition;
use App\Models\JobType;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\JobPostingRepositoryInterface;
use Modules\Recruitment\Requests\StoreJobPostingRequest;
use Modules\Recruitment\Requests\UpdateJobPostingRequest;
use Modules\Recruitment\Services\JobPostingService;

class JobPostingController extends RecruitmentController
{
    public function __construct(
        protected JobPostingService $service,
        protected JobPostingRepositoryInterface $repository
    ) {}

    public function index(Request $request)
    {
        $jobPostings = $this->repository->getWithRelations(
            $this->filtersFromRequest($request),
            (int) ($request->per_page ?? 10)
        );

        return Inertia::render('hr/recruitment/job-postings/index', [
            'jobPostings' => $jobPostings,
            'requisitions' => JobRequisition::whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'Approved')->select('id', 'title', 'requisition_code')->get(),
            'jobTypes' => JobType::whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name')->get(),
            'locations' => JobLocation::whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name')->get(),
            'departments' => Department::with('branch:id,name')
                ->whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name', 'branch_id')->get(),
            'filters' => $request->all(['search', 'status', 'is_published', 'per_page']),
        ]);
    }

    public function store(StoreJobPostingRequest $request)
    {
        $this->service->create($request->validated());

        return redirect()->back()->with('success', __('Job posting created successfully'));
    }

    public function update(UpdateJobPostingRequest $request, JobPosting $jobPosting)
    {
        if ($response = $this->ensureTenantAccess($jobPosting)) {
            return $response;
        }

        $this->service->update($jobPosting, $request->validated());

        return redirect()->back()->with('success', __('Job posting updated successfully'));
    }

    public function destroy(JobPosting $jobPosting)
    {
        if ($response = $this->ensureTenantAccess($jobPosting)) {
            return $response;
        }

        if ($jobPosting->candidates()->count() > 0) {
            return redirect()->back()->with('error', __('Cannot delete job posting as it has associated candidates'));
        }

        $jobPosting->delete();

        return redirect()->back()->with('success', __('Job posting deleted successfully'));
    }

    public function publish(JobPosting $jobPosting)
    {
        if ($response = $this->ensureTenantAccess($jobPosting)) {
            return $response;
        }

        $this->service->publish($jobPosting);

        return redirect()->back()->with('success', __('Job posting published successfully'));
    }

    public function unpublish(JobPosting $jobPosting)
    {
        if ($response = $this->ensureTenantAccess($jobPosting)) {
            return $response;
        }

        $this->service->unpublish($jobPosting);

        return redirect()->back()->with('success', __('Job posting unpublished successfully'));
    }
}
