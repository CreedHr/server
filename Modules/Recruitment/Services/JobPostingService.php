<?php

namespace Modules\Recruitment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Recruitment\Enums\JobPostingStatus;
use Modules\Recruitment\Enums\RequisitionStatus;
use Modules\Recruitment\Helpers\RecruitmentActivityLogger;
use Modules\Recruitment\Interfaces\HiringPipelineRepositoryInterface;
use Modules\Recruitment\Interfaces\JobPostingRepositoryInterface;
use Modules\Recruitment\Models\JobPosting;
use Modules\Recruitment\Models\JobRequisition;

class JobPostingService
{
    public function __construct(
        protected JobPostingRepositoryInterface $postings,
        protected HiringPipelineRepositoryInterface $pipelines
    ) {}

    public function create(array $data): JobPosting
    {
        return DB::transaction(function () use ($data) {
            if (empty($data['job_code'])) {
                $data['job_code'] = $this->postings->generateCode();
            }

            if (empty($data['seo_slug']) && ! empty($data['title'])) {
                $data['seo_slug'] = $this->postings->generateSlug($data['title']);
            }

            if (empty($data['hiring_pipeline_id'])) {
                $defaultPipeline = $this->pipelines->getDefaultPipeline();
                $data['hiring_pipeline_id'] = $defaultPipeline?->id;
            }

            $skills = $data['skills'] ?? [];
            unset($data['skills']);

            $posting = $this->postings->create(array_merge($data, [
                'status' => JobPostingStatus::Draft->value,
            ]));

            if ($skills) {
                $this->postings->syncSkills($posting, $skills);
            }

            RecruitmentActivityLogger::log($posting, 'job.created', 'Job posting created');

            return $posting->fresh(['skills', 'hiringPipeline.stages']);
        });
    }

    public function createFromRequisition(JobRequisition $requisition, array $overrides = []): JobPosting
    {
        if (($requisition->status?->value ?? $requisition->status) !== RequisitionStatus::Approved->value) {
            throw ValidationException::withMessages([
                'requisition' => __('Job can only be created from an approved requisition.'),
            ]);
        }

        $data = array_merge([
            'requisition_id' => $requisition->id,
            'title' => $requisition->title,
            'department_id' => $requisition->department_id,
            'description' => $requisition->description,
            'requirements' => $requisition->skills_required,
            'openings_count' => $requisition->positions_count,
            'min_salary' => $requisition->budget_min,
            'max_salary' => $requisition->budget_max,
        ], $overrides);

        return $this->create($data);
    }

    public function update(JobPosting $posting, array $data): JobPosting
    {
        return DB::transaction(function () use ($posting, $data) {
            $skills = $data['skills'] ?? null;
            unset($data['skills']);

            if (! empty($data['title']) && empty($data['seo_slug'])) {
                $data['seo_slug'] = $this->postings->generateSlug($data['title']);
            }

            $updated = $this->postings->update($posting, $data);

            if (is_array($skills)) {
                $this->postings->syncSkills($updated, $skills);
            }

            RecruitmentActivityLogger::audit($updated, 'updated', null, $data);

            return $updated->fresh(['skills', 'hiringPipeline.stages']);
        });
    }

    public function publish(JobPosting $posting): JobPosting
    {
        $posting->update([
            'is_published' => true,
            'status' => JobPostingStatus::Published->value,
            'publish_date' => now(),
        ]);

        RecruitmentActivityLogger::log($posting, 'job.published', 'Job published to career portal');

        return $posting->fresh();
    }

    public function unpublish(JobPosting $posting): JobPosting
    {
        $posting->update([
            'is_published' => false,
            'status' => JobPostingStatus::Unpublished->value,
        ]);

        RecruitmentActivityLogger::log($posting, 'job.unpublished', 'Job unpublished');

        return $posting->fresh();
    }

    public function close(JobPosting $posting): JobPosting
    {
        $posting->update([
            'is_published' => false,
            'status' => JobPostingStatus::Closed->value,
        ]);

        RecruitmentActivityLogger::log($posting, 'job.closed', 'Job posting closed');

        return $posting->fresh();
    }
}
