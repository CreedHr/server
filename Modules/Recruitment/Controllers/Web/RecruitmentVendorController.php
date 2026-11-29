<?php

namespace Modules\Recruitment\Controllers\Web;

use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\RecruitmentVendorRepositoryInterface;
use Modules\Recruitment\Requests\StoreRecruitmentVendorRequest;
use Modules\Recruitment\Models\RecruitmentVendor;

class RecruitmentVendorController extends RecruitmentController
{
    public function __construct(
        protected RecruitmentVendorRepositoryInterface $repository
    ) {}

    public function index(\Illuminate\Http\Request $request)
    {
        $vendors = $this->repository->getActive(
            $this->filtersFromRequest($request),
            (int) ($request->per_page ?? 15)
        );

        return Inertia::render('hr/recruitment/vendors/index', [
            'vendors' => $vendors,
            'filters' => $request->all(['search', 'per_page']),
        ]);
    }

    public function store(StoreRecruitmentVendorRequest $request)
    {
        $this->repository->create($request->validated());

        return redirect()->back()->with('success', __('Vendor created successfully'));
    }

    public function update(StoreRecruitmentVendorRequest $request, RecruitmentVendor $vendor)
    {
        if ($response = $this->ensureTenantAccess($vendor)) {
            return $response;
        }

        $this->repository->update($vendor, $request->validated());

        return redirect()->back()->with('success', __('Vendor updated successfully'));
    }

    public function destroy(RecruitmentVendor $vendor)
    {
        if ($response = $this->ensureTenantAccess($vendor)) {
            return $response;
        }

        $this->repository->delete($vendor);

        return redirect()->back()->with('success', __('Vendor deleted successfully'));
    }
}
