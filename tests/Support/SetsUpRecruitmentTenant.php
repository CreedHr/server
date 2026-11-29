<?php

namespace Tests\Support;

use App\Models\User;
use Database\Seeders\RecruitmentPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\Recruitment\Jobs\SendRecruitmentNotificationJob;
use Spatie\Permission\Models\Permission;

trait SetsUpRecruitmentTenant
{
    use DatabaseTransactions;

    protected function seedRecruitmentPermissions(): void
    {
        $this->seed(RecruitmentPermissionSeeder::class);
    }

    protected function createCompanyUser(array $attributes = []): User
    {
        $this->seedRecruitmentPermissions();

        $company = User::factory()->create(array_merge([
            'type' => 'company',
            'plan_id' => null,
        ], $attributes));

        $company->givePermissionTo(Permission::pluck('name')->filter(
            fn ($name) => str_starts_with($name, 'recruitment.') || $name === 'access-recruitment-module'
        )->all());

        return $company;
    }

    protected function fakeRecruitmentNotificationQueue(): void
    {
        Queue::fake([SendRecruitmentNotificationJob::class]);
    }

    protected function firstOrCreateJobCategoryId(int $companyId): int
    {
        $category = \App\Models\JobCategory::query()->first();

        if ($category) {
            return $category->id;
        }

        return \App\Models\JobCategory::query()->create([
            'name' => 'Engineering',
            'status' => 'active',
            'created_by' => $companyId,
        ])->id;
    }

    protected function firstOrCreateJobTypeId(int $companyId): int
    {
        $type = \App\Models\JobType::query()->first();

        if ($type) {
            return $type->id;
        }

        return \App\Models\JobType::query()->create([
            'name' => 'Full Time',
            'status' => 'active',
            'created_by' => $companyId,
        ])->id;
    }

    protected function firstOrCreateJobLocationId(int $companyId): int
    {
        $location = \App\Models\JobLocation::query()->first();

        if ($location) {
            return $location->id;
        }

        return \App\Models\JobLocation::query()->create([
            'name' => 'Remote',
            'status' => 'active',
            'created_by' => $companyId,
        ])->id;
    }
}
