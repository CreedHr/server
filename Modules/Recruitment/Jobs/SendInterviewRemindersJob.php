<?php

namespace Modules\Recruitment\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Recruitment\Enums\InterviewStatus;
use Modules\Recruitment\Models\Interview;
use Modules\Recruitment\Services\InterviewService;
use Modules\Recruitment\Services\RecruitmentNotificationService;

class SendInterviewRemindersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(
        RecruitmentNotificationService $notifications,
        InterviewService $interviews
    ): void {
        $hours = (int) config('recruitment.notifications.interview_reminder_hours', 24);
        $targetDate = now()->addHours($hours)->toDateString();

        Interview::query()
            ->where('status', InterviewStatus::Scheduled->value)
            ->whereNull('reminder_sent_at')
            ->whereDate('scheduled_date', $targetDate)
            ->with(['candidate', 'job', 'panels.interviewer'])
            ->chunkById(50, function ($rows) use ($notifications, $interviews) {
                foreach ($rows as $interview) {
                    $this->notifyInterview($notifications, $interview, 'interview.reminder');
                    $interviews->markReminderSent($interview);
                }
            });
    }

    protected function notifyInterview(
        RecruitmentNotificationService $notifications,
        Interview $interview,
        string $event
    ): void {
        $payload = [
            'job_title' => $interview->job?->title,
            'scheduled_date' => $interview->scheduled_date?->format('Y-m-d'),
            'scheduled_time' => $interview->scheduled_time,
            'meeting_link' => $interview->meeting_link,
        ];

        $candidateEmail = $interview->candidate?->email;
        if ($candidateEmail) {
            $notifications->queue(
                $interview,
                $event,
                $candidateEmail,
                trim(($interview->candidate->first_name ?? '').' '.($interview->candidate->last_name ?? '')),
                $payload
            );
        }

        foreach ($interview->panels ?? [] as $panel) {
            if ($panel->interviewer?->email) {
                $notifications->queue(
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
