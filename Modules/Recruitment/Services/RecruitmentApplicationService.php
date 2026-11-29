<?php

namespace Modules\Recruitment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Recruitment\Enums\ApplicationStatus;
use Modules\Recruitment\Events\ApplicationRejected;
use Modules\Recruitment\Events\ApplicationStageChanged;
use Modules\Recruitment\Events\ApplicationSubmitted;
use Modules\Recruitment\Helpers\RecruitmentActivityLogger;
use Modules\Recruitment\Interfaces\HiringPipelineRepositoryInterface;
use Modules\Recruitment\Interfaces\RecruitmentApplicationRepositoryInterface;
use Modules\Recruitment\Models\ApplicationStageHistory;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Models\CandidateProfile;
use Modules\Recruitment\Models\JobPosting;
use Modules\Recruitment\Models\PipelineStage;
use Modules\Recruitment\Models\RecruitmentApplication;

class RecruitmentApplicationService
{
    public function __construct(
        protected RecruitmentApplicationRepositoryInterface $applications,
        protected HiringPipelineRepositoryInterface $pipelines,
        protected CandidateProfileService $profileService
    ) {}

    public function apply(JobPosting $job, array $data, ?CandidateProfile $profile = null): RecruitmentApplication
    {
        return DB::transaction(function () use ($job, $data, $profile) {
            $profile = $profile ?? $this->profileService->create($data);

            $existing = $this->applications->findExisting($job->id, $profile->id);
            if ($existing) {
                throw ValidationException::withMessages([
                    'application' => __('You have already applied for this job.'),
                ]);
            }

            $pipeline = $this->pipelines->getWithStages($job->hiring_pipeline_id);
            $firstStage = $pipeline?->stages()->orderBy('sort_order')->first();

            $application = $this->applications->create([
                'job_posting_id' => $job->id,
                'candidate_profile_id' => $profile->id,
                'pipeline_id' => $pipeline?->id,
                'current_stage_id' => $firstStage?->id,
                'source_id' => $data['source_id'] ?? null,
                'referral_employee_id' => $data['referral_employee_id'] ?? null,
                'vendor_id' => $data['vendor_id'] ?? null,
                'application_code' => $this->applications->generateCode(),
                'status' => ApplicationStatus::Applied->value,
                'applied_at' => $data['applied_at'] ?? now()->toDateString(),
                'cover_letter' => $data['cover_letter'] ?? null,
                'resume_path' => $data['resume_path'] ?? $profile->resume_path,
            ]);

            $legacyCandidate = $this->syncLegacyCandidate($job, $profile, $data, $application);

            if ($legacyCandidate) {
                $application->update(['candidate_id' => $legacyCandidate->id]);
            }

            $this->recordStageHistory($application, null, $firstStage, null, ApplicationStatus::Applied->value);

            RecruitmentActivityLogger::log($application, 'application.created', 'New application submitted');

            ApplicationSubmitted::dispatch($application->fresh(['candidateProfile', 'jobPosting']));

            return $application->fresh(['candidateProfile', 'jobPosting', 'currentStage']);
        });
    }

    public function moveToStage(
        RecruitmentApplication $application,
        PipelineStage $stage,
        ?string $notes = null,
        ?float $stageScore = null
    ): RecruitmentApplication {
        return DB::transaction(function () use ($application, $stage, $notes, $stageScore) {
            $fromStage = $application->currentStage;
            $fromStatus = $application->status instanceof \BackedEnum
                ? $application->status->value
                : $application->status;

            $newStatus = $this->resolveStatusFromStage($stage);

            $application->update([
                'current_stage_id' => $stage->id,
                'status' => $newStatus,
                'rejected_at' => $newStatus === ApplicationStatus::Rejected->value ? now() : null,
                'hired_at' => $newStatus === ApplicationStatus::Hired->value ? now() : null,
            ]);

            $this->recordStageHistory($application, $fromStage, $stage, $fromStatus, $newStatus, $notes, $stageScore);

            if ($application->candidate_id) {
                Candidate::where('id', $application->candidate_id)->update(['status' => $this->mapLegacyStatus($newStatus)]);
            }

            RecruitmentActivityLogger::log($application, 'application.stage_moved', "Moved to {$stage->name}", [
                'from_stage_id' => $fromStage?->id,
                'to_stage_id' => $stage->id,
            ]);

            $fresh = $application->fresh(['currentStage', 'candidateProfile', 'jobPosting', 'pipeline']);

            if (($stage->stage_type?->value ?? $stage->stage_type) !== 'rejected') {
                ApplicationStageChanged::dispatch($fresh, $fromStage, $stage);
            }

            return $fresh;
        });
    }

