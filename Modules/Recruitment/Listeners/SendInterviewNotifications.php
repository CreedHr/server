<?php

namespace Modules\Recruitment\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Recruitment\Events\InterviewRescheduled;
use Modules\Recruitment\Events\InterviewScheduled;
use Modules\Recruitment\Services\RecruitmentNotificationService;

class SendInterviewNotifications implements ShouldQueue
{
    public function __construct(protected RecruitmentNotificationService $notifications) {}

    public function handleScheduled(InterviewScheduled $event): void
    {
        $this->notify($event->interview, 'interview.scheduled');
    }

    public function handleRescheduled(InterviewRescheduled $event): void
    {
        $this->notify($event->interview, 'interview.rescheduled');
    }

    protected function notify($interview, string $event): void
    {
        $interview->loadMissing(['candidate', 'job', 'panels.interviewer']);

        $payload = [
            'job_title' => $interview->job?->title,
            'scheduled_date' => $interview->scheduled_date?->format('Y-m-d'),
            'scheduled_time' => $interview->scheduled_time,
            'meeting_link' => $interview->meeting_link,
        ];

        if ($interview->candidate?->email) {
            $this->notifications->queue(
                $interview,
                $event,
                $interview->candidate->email,
                trim(($interview->candidate->first_name ?? '').' '.($interview->candidate->last_name ?? '')),
                $payload
            );
        }

        foreach ($interview->panels ?? [] as $panel) {
            if ($panel->interviewer?->email) {
                $this->notifications->queue(
                    $interview,
                    $event,
                    $panel->interviewer->email,
                    $panel->interviewer->name,
                    $payload
                );
            }
        }
    }
}
