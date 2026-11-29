<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Modules\Recruitment\Interfaces\CampusDriveRepositoryInterface;
use Modules\Recruitment\Models\CampusDrive;
use Modules\Recruitment\Models\PipelineStage;
use Modules\Recruitment\Models\RecruitmentApplication;

class CampusDriveRepository extends BaseRecruitmentRepository implements CampusDriveRepositoryInterface
{
    protected function model(): string
    {
        return CampusDrive::class;
    }

    public function getWithRelations(array $filters = [], int $perPage = 15)
    {
        return $this->paginate($filters, $perPage, [
            'college',
            'pipeline',
            'creator',
        ])->withQueryString();
    }

    protected function applyFilters(Builder $query, array $filters): void
    {
        parent::applyFilters($query, $filters);

        foreach (['country', 'state', 'zone', 'city', 'campus_type', 'hiring_type'] as $field) {
            if (! empty($filters[$field]) && $filters[$field] !== 'all') {
                $query->where($field, $filters[$field]);
            }
        }

        if (! empty($filters['college_id']) && $filters['college_id'] !== 'all') {
            $query->where('college_id', $filters['college_id']);
        }

        $query->withCount('applications');
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $query->where(function (Builder $q) use ($search) {
            $q->where('title', 'ilike', "%{$search}%")
                ->orWhere('drive_code', 'ilike', "%{$search}%")
                ->orWhere('coordinator_name', 'ilike', "%{$search}%");
        });
    }

    public function generateCode(): string
    {
        $count = CampusDrive::query()->forTenant()->count() + 1;

        return 'DRV-'.companyId().'-'.str_pad((string) $count, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Build the kanban columns (stage => applications) for a single drive.
     */
    public function kanbanForDrive(CampusDrive $drive): array
    {
        $stages = PipelineStage::query()
            ->where('pipeline_id', $drive->pipeline_id)
            ->orderBy('sort_order')
            ->get();

        $applications = RecruitmentApplication::query()
            ->where('campus_drive_id', $drive->id)
            ->with(['candidateProfile', 'currentStage'])
            ->orderByDesc('updated_at')
            ->get();

        return $stages->map(fn (PipelineStage $stage) => [
            'stage' => $stage,
            'applications' => $applications->where('current_stage_id', $stage->id)->values(),
        ])->all();
    }
}
