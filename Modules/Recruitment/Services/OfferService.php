<?php

namespace Modules\Recruitment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Recruitment\Enums\ApprovalStatus;
use Modules\Recruitment\Enums\OfferStatus;
use Modules\Recruitment\Events\OfferReleased;
use Modules\Recruitment\Events\OfferResponseRecorded;
use Modules\Recruitment\Events\OfferSubmitted;
use Modules\Recruitment\Helpers\RecruitmentActivityLogger;
use Modules\Recruitment\Interfaces\OfferRepositoryInterface;
use Modules\Recruitment\Models\Offer;
use Modules\Recruitment\Models\OfferApproval;

class OfferService
{
    /** @var array<int, string> */
    public const APPROVAL_CHAIN = [
        1 => 'hr',
        2 => 'finance',
        3 => 'director',
    ];

    public function __construct(
        protected OfferRepositoryInterface $offers
    ) {}

    public function create(array $data): Offer
    {
        return DB::transaction(function () use ($data) {
            $offer = $this->offers->create(array_merge($data, [
                'offer_date' => $data['offer_date'] ?? now()->toDateString(),
                'status' => OfferStatus::Draft->value,
                'current_approval_step' => 0,
            ]));

            RecruitmentActivityLogger::log($offer, 'offer.created', 'Offer draft created');

            return $offer->fresh(['candidate', 'job']);
        });
    }

    public function update(Offer $offer, array $data): Offer
    {
        if (! in_array($offer->status, [OfferStatus::Draft->value, 'Draft', 'Negotiating'], true)) {
            throw ValidationException::withMessages([
                'status' => __('Only draft offers can be edited.'),
            ]);
        }

        return $this->offers->update($offer, $data);
    }

    public function submitForApproval(Offer $offer): Offer
    {
        return DB::transaction(function () use ($offer) {
            $offer->approvals()->delete();

            foreach (self::APPROVAL_CHAIN as $step => $role) {
                OfferApproval::create([
                    'company_id' => $offer->company_id,
                    'offer_id' => $offer->id,
                    'step_order' => $step,
                    'approver_role' => $role,
                    'status' => ApprovalStatus::Pending->value,
                    'created_by' => creatorId(),
                ]);
            }

            $offer->update([
                'status' => OfferStatus::PendingApproval->value,
                'current_approval_step' => 1,
            ]);

            RecruitmentActivityLogger::log($offer, 'offer.submitted', 'Offer submitted for approval');

            OfferSubmitted::dispatch($offer->fresh(['approvals', 'candidate', 'job']));

            return $offer->fresh(['approvals']);
        });
    }

    public function processApproval(Offer $offer, int $stepOrder, string $decision, ?string $comments = null, ?int $approverId = null): Offer
    {
        return DB::transaction(function () use ($offer, $stepOrder, $decision, $comments, $approverId) {
            $approval = $offer->approvals()
                ->where('step_order', $stepOrder)
                ->where('status', ApprovalStatus::Pending->value)
                ->firstOrFail();

            if ($decision === 'reject') {
                $approval->update([
                    'status' => ApprovalStatus::Rejected->value,
                    'comments' => $comments,
                    'rejection_reason' => $comments,
                    'approver_id' => $approverId ?? creatorId(),
                    'acted_at' => now(),
                ]);

                $offer->update(['status' => OfferStatus::Rejected->value]);
                RecruitmentActivityLogger::log($offer, 'offer.rejected', $comments);

                return $offer->fresh(['approvals']);
            }

            $approval->update([
                'status' => ApprovalStatus::Approved->value,
                'comments' => $comments,
                'approver_id' => $approverId ?? creatorId(),
                'acted_at' => now(),
            ]);

            $nextStep = $stepOrder + 1;

            if (! isset(self::APPROVAL_CHAIN[$nextStep])) {
                $offer->update([
                    'status' => OfferStatus::Approved->value,
                    'approved_by' => $approverId ?? creatorId(),
                    'current_approval_step' => $stepOrder,
                ]);
            } else {
                $offer->update(['current_approval_step' => $nextStep]);
            }

            RecruitmentActivityLogger::log($offer, 'offer.step_approved', "Approval step {$stepOrder} completed");

            return $offer->fresh(['approvals']);
        });
    }

    public function release(Offer $offer): Offer
    {
        if (! in_array($offer->status, [OfferStatus::Approved->value, 'Approved'], true)) {
            throw ValidationException::withMessages([
                'status' => __('Offer must be approved before release.'),
            ]);
        }

        $offer->update([
            'status' => OfferStatus::Released->value,
            'released_at' => now(),
        ]);

        RecruitmentActivityLogger::log($offer, 'offer.released', 'Offer released to candidate');

        OfferReleased::dispatch($offer->fresh(['candidate', 'job']));

        return $offer->fresh();
    }

    public function recordResponse(Offer $offer, string $decision, ?string $reason = null): Offer
    {
        $status = $decision === 'accept' ? OfferStatus::Accepted->value : OfferStatus::Rejected->value;

        $offer->update([
            'status' => $status,
            'response_date' => now()->toDateString(),
            'decline_reason' => $decision === 'reject' ? $reason : null,
            'joining_confirmed_at' => $decision === 'accept' ? now() : null,
        ]);

        RecruitmentActivityLogger::log($offer, 'offer.response', "Candidate {$decision}ed offer");

        OfferResponseRecorded::dispatch($offer->fresh(['candidate', 'job']), $decision);

        return $offer->fresh();
    }
}
