<?php

namespace Modules\Recruitment\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Recruitment\Enums\ApplicationStatus;
use Modules\Recruitment\Events\ApplicationRejected;
use Modules\Recruitment\Events\ApplicationStageChanged;
use Modules\Recruitment\Events\ApplicationSubmitted;
use Modules\Recruitment\Helpers\RecruitmentRecipientResolver;
use Modules\Recruitment\Services\RecruitmentNotificationService;

class SendApplicationNotifications implements ShouldQueue
{
    public function __construct(protected RecruitmentNotificationService $notifications) {}

    public function handleSubmitted(ApplicationSubmitted $event): void
    {
        $application = $event->application->loadMissing(['candidateProfile', 'jobPosting']);
        $profile = $application->candidateProfile;
        $job = $application->jobPosting;

        $payload = [
            'application_code' => $application->application_code,
            'job_title' => $job?->title,
            'candidate_name' => trim(($profile?->first_name ?? '').' '.($profile?->last_name ?? '')),
            'track_url' => route('api.careers.track', [
                'code' => $application->application_code,
                'email' => $profile?->email,
            ]),
        ];

        if ($profile?->email) {
            $this->notifications->queue(
                $application,
                'application.submitted.candidate',
                $profile->email,
                $payload['candidate_name'] ?: null,
                $payload
            );
        }

        foreach (RecruitmentRecipientResolver::hrUsers($application->company_id) as $user) {
            $this->notifications->queue(
                $application,
                'application.submitted.hr',
                $user->email,
                $user->name,
                $payload
            );
        }
    }

    public function handleStageChanged(ApplicationStageChanged $event): void
    {
        $application = $event->application->loadMissing(['candidateProfile', 'jobPosting']);
        $profile = $application->candidateProfile;

        if (! $profile?->email) {
            return;
        }

        $notifyStatuses = [
            ApplicationStatus::Screening->value,
            ApplicationStatus::Interview->value,
            ApplicationStatus::Offer->value,
            ApplicationStatus::Hired->value,
        ];

        if (! in_array($application->status?->value ?? $application->status, $notifyStatuses, true)) {
            return;
        }

        $this->notifications->queue(
            $application,
            'application.stage_changed',
            $profile->email,
            trim(($profile->first_name ?? '').' '.($profile->last_name ?? '')),
            [
                'job_title' => $application->jobPosting?->title,
                'stage_name' => $event->toStage->name,
            ]
        );
    }

    public function handleRejected(ApplicationRejected $event): void
    {
        $application = $event->application->loadMissing(['candidateProfile', 'jobPosting']);
        $profile = $application->candidateProfile;

        if (! $profile?->email) {
            return;
        }

        $this->notifications->queue(
            $application,
            'application.rejected',
            $profile->email,
            trim(($profile->first_name ?? '').' '.($profile->last_name ?? '')),
            ['job_title' => $application->jobPosting?->title]
        );
    }
}
