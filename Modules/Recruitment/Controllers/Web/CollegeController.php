<?php

namespace Modules\Recruitment\Controllers\Web;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\CollegeRepositoryInterface;
use Modules\Recruitment\Models\College;
use Modules\Recruitment\Requests\StoreCollegeRequest;
use Modules\Recruitment\Requests\UpdateCollegeRequest;
use Modules\Recruitment\Services\CampusHiringService;

class CollegeController extends RecruitmentController
{
    public function __construct(
        protected CampusHiringService $service,
        protected CollegeRepositoryInterface $repository,
    ) {}

    public function index(Request $request)
    {
        $filters = $request->only([
            'search', 'country', 'state', 'zone', 'city', 'tier', 'is_active', 'per_page', 'sort_by', 'sort_dir',
        ]);

        return Inertia::render('hr/recruitment/colleges/index', [
            'colleges' => $this->repository->getWithRelations($filters, (int) ($request->per_page ?? 15)),
            'filterOptions' => $this->service->filterOptions(),
            'filters' => $filters,
        ]);
    }

    public function store(StoreCollegeRequest $request)
    {
        $this->service->createCollege($request->validated());

        return redirect()->back()->with('success', __('College created successfully'));
    }

    public function update(UpdateCollegeRequest $request, College $college)
    {
        if ($response = $this->ensureTenantAccess($college)) {
            return $response;
        }

        $this->service->updateCollege($college, $request->validated());

        return redirect()->back()->with('success', __('College updated successfully'));
    }

    public function destroy(College $college)
    {
        if ($response = $this->ensureTenantAccess($college)) {
            return $response;
        }

        if ($college->drives()->exists()) {
            return redirect()->back()->with('error', __('Cannot delete a college with campus drives.'));
        }

        $college->delete();

        return redirect()->back()->with('success', __('College deleted successfully'));
    }
}
