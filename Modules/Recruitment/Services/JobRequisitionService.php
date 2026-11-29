<?php

namespace Modules\Recruitment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Recruitment\Enums\ApprovalStatus;
use Modules\Recruitment\Enums\RequisitionStatus;
use Modules\Recruitment\Events\RequisitionApproved;
use Modules\Recruitment\Events\RequisitionRejected;
use Modules\Recruitment\Events\RequisitionSubmitted;
use Modules\Recruitment\Helpers\RecruitmentActivityLogger;
use Modules\Recruitment\Interfaces\JobRequisitionRepositoryInterface;
use Modules\Recruitment\Models\JobRequisition;
use Modules\Recruitment\Models\RequisitionApproval;

class JobRequisitionService
{
    /** @var array<int, string> */
    public const APPROVAL_CHAIN = [
        1 => 'department_manager',
        2 => 'hr',
        3 => 'finance',
        4 => 'director',
    ];

    public function __construct(
        protected JobRequisitionRepositoryInterface $requisitions
    ) {}

    public function create(array $data): JobRequisition
    {
        return DB::transaction(function () use ($data) {
            $requisition = $this->requisitions->create(array_merge($data, [
                'requisition_code' => $this->requisitions->generateCode(),
                'status' => RequisitionStatus::Draft->value,
                'current_approval_step' => 0,
            ]));

            RecruitmentActivityLogger::log($requisition, 'requisition.created', 'Job requisition created');

            return $requisition->fresh(['jobCategory', 'department']);
        });
    }

    public function update(JobRequisition $requisition, array $data): JobRequisition
    {
        if (! in_array($requisition->status?->value ?? $requisition->status, [RequisitionStatus::Draft->value, RequisitionStatus::OnHold->value], true)) {
            throw ValidationException::withMessages([
                'status' => __('Only draft or on-hold requisitions can be edited.'),
            ]);
        }

        $old = $requisition->only(array_keys($data));
        $updated = $this->requisitions->update($requisition, $data);
        RecruitmentActivityLogger::audit($updated, 'updated', $old, $data);

        return $updated;
    }

    public function submitForApproval(JobRequisition $requisition, ?int $requestedBy = null): JobRequisition
    {
        return DB::transaction(function () use ($requisition, $requestedBy) {
            $requisition->approvals()->delete();

            foreach (self::APPROVAL_CHAIN as $step => $role) {
                RequisitionApproval::create([
                    'company_id' => $requisition->company_id,
                    'requisition_id' => $requisition->id,
                    'step_order' => $step,
                    'approver_role' => $role,
                    'status' => ApprovalStatus::Pending->value,
                    'created_by' => creatorId(),
                ]);
            }

            $requisition->update([
                'status' => RequisitionStatus::Pending->value,
                'requested_by' => $requestedBy ?? creatorId(),
                'current_approval_step' => 1,
                'rejection_reason' => null,
            ]);

            RecruitmentActivityLogger::log($requisition, 'requisition.submitted', 'Submitted for approval');

            RequisitionSubmitted::dispatch($requisition->fresh(['approvals']));

            return $requisition->fresh(['approvals']);
        });
    }

    public function processApproval(
        JobRequisition $requisition,
        int $stepOrder,
        string $decision,
        ?string $comments = null,
        ?int $approverId = null
    ): JobRequisition {
        return DB::transaction(function () use ($requisition, $stepOrder, $decision, $comments, $approverId) {
            $approval = $requisition->approvals()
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

                $requisition->update([
                    'status' => RequisitionStatus::Rejected->value,
                    'rejection_reason' => $comments,
                    'current_approval_step' => $stepOrder,
                ]);

                RecruitmentActivityLogger::log($requisition, 'requisition.rejected', $comments ?? 'Requisition rejected');

                RequisitionRejected::dispatch($requisition->fresh(['approvals']));

                return $requisition->fresh(['approvals']);
            }

            $approval->update([
                'status' => ApprovalStatus::Approved->value,
                'comments' => $comments,
                'approver_id' => $approverId ?? creatorId(),
                'acted_at' => now(),
            ]);

            $nextStep = $stepOrder + 1;
            $isFinal = ! isset(self::APPROVAL_CHAIN[$nextStep]);

            if ($isFinal) {
                $requisition->update([
                    'status' => RequisitionStatus::Approved->value,
                    'approved_by' => $approverId ?? creatorId(),
                    'approval_date' => now(),
                    'current_approval_step' => $stepOrder,
                ]);
                RecruitmentActivityLogger::log($requisition, 'requisition.approved', 'All approvals completed');
                RequisitionApproved::dispatch($requisition->fresh(['approvals']));
            } else {
                $requisition->update(['current_approval_step' => $nextStep]);
                RecruitmentActivityLogger::log($requisition, 'requisition.step_approved', "Step {$stepOrder} approved");
            }

            return $requisition->fresh(['approvals']);
        });
    }

    public function reopen(JobRequisition $requisition, ?string $reason = null): JobRequisition
    {
        return DB::transaction(function () use ($requisition, $reason) {
            $requisition->update([
                'status' => RequisitionStatus::Draft->value,
                'reopened_at' => now(),
                'reopened_by' => creatorId(),
                'rejection_reason' => null,
                'current_approval_step' => 0,
                'on_hold_reason' => null,
            ]);

            $requisition->approvals()->delete();

            RecruitmentActivityLogger::log($requisition, 'requisition.reopened', $reason);

            return $requisition->fresh();
        });
    }

    public function putOnHold(JobRequisition $requisition, string $reason): JobRequisition
    {
        $requisition->update([
            'status' => RequisitionStatus::OnHold->value,
            'on_hold_reason' => $reason,
        ]);

        RecruitmentActivityLogger::log($requisition, 'requisition.on_hold', $reason);

        return $requisition->fresh();
    }

    public function close(JobRequisition $requisition): JobRequisition
    {
        $requisition->update(['status' => RequisitionStatus::Closed->value]);
        RecruitmentActivityLogger::log($requisition, 'requisition.closed', 'Requisition closed');

        return $requisition->fresh();
    }

    public function delete(JobRequisition $requisition): bool
    {
        if ($this->requisitions->hasJobPostings($requisition)) {
            throw ValidationException::withMessages([
                'requisition' => __('Cannot delete requisition with associated job postings.'),
            ]);
        }

        return DB::transaction(function () use ($requisition) {
            RecruitmentActivityLogger::log($requisition, 'requisition.deleted', 'Requisition deleted');

            return $this->requisitions->delete($requisition);
        });
    }
}
