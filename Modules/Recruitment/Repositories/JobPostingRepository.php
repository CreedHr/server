<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\Recruitment\Interfaces\JobPostingRepositoryInterface;
use Modules\Recruitment\Models\JobPosting;
use Modules\Recruitment\Models\JobSkill;

class JobPostingRepository extends BaseRecruitmentRepository implements JobPostingRepositoryInterface
{
    protected function model(): string
    {
        return JobPosting::class;
    }

    public function getWithRelations(array $filters = [], int $perPage = 15)
    {
        return $this->paginate($filters, $perPage, [
            'requisition',
            'jobType',
            'location',
            'department',
            'hiringPipeline.stages',
            'skills',
            'creator',
        ]);
    }

    protected function applyFilters(Builder $query, array $filters): void
    {
        parent::applyFilters($query, $filters);

        if (! empty($filters['is_published'])) {
            $query->where('is_published', filter_var($filters['is_published'], FILTER_VALIDATE_BOOLEAN));
        }

        if (! empty($filters['work_mode']) && $filters['work_mode'] !== 'all') {
            $query->where('work_mode', $filters['work_mode']);
        }

        if (! empty($filters['department_id']) && $filters['department_id'] !== 'all') {
            $query->where('department_id', $filters['department_id']);
        }
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $query->where(function (Builder $q) use ($search) {
            $q->where('title', 'ilike', "%{$search}%")
                ->orWhere('job_code', 'ilike', "%{$search}%")
                ->orWhere('seo_slug', 'ilike', "%{$search}%");
        });
    }

    public function generateCode(): string
    {
        $count = JobPosting::query()->forTenant()->count() + 1;

        return 'JOB-'.companyId().'-'.str_pad((string) $count, 4, '0', STR_PAD_LEFT);
    }

    public function generateSlug(string $title): string
    {
        $base = Str::slug($title);
        $slug = $base;
        $counter = 1;

        while (
            JobPosting::query()
                ->forTenant()
                ->where('seo_slug', $slug)
                ->exists()
        ) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }

    public function syncSkills(JobPosting $posting, array $skills): void
    {
        JobSkill::query()
            ->where('job_posting_id', $posting->id)
            ->delete();

        foreach ($skills as $skill) {
            if (empty($skill['skill_name'])) {
                continue;
            }

            JobSkill::create([
                'company_id' => $posting->company_id,
                'job_posting_id' => $posting->id,
                'skill_name' => $skill['skill_name'],
                'skill_level' => $skill['skill_level'] ?? null,
                'is_required' => $skill['is_required'] ?? true,
                'created_by' => creatorId(),
            ]);
        }
    }

    public function incrementViews(JobPosting $posting): void
    {
        $posting->increment('views_count');
    }

    public function getPublishedForPortal(array $filters = [], int $perPage = 15)
    {
        $query = JobPosting::query()
            ->where('is_published', true)
            ->where('status', 'Published')
            ->where(function (Builder $q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->with(['jobType', 'location', 'department', 'skills']);

        if (! empty($filters['company_id'])) {
            $query->where('company_id', $filters['company_id']);
        }

        if (! empty($filters['search'])) {
            $this->applySearch($query, $filters['search']);
        }

        if (! empty($filters['work_mode']) && $filters['work_mode'] !== 'all') {
            $query->where('work_mode', $filters['work_mode']);
        }

        if (! empty($filters['location_id'])) {
            $query->where('location_id', $filters['location_id']);
        }

        return $query->orderByDesc('publish_date')->paginate($filters['per_page'] ?? $perPage);
    }
}
