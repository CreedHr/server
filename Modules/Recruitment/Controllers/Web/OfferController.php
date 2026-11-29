<?php

namespace Modules\Recruitment\Controllers\Web;

use App\Models\Candidate;
use App\Models\Department;
use App\Models\Offer;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\OfferRepositoryInterface;
use Modules\Recruitment\Requests\ProcessOfferApprovalRequest;
use Modules\Recruitment\Requests\StoreOfferRequest;
use Modules\Recruitment\Services\OfferService;

class OfferController extends RecruitmentController
{
    public function __construct(
        protected OfferService $service,
        protected OfferRepositoryInterface $repository
    ) {}

    public function index(Request $request)
    {
        $offers = $this->repository->getWithRelations(
            $this->filtersFromRequest($request),
            (int) ($request->per_page ?? 10)
        );

        $employees = User::whereIn('created_by', getCompanyAndUsersId())
            ->whereIn('type', ['manager', 'hr'])->select('id', 'name')->get();

        $currentUser = auth()->user();
        if ($currentUser && ! $employees->contains('id', $currentUser->id)) {
            $employees->push($currentUser);
        }

        return Inertia::render('hr/recruitment/offers/index', [
            'offers' => $offers,
            'candidates' => Candidate::whereIn('created_by', getCompanyAndUsersId())
                ->select('id', 'first_name', 'last_name')->get(),
            'departments' => Department::with('branch')
                ->whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name', 'branch_id')->get(),
            'employees' => $employees,
            'currentUser' => $currentUser,
            'filters' => $request->all(['search', 'status', 'candidate_id', 'per_page']),
        ]);
    }

    public function store(StoreOfferRequest $request)
    {
        $candidate = Candidate::findOrFail($request->candidate_id);

        $this->service->create(array_merge($request->validated(), [
            'job_id' => $candidate->job_id,
        ]));

        return redirect()->back()->with('success', __('Offer created successfully'));
    }

    public function update(StoreOfferRequest $request, Offer $offer)
    {
        if ($response = $this->ensureTenantAccess($offer)) {
            return $response;
        }

        try {
            $this->service->update($offer, $request->validated());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->with('error', collect($e->errors())->flatten()->first());
        }

        return redirect()->back()->with('success', __('Offer updated successfully'));
    }

    public function destroy(Offer $offer)
    {
        if ($response = $this->ensureTenantAccess($offer)) {
            return $response;
        }

        $offer->delete();

        return redirect()->back()->with('success', __('Offer deleted successfully'));
    }

    public function submit(Offer $offer)
    {
        if ($response = $this->ensureTenantAccess($offer)) {
            return $response;
        }

        $this->service->submitForApproval($offer);

        return redirect()->back()->with('success', __('Offer submitted for approval'));
    }

    public function processApproval(ProcessOfferApprovalRequest $request, Offer $offer)
    {
        $this->service->processApproval(
            $offer,
            (int) $request->step_order,
            $request->decision,
            $request->comments,
            $request->approver_id
        );

        return redirect()->back()->with('success', __('Offer approval processed'));
    }

    public function release(Offer $offer)
    {
        if ($response = $this->ensureTenantAccess($offer)) {
            return $response;
        }

        try {
            $this->service->release($offer);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->with('error', collect($e->errors())->flatten()->first());
        }

        return redirect()->back()->with('success', __('Offer released to candidate'));
    }

    public function updateStatus(Request $request, Offer $offer)
    {
        if ($response = $this->ensureTenantAccess($offer)) {
            return $response;
        }

        $request->validate(['status' => 'required|in:Draft,Sent,Accepted,Negotiating,Declined,Expired,Released,Rejected']);

        if (in_array($request->status, ['Accepted', 'Declined'], true)) {
            $this->service->recordResponse(
                $offer,
                $request->status === 'Accepted' ? 'accept' : 'reject',
                $request->input('decline_reason')
            );
        } else {
            $offer->update(['status' => $request->status]);
        }

        return redirect()->back()->with('success', __('Offer status updated successfully'));
    }
}
