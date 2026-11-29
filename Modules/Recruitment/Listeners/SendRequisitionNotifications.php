<?php

namespace Modules\Recruitment\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Recruitment\Events\RequisitionApproved;
use Modules\Recruitment\Events\RequisitionRejected;
use Modules\Recruitment\Events\RequisitionSubmitted;
use Modules\Recruitment\Helpers\RecruitmentRecipientResolver;
use Modules\Recruitment\Services\RecruitmentNotificationService;

class SendRequisitionNotifications implements ShouldQueue
{
    public function __construct(protected RecruitmentNotificationService $notifications) {}

    public function handleSubmitted(RequisitionSubmitted $event): void
    {
        $this->notifyHr($event->requisition, 'requisition.submitted');
    }

    public function handleApproved(RequisitionApproved $event): void
    {
        $this->notifyHr($event->requisition, 'requisition.approved');
    }

    public function handleRejected(RequisitionRejected $event): void
    {
        $this->notifyHr($event->requisition, 'requisition.rejected');
    }

    protected function notifyHr($requisition, string $event): void
    {
        $payload = [
            'title' => $requisition->title,
            'requisition_code' => $requisition->requisition_code,
        ];

        foreach (RecruitmentRecipientResolver::hrUsers($requisition->company_id) as $user) {
            $this->notifications->queue(
                $requisition,
                $event,
                $user->email,
                $user->name,
                $payload
            );
        }
    }
}
