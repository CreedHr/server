<?php

namespace Database\Seeders;

use App\Models\Candidate;
use App\Models\JobPosting;
use App\Models\JobRequisition;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Recruitment\Enums\ApplicationStatus;
use Modules\Recruitment\Events\ApplicationSubmitted;
use Modules\Recruitment\Events\ApplicationStageChanged;
use Modules\Recruitment\Events\InterviewScheduled;
use Modules\Recruitment\Events\OfferReleased;
use Modules\Recruitment\Events\RequisitionSubmitted;
use Modules\Recruitment\Models\ApplicationStageHistory;
use Modules\Recruitment\Models\CandidateProfile;
use Modules\Recruitment\Models\HiringPipeline;
use Modules\Recruitment\Models\PipelineStage;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Models\RecruitmentVendor;
use Modules\Recruitment\Repositories\RecruitmentApplicationRepository;
use Modules\Recruitment\Services\HiringPipelineService;

class EnterpriseRecruitmentSeeder extends Seeder
{
    /** @var array<string, string> */
    protected array $legacyStatusMap = [
        'New' => ApplicationStatus::Applied->value,
        'Screening' => ApplicationStatus::Screening->value,
        'Interview' => ApplicationStatus::Interview->value,
        'Offer' => ApplicationStatus::Offer->value,
        'Hired' => ApplicationStatus::Hired->value,
        'Rejected' => ApplicationStatus::Rejected->value,
    ];

    /** @var array<string, string> */
    protected array $stageTypeMap = [
        'New' => 'applied',
        'Screening' => 'screening',
        'Interview' => 'interview',
        'Offer' => 'offer',
        'Hired' => 'hired',
        'Rejected' => 'rejected',
    ];

    public function run(): void
    {
        Event::fake([
            ApplicationSubmitted::class,
            ApplicationStageChanged::class,
            InterviewScheduled::class,
            OfferReleased::class,
            RequisitionSubmitted::class,
        ]);

        $companies = User::query()->where('type', 'company')->get();

        if ($companies->isEmpty()) {
            $this->command->warn('No company users found. Run DefaultCompanyUserSeeder first.');

            return;
        }

        $applicationRepository = app(RecruitmentApplicationRepository::class);
        $pipelineService = app(HiringPipelineService::class);

        foreach ($companies as $company) {
            Auth::login($company);

            $this->backfillCompanyIds($company->id);
            $pipeline = $this->ensureDefaultPipeline($pipelineService, $company->id);
            $this->enhanceJobPostings($company->id, $pipeline);
            $this->seedVendors($company->id);
            $this->syncCandidatesToApplications($company->id, $pipeline, $applicationRepository);

            $this->command->info("Enterprise ATS data synced for: {$company->name}");
        }

        Auth::logout();

        $this->command->info('EnterpriseRecruitment seeder completed successfully!');
    }

    protected function backfillCompanyIds(int $companyId): void
    {
        JobRequisition::query()
            ->where('created_by', $companyId)
            ->whereNull('company_id')
            ->update(['company_id' => $companyId]);

        JobPosting::query()
            ->where('created_by', $companyId)
            ->whereNull('company_id')
            ->update(['company_id' => $companyId]);

        Candidate::query()
            ->where('created_by', $companyId)
            ->whereNull('company_id')
            ->update(['company_id' => $companyId]);
    }

    protected function ensureDefaultPipeline(HiringPipelineService $service, int $companyId): HiringPipeline
    {
        $existing = HiringPipeline::query()
            ->where('company_id', $companyId)
            ->where('is_default', true)
            ->first();

        if ($existing) {
            return $existing->load('stages');
        }

        return $service->createDefaultForCompany('Default Hiring Pipeline');
    }

    protected function enhanceJobPostings(int $companyId, HiringPipeline $pipeline): void
    {
        JobPosting::query()
            ->where('created_by', $companyId)
            ->each(function (JobPosting $job) use ($pipeline) {
                $updates = [];

                if (! $job->hiring_pipeline_id) {
                    $updates['hiring_pipeline_id'] = $pipeline->id;
                }

                if (! $job->seo_slug) {
                    $updates['seo_slug'] = Str::slug($job->title).'-'.$job->id;
                }

                if (! $job->work_mode) {
                    $updates['work_mode'] = 'onsite';
                }

                if (! $job->openings_count) {
                    $updates['openings_count'] = 1;
                }

                if (! empty($updates)) {
                    $job->update($updates);
                }
            });
    }

