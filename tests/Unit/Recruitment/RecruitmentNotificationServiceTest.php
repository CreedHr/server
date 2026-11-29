<?php

namespace Tests\Unit\Recruitment;

use Modules\Recruitment\Services\RecruitmentNotificationService;
use Tests\TestCase;

class RecruitmentNotificationServiceTest extends TestCase
{
    public function test_build_message_for_application_submitted_candidate(): void
    {
        $service = app(RecruitmentNotificationService::class);

        $message = $service->buildMessage('application.submitted.candidate', [
            'job_title' => 'Software Engineer',
            'application_code' => 'APP-123',
            'track_url' => 'https://example.com/track',
        ], 'Jane Doe');

        $this->assertStringContainsString('Software Engineer', $message['subject']);
        $this->assertStringContainsString('APP-123', $message['body']);
        $this->assertStringContainsString('Jane Doe', $message['body']);
    }

    public function test_queue_skips_blocked_email_domains_without_database(): void
    {
        $application = new \Modules\Recruitment\Models\RecruitmentApplication([
            'company_id' => 1,
        ]);
        $application->id = 1;

        $notification = app(RecruitmentNotificationService::class)->queue(
            $application,
            'application.submitted.candidate',
            'blocked@test.local',
            'Test',
            []
        );

        $this->assertNull($notification);
    }
}
