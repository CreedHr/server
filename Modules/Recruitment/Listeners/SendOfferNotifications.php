<?php

namespace Modules\Recruitment\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Recruitment\Events\OfferReleased;
use Modules\Recruitment\Events\OfferResponseRecorded;
use Modules\Recruitment\Events\OfferSubmitted;
use Modules\Recruitment\Helpers\RecruitmentRecipientResolver;
use Modules\Recruitment\Services\RecruitmentNotificationService;

class SendOfferNotifications implements ShouldQueue
{
    public function __construct(protected RecruitmentNotificationService $notifications) {}

    public function handleSubmitted(OfferSubmitted $event): void
    {
        $offer = $event->offer->loadMissing(['candidate', 'job']);
        $payload = [
            'candidate_name' => trim(($offer->candidate?->first_name ?? '').' '.($offer->candidate?->last_name ?? '')),
            'job_title' => $offer->job?->title,
        ];

        foreach (RecruitmentRecipientResolver::hrUsers($offer->company_id) as $user) {
            $this->notifications->queue(
                $offer,
                'offer.submitted',
                $user->email,
                $user->name,
                $payload
            );
        }
    }

    public function handleReleased(OfferReleased $event): void
    {
        $offer = $event->offer->loadMissing(['candidate', 'job']);

        if (! $offer->candidate?->email) {
            return;
        }

        $this->notifications->queue(
            $offer,
            'offer.released',
            $offer->candidate->email,
            trim(($offer->candidate->first_name ?? '').' '.($offer->candidate->last_name ?? '')),
            ['job_title' => $offer->job?->title]
        );
    }

    public function handleResponse(OfferResponseRecorded $event): void
    {
        $offer = $event->offer->loadMissing(['candidate', 'job']);
        $payload = [
            'candidate_name' => trim(($offer->candidate?->first_name ?? '').' '.($offer->candidate?->last_name ?? '')),
            'job_title' => $offer->job?->title,
            'decision' => $event->decision,
        ];

        foreach (RecruitmentRecipientResolver::hrUsers($offer->company_id) as $user) {
            $this->notifications->queue(
                $offer,
                'offer.response',
                $user->email,
                $user->name,
                $payload
            );
        }
    }
}