    protected function seedVendors(int $companyId): void
    {
        $vendors = [
            ['name' => 'TalentBridge Agency', 'code' => 'TB-001', 'contact_person' => 'Sarah Miller', 'email' => 'contact@talentbridge.demo', 'commission_rate' => 12.5],
            ['name' => 'HireSmart Partners', 'code' => 'HS-001', 'contact_person' => 'David Chen', 'email' => 'ops@hiresmart.demo', 'commission_rate' => 10],
        ];

        foreach ($vendors as $vendor) {
            RecruitmentVendor::query()->firstOrCreate(
                ['company_id' => $companyId, 'code' => $vendor['code']],
                array_merge($vendor, [
                    'company_id' => $companyId,
                    'phone' => '+91-9000000000',
                    'status' => 'active',
                    'created_by' => $companyId,
                ])
            );
        }
    }

    protected function syncCandidatesToApplications(
        int $companyId,
        HiringPipeline $pipeline,
        RecruitmentApplicationRepository $applicationRepository
    ): void {
        $stagesByType = $pipeline->stages->keyBy(fn (PipelineStage $s) => $s->stage_type?->value ?? $s->stage_type);

        Candidate::query()
            ->where('created_by', $companyId)
            ->with('job')
            ->each(function (Candidate $candidate) use ($companyId, $pipeline, $stagesByType, $applicationRepository) {
                $profile = CandidateProfile::query()->firstOrCreate(
                    ['company_id' => $companyId, 'email' => $candidate->email],
                    [
                        'first_name' => $candidate->first_name,
                        'last_name' => $candidate->last_name,
                        'phone' => $candidate->phone,
                        'current_company' => $candidate->current_company,
                        'current_position' => $candidate->current_position,
                        'experience_years' => $candidate->experience_years,
                        'current_salary' => $candidate->current_salary,
                        'expected_salary' => $candidate->expected_salary,
                        'notice_period' => $candidate->notice_period,
                        'portfolio_url' => $candidate->portfolio_url,
                        'linkedin_url' => $candidate->linkedin_url,
                        'skills' => $candidate->skills,
                        'education' => $candidate->education,
                        'resume_path' => $candidate->resume_path,
                        'created_by' => $companyId,
                    ]
                );

                if (! $candidate->candidate_profile_id) {
                    $candidate->update(['candidate_profile_id' => $profile->id]);
                }

                $jobPostingId = $candidate->job_id;
                if (! $jobPostingId) {
                    return;
                }

                $application = RecruitmentApplication::query()->firstOrCreate(
                    [
                        'company_id' => $companyId,
                        'job_posting_id' => $jobPostingId,
                        'candidate_profile_id' => $profile->id,
                    ],
                    [
                        'candidate_id' => $candidate->id,
                        'pipeline_id' => $pipeline->id,
                        'source_id' => $candidate->source_id,
                        'referral_employee_id' => $candidate->referral_employee_id,
                        'application_code' => $applicationRepository->generateCode(),
                        'status' => $this->legacyStatusMap[$candidate->status] ?? ApplicationStatus::Applied->value,
                        'applied_at' => $candidate->application_date ?? now()->toDateString(),
                        'resume_path' => $candidate->resume_path,
                        'created_by' => $companyId,
                    ]
                );

                $stageType = $this->stageTypeMap[$candidate->status] ?? 'applied';
                $stage = $stagesByType->get($stageType) ?? $stagesByType->first();

                if ($stage && $application->current_stage_id !== $stage->id) {
                    $application->update([
                        'current_stage_id' => $stage->id,
                        'hired_at' => $candidate->status === 'Hired' ? now() : null,
                        'rejected_at' => $candidate->status === 'Rejected' ? now() : null,
                    ]);
                }

                if (! ApplicationStageHistory::query()->where('application_id', $application->id)->exists()) {
                    ApplicationStageHistory::create([
                        'company_id' => $companyId,
                        'application_id' => $application->id,
                        'to_stage_id' => $stage?->id,
                        'to_status' => $application->status,
                        'moved_by' => $companyId,
                        'moved_at' => now(),
                        'created_by' => $companyId,
                    ]);
                }
            });
    }
}
