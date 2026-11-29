<?php

namespace Modules\Recruitment\Controllers\Api;

use App\Models\Offer;
use Illuminate\Http\Request;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\OfferRepositoryInterface;
use Modules\Recruitment\Requests\ProcessOfferApprovalRequest;
use Modules\Recruitment\Requests\StoreOfferRequest;
use Modules\Recruitment\Resources\OfferResource;
use Modules\Recruitment\Services\OfferService;

class OfferController extends RecruitmentController
{
    public function __construct(
        protected OfferService $service,
        protected OfferRepositoryInterface $repository
    ) {}

    public function index(Request $request)
    {
        return OfferResource::collection(
            $this->repository->getWithRelations(
                $this->filtersFromRequest($request),
                (int) $request->input('per_page', 15)
            )
        );
    }

    public function show(Offer $offer)
    {
        if ($this->ensureTenantAccess($offer)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $offer->load(['candidate', 'job', 'approvals.approver']);

        return new OfferResource($offer);
    }

    public function store(StoreOfferRequest $request)
    {
        $candidate = \App\Models\Candidate::findOrFail($request->candidate_id);
        $offer = $this->service->create(array_merge($request->validated(), ['job_id' => $candidate->job_id]));

        return (new OfferResource($offer))->response()->setStatusCode(201);
    }

    public function submit(Offer $offer)
    {
        if ($this->ensureTenantAccess($offer)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return new OfferResource($this->service->submitForApproval($offer));
    }

    public function processApproval(ProcessOfferApprovalRequest $request, Offer $offer)
    {
        return new OfferResource($this->service->processApproval(
            $offer,
            (int) $request->step_order,
            $request->decision,
            $request->comments,
            $request->approver_id
        ));
    }

    public function release(Offer $offer)
    {
        if ($this->ensureTenantAccess($offer)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return new OfferResource($this->service->release($offer));
    }
}
