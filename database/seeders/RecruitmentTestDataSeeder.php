<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Candidate;
use App\Models\Department;
use App\Models\JobCategory;
use App\Models\JobPosting;
use App\Models\JobRequisition;
use App\Models\User;
use Database\Seeders\Concerns\GeneratesRecruitmentCodes;
use Illuminate\Database\Seeder;
use Modules\Recruitment\Models\HiringPipeline;
use Modules\Recruitment\Models\RecruitmentApplication;

/**
 * Seeds end-to-end recruitment demo data for manual QA (non-demo installs).
 *
 * Run: php artisan db:seed --class=RecruitmentTestDataSeeder
 */
class RecruitmentTestDataSeeder extends Seeder
{
    use GeneratesRecruitmentCodes;

    public function run(): void
    {
        $company = User::query()->where('type', 'company')->first();

        if (! $company) {
            $this->command->error('No company account found. Run DefaultCompanySeeder first.');

            return;
        }

        $this->command->info("Seeding recruitment test data for company: {$company->name} (ID {$company->id})");

        $this->normalizeLegacyRecruitmentCodes($company->id);
        $this->command->info('Normalized legacy REQ/JOB codes to REQ-{companyId}-* format.');

        // Org structure required by requisitions
        if (Branch::query()->where('created_by', $company->id)->doesntExist()) {
            $this->call(BranchSeeder::class);
        }

        if (Department::query()->where('created_by', $company->id)->doesntExist()) {
            $this->call(DepartmentSeeder::class);
        }

        $this->call([
            RecruitmentPermissionSeeder::class,
            JobCategorySeeder::class,
            JobRequisitionSeeder::class,
            JobTypeSeeder::class,
            JobLocationSeeder::class,
            JobPostingSeeder::class,
            CandidateSourceSeeder::class,
            CandidateSeeder::class,
            InterviewTypeSeeder::class,
            InterviewRoundSeeder::class,
            InterviewSeeder::class,
            InterviewFeedbackSeeder::class,
            CandidateAssessmentSeeder::class,
            OfferTemplateSeeder::class,
            OfferSeeder::class,
            OnboardingChecklistSeeder::class,
            ChecklistItemSeeder::class,
            CandidateOnboardingSeeder::class,
            EnterpriseRecruitmentSeeder::class,
            CampusHiringSeeder::class,
        ]);

        $this->printSummary($company->id);
    }

    protected function printSummary(int $companyId): void
    {
        $counts = [
            'Job categories' => JobCategory::where('created_by', $companyId)->count(),
            'Job requisitions' => JobRequisition::where('created_by', $companyId)->count(),
            'Job postings' => JobPosting::where('created_by', $companyId)->count(),
            'Candidates (legacy)' => Candidate::where('created_by', $companyId)->count(),
            'Hiring pipelines' => HiringPipeline::where('company_id', $companyId)->count(),
            'Applications (ATS)' => RecruitmentApplication::where('company_id', $companyId)->count(),
        ];

        $this->command->newLine();
        $this->command->info('Recruitment test data summary:');
        foreach ($counts as $label => $count) {
            $this->command->line("  • {$label}: {$count}");
        }

        $published = JobPosting::query()
            ->where('created_by', $companyId)
            ->where('is_published', true)
            ->count();

        $this->command->newLine();
        $this->command->info("Published job postings (careers portal): {$published}");
        $this->command->info('Login as company@example.com / password (or hr@example.com) to test.');
        $this->command->info('See docs/CAREERCREEDHRMS-RECRUITMENT-TESTING-GUIDE.md for the full hiring flow.');
    }
}
