<?php

namespace Tests\Feature\Recruitment;

use Illuminate\Support\Facades\Event;
use Modules\Recruitment\Events\ApplicationSubmitted;
use Modules\Recruitment\Repositories\RecruitmentApplicationRepository;
use Tests\Support\SetsUpRecruitmentTenant;
use Tests\TestCase;

class RecruitmentNotificationTest extends TestCase
{
    use SetsUpRecruitmentTenant;

    public function test_application_submitted_event_is_dispatchable(): void
    {
        Event::fake([ApplicationSubmitted::class]);

        event(new ApplicationSubmitted(new \Modules\Recruitment\Models\RecruitmentApplication([
            'company_id' => 1,
            'application_code' => 'APP-001',
        ])));

        Event::assertDispatched(ApplicationSubmitted::class);
    }

    public function test_notification_service_queues_pending_record(): void
    {
        $company = $this->createCompanyUser();
        $this->actingAs($company);
        $this->fakeRecruitmentNotificationQueue();

        $application = new \Modules\Recruitment\Models\RecruitmentApplication([
            'company_id' => $company->id,
            'application_code' => 'APP-QUEUE-001',
        ]);
        $application->id = 999;

        $notification = app(\Modules\Recruitment\Services\RecruitmentNotificationService::class)->queue(
            $application,
            'application.submitted.candidate',
            'candidate@gmail.com',
            'Jane Doe',
            ['job_title' => 'Engineer', 'application_code' => 'APP-QUEUE-001']
        );

        $this->assertNotNull($notification);
        $this->assertDatabaseHas('recruitment_notifications', [
            'event' => 'application.submitted.candidate',
            'recipient' => 'candidate@gmail.com',
            'status' => 'pending',
            'company_id' => $company->id,
        ]);
    }

    public function test_application_repository_generates_unique_code_format(): void
    {
        $company = $this->createCompanyUser();
        $this->actingAs($company);

        $repository = app(RecruitmentApplicationRepository::class);
        $code = $repository->generateCode();

        $this->assertStringStartsWith('APP-', $code);
        $this->assertGreaterThan(8, strlen($code));
    }

    public function test_skips_undeliverable_test_domain_emails(): void
    {
        $application = new \Modules\Recruitment\Models\RecruitmentApplication([
            'company_id' => 1,
        ]);
        $application->id = 1000;

        $notification = app(\Modules\Recruitment\Services\RecruitmentNotificationService::class)->queue(
            $application,
            'application.submitted.candidate',
            'user@test.local',
            'Test User',
            []
        );

        $this->assertNull($notification);
    }
}
