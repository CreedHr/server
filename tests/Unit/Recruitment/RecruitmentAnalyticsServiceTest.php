<?php

namespace Tests\Unit\Recruitment;

use Modules\Recruitment\Enums\ApplicationStatus;
use Modules\Recruitment\Models\CandidateProfile;
use Modules\Recruitment\Models\JobPosting;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Services\RecruitmentAnalyticsService;
use Tests\Support\SetsUpRecruitmentTenant;
use Tests\TestCase;

class RecruitmentAnalyticsServiceTest extends TestCase
{
    use SetsUpRecruitmentTenant;

    protected function createMinimalApplication(int $companyId, array $overrides = []): RecruitmentApplication
    {
        $requisition = \Modules\Recruitment\Models\JobRequisition::query()->create(array_merge([
            'company_id' => $companyId,
            'requisition_code' => 'REQ-'.fake()->unique()->numerify('######'),
            'title' => 'Test Requisition',
            'job_category_id' => $this->firstOrCreateJobCategoryId($companyId),
            'positions_count' => 1,
            'status' => 'Approved',
            'created_by' => $companyId,
        ], $overrides['requisition'] ?? []));

        $job = JobPosting::query()->create(array_merge([
            'company_id' => $companyId,
            'requisition_id' => $requisition->id,
            'job_code' => 'JOB-'.fake()->unique()->numerify('######'),
            'title' => 'Test Job',
            'job_type_id' => $this->firstOrCreateJobTypeId($companyId),
            'location_id' => $this->firstOrCreateJobLocationId($companyId),
            'status' => 'Published',
            'is_published' => true,
            'created_by' => $companyId,
        ], $overrides['job'] ?? []));

        $profile = CandidateProfile::query()->create(array_merge([
            'company_id' => $companyId,
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => fake()->unique()->safeEmail(),
            'created_by' => $companyId,
        ], $overrides['profile'] ?? []));

        return RecruitmentApplication::query()->create(array_merge([
            'company_id' => $companyId,
            'job_posting_id' => $job->id,
            'candidate_profile_id' => $profile->id,
            'application_code' => 'APP-'.fake()->unique()->numerify('######'),
            'status' => ApplicationStatus::Applied->value,
            'applied_at' => now()->toDateString(),
            'created_by' => $companyId,
        ], $overrides['application'] ?? []));
    }

    public function test_dashboard_summary_counts_pipeline_and_hires(): void
    {
        $company = $this->createCompanyUser();
        $this->actingAs($company);

        $this->createMinimalApplication($company->id);

        $this->createMinimalApplication($company->id, [
            'application' => [
                'status' => ApplicationStatus::Hired->value,
                'applied_at' => now()->subDays(10)->toDateString(),
                'hired_at' => now(),
            ],
        ]);

        $summary = app(RecruitmentAnalyticsService::class)->getDashboardSummary($company->id);

        $this->assertSame(1, $summary['candidates_in_pipeline']);
        $this->assertSame(1, $summary['hires_this_month']);
    }

    public function test_average_time_to_hire_is_calculated_in_days(): void
    {
        $company = $this->createCompanyUser();
        $this->actingAs($company);

        $this->createMinimalApplication($company->id, [
            'application' => [
                'status' => ApplicationStatus::Hired->value,
                'applied_at' => now()->subDays(20)->toDateString(),
                'hired_at' => now()->subDays(5)->startOfDay(),
            ],
        ]);

        $avg = app(RecruitmentAnalyticsService::class)->getAverageTimeToHire($company->id);

        $this->assertEqualsWithDelta(15.0, $avg, 0.5);
    }
}
