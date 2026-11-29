<?php

namespace Modules\Recruitment\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Recruitment\Models\RecruitmentNotification;
use Modules\Recruitment\Services\RecruitmentNotificationService;

class SendRecruitmentNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $notificationId) {}

    public function handle(RecruitmentNotificationService $notifications): void
    {
        $notification = RecruitmentNotification::query()->find($this->notificationId);

        if (! $notification) {
            return;
        }

        $notifications->send($notification);
    }
}
