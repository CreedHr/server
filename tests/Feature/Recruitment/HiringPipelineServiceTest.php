<?php

namespace Tests\Feature\Recruitment;

use Modules\Recruitment\Services\HiringPipelineService;
use Tests\Support\SetsUpRecruitmentTenant;
use Tests\TestCase;

class HiringPipelineServiceTest extends TestCase
{
    use SetsUpRecruitmentTenant;

    public function test_default_pipeline_seeds_ten_stages(): void
    {
        $company = $this->createCompanyUser();
        $this->actingAs($company);

        $pipeline = app(HiringPipelineService::class)->createDefaultForCompany();

        $this->assertTrue($pipeline->is_default);
        $this->assertCount(10, $pipeline->stages);
    }

    public function test_create_default_is_idempotent_for_company(): void
    {
        $company = $this->createCompanyUser();
        $this->actingAs($company);

        $service = app(HiringPipelineService::class);
        $first = $service->createDefaultForCompany();
        $second = $service->createDefaultForCompany();

        $this->assertSame($first->id, $second->id);
    }
}
