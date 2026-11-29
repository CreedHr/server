<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Recruitment\Interfaces\RecruitmentApplicationRepositoryInterface;
use Modules\Recruitment\Models\PipelineStage;
use Modules\Recruitment\Models\RecruitmentApplication;

class RecruitmentApplicationRepository extends BaseRecruitmentRepository implements RecruitmentApplicationRepositoryInterface
{
    protected function model(): string
    {
        return RecruitmentApplication::class;
    }

    public function getWithRelations(array $filters = [], int $perPage = 15)
    {
        return $this->paginate($filters, $perPage, [
            'candidateProfile',
            'jobPosting',
            'currentStage',
            'pipeline.stages',
            'source',
            'referralEmployee',
            'vendor',
        ]);
    }

    protected function applyFilters(Builder $query, array $filters): void
    {
        parent::applyFilters($query, $filters);

        if (! empty($filters['job_posting_id']) && $filters['job_posting_id'] !== 'all') {
            $query->where('job_posting_id', $filters['job_posting_id']);
        }

        if (! empty($filters['pipeline_id'])) {
            $query->where('pipeline_id', $filters['pipeline_id']);
        }

        if (! empty($filters['current_stage_id'])) {
            $query->where('current_stage_id', $filters['current_stage_id']);
        }

        if (! empty($filters['source_id']) && $filters['source_id'] !== 'all') {
            $query->where('source_id', $filters['source_id']);
        }
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $query->where(function (Builder $q) use ($search) {
            $q->where('application_code', 'ilike', "%{$search}%")
                ->orWhereHas('candidateProfile', function (Builder $profile) use ($search) {
                    $profile->where('first_name', 'ilike', "%{$search}%")
                        ->orWhere('last_name', 'ilike', "%{$search}%")
                        ->orWhere('email', 'ilike', "%{$search}%");
                });
        });
    }

    public function generateCode(): string
    {
        $count = RecruitmentApplication::query()->forTenant()->count() + 1;

        return 'APP-'.companyId().'-'.str_pad((string) $count, 5, '0', STR_PAD_LEFT);
    }

    public function getByStage(int $pipelineId): Collection
    {
        return RecruitmentApplication::query()
            ->forTenant()
            ->where('pipeline_id', $pipelineId)
            ->with(['candidateProfile', 'currentStage', 'jobPosting'])
            ->orderByDesc('updated_at')
            ->get();
    }

    public function getKanbanData(int $pipelineId): array
    {
        $stages = PipelineStage::query()
            ->forTenant()
            ->where('pipeline_id', $pipelineId)
            ->orderBy('sort_order')
            ->get();

        $applications = $this->getByStage($pipelineId);

        return $stages->map(function (PipelineStage $stage) use ($applications) {
            return [
                'stage' => $stage,
                'applications' => $applications->where('current_stage_id', $stage->id)->values(),
            ];
        })->all();
    }

    public function findExisting(int $jobPostingId, int $profileId): ?RecruitmentApplication
    {
        return $this->query()
            ->where('job_posting_id', $jobPostingId)
            ->where('candidate_profile_id', $profileId)
            ->first();
    }
}