    public function reject(RecruitmentApplication $application, string $reason): RecruitmentApplication
    {
        $rejectedStage = PipelineStage::query()
            ->where('pipeline_id', $application->pipeline_id)
            ->where('stage_type', 'rejected')
            ->first();

        if ($rejectedStage) {
            $updated = $this->moveToStage($application, $rejectedStage, $reason);
            ApplicationRejected::dispatch($updated, $reason);

            return $updated;
        }

        $application->update([
            'status' => ApplicationStatus::Rejected->value,
            'rejection_reason' => $reason,
            'rejected_at' => now(),
        ]);

        RecruitmentActivityLogger::log($application, 'application.rejected', $reason);

        $fresh = $application->fresh(['candidateProfile', 'jobPosting']);
        ApplicationRejected::dispatch($fresh, $reason);

        return $fresh;
    }

    protected function recordStageHistory(
        RecruitmentApplication $application,
        ?PipelineStage $fromStage,
        ?PipelineStage $toStage,
        ?string $fromStatus,
        string $toStatus,
        ?string $notes = null,
        ?float $stageScore = null
    ): ApplicationStageHistory {
        return ApplicationStageHistory::create([
            'company_id' => $application->company_id,
            'application_id' => $application->id,
            'from_stage_id' => $fromStage?->id,
            'to_stage_id' => $toStage?->id,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'notes' => $notes,
            'stage_score' => $stageScore,
            'moved_by' => creatorId(),
            'moved_at' => now(),
            'created_by' => creatorId(),
        ]);
    }

    protected function resolveStatusFromStage(PipelineStage $stage): string
    {
        $type = $stage->stage_type?->value ?? $stage->stage_type;

        return match ($type) {
            'rejected' => ApplicationStatus::Rejected->value,
            'hired' => ApplicationStatus::Hired->value,
            'offer' => ApplicationStatus::Offer->value,
            'interview' => ApplicationStatus::Interview->value,
            'screening' => ApplicationStatus::Screening->value,
            default => $this->resolveCustomStageStatus($stage),
        };
    }

    /**
     * Map non-standard (custom) campus stages to the closest funnel status so
     * analytics and downstream logic stay accurate.
     */
    protected function resolveCustomStageStatus(PipelineStage $stage): string
    {
        $name = strtolower((string) $stage->name);

        return match (true) {
            str_contains($name, 'select') => ApplicationStatus::Interview->value,
            str_contains($name, 'offer') => ApplicationStatus::Offer->value,
            str_contains($name, 'join') => ApplicationStatus::Offer->value,
            default => ApplicationStatus::Applied->value,
        };
    }

    protected function mapLegacyStatus(string $status): string
    {
        return match ($status) {
            ApplicationStatus::Screening->value => 'Screening',
            ApplicationStatus::Interview->value => 'Interview',
            ApplicationStatus::Offer->value => 'Offer',
            ApplicationStatus::Hired->value => 'Hired',
            ApplicationStatus::Rejected->value => 'Rejected',
            default => 'New',
        };
    }

    protected function syncLegacyCandidate(
        JobPosting $job,
        CandidateProfile $profile,
        array $data,
        RecruitmentApplication $application
    ): ?Candidate {
        return Candidate::create([
            'company_id' => $application->company_id,
            'job_id' => $job->id,
            'candidate_profile_id' => $profile->id,
            'source_id' => $data['source_id'] ?? 1,
            'first_name' => $profile->first_name,
            'last_name' => $profile->last_name,
            'email' => $profile->email,
            'phone' => $profile->phone,
            'current_company' => $profile->current_company,
            'current_position' => $profile->current_position,
            'experience_years' => $profile->experience_years,
            'current_salary' => $profile->current_salary,
            'expected_salary' => $profile->expected_salary,
            'notice_period' => $profile->notice_period,
            'resume_path' => $application->resume_path,
            'skills' => $profile->skills,
            'education' => is_array($profile->education) ? json_encode($profile->education) : $profile->education,
            'portfolio_url' => $profile->portfolio_url,
            'linkedin_url' => $profile->linkedin_url,
            'referral_employee_id' => $data['referral_employee_id'] ?? null,
            'status' => 'New',
            'application_date' => $application->applied_at,
            'created_by' => creatorId(),
        ]);
    }
}
