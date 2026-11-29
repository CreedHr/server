<?php

namespace Modules\Recruitment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Recruitment\Helpers\RecruitmentActivityLogger;
use Modules\Recruitment\Interfaces\HiringPipelineRepositoryInterface;
use Modules\Recruitment\Models\HiringPipeline;
use Modules\Recruitment\Models\PipelineStage;

class HiringPipelineService
{
    /** @var array<int, array<string, mixed>> */
    public const DEFAULT_STAGES = [
        ['name' => 'Applied', 'stage_type' => 'applied', 'sort_order' => 1, 'color' => '#6366f1'],
        ['name' => 'HR Screening', 'stage_type' => 'screening', 'sort_order' => 2, 'color' => '#8b5cf6'],
        ['name' => 'Technical Round 1', 'stage_type' => 'interview', 'sort_order' => 3, 'color' => '#0ea5e9', 'is_mandatory' => true],
        ['name' => 'Technical Round 2', 'stage_type' => 'interview', 'sort_order' => 4, 'color' => '#06b6d4'],
        ['name' => 'Assignment', 'stage_type' => 'assessment', 'sort_order' => 5, 'color' => '#14b8a6'],
        ['name' => 'Manager Round', 'stage_type' => 'interview', 'sort_order' => 6, 'color' => '#22c55e'],
        ['name' => 'HR Round', 'stage_type' => 'interview', 'sort_order' => 7, 'color' => '#eab308'],
        ['name' => 'Offer Released', 'stage_type' => 'offer', 'sort_order' => 8, 'color' => '#f97316'],
        ['name' => 'Hired', 'stage_type' => 'hired', 'sort_order' => 9, 'color' => '#10b981', 'is_terminal' => true],
        ['name' => 'Rejected', 'stage_type' => 'rejected', 'sort_order' => 10, 'color' => '#ef4444', 'is_terminal' => true],
    ];

    public function __construct(
        protected HiringPipelineRepositoryInterface $pipelines
    ) {}

    public function create(array $data, bool $withDefaultStages = false): HiringPipeline
    {
        return DB::transaction(function () use ($data, $withDefaultStages) {
            if (! empty($data['is_default'])) {
                HiringPipeline::query()->forTenant()->update(['is_default' => false]);
            }

            $pipeline = $this->pipelines->create($data);

            if ($withDefaultStages) {
                $this->seedDefaultStages($pipeline);
            }

            RecruitmentActivityLogger::log($pipeline, 'pipeline.created', 'Hiring pipeline created');

            return $pipeline->fresh('stages');
        });
    }

    public function createDefaultForCompany(?string $name = null): HiringPipeline
    {
        $existing = $this->pipelines->getDefaultPipeline();
        if ($existing) {
            return $existing;
        }

        return $this->create([
            'name' => $name ?? 'Default Hiring Pipeline',
            'description' => 'Standard enterprise hiring workflow',
            'is_default' => true,
            'is_active' => true,
        ], true);
    }

    public function seedDefaultStages(HiringPipeline $pipeline): void
    {
        foreach (self::DEFAULT_STAGES as $stageData) {
            PipelineStage::create(array_merge($stageData, [
                'company_id' => $pipeline->company_id,
                'pipeline_id' => $pipeline->id,
                'slug' => Str::slug($stageData['name']),
                'is_mandatory' => $stageData['is_mandatory'] ?? false,
                'is_terminal' => $stageData['is_terminal'] ?? false,
                'created_by' => creatorId(),
            ]));
        }
    }

    public function reorderStages(HiringPipeline $pipeline, array $orderedStageIds): HiringPipeline
    {
        DB::transaction(function () use ($pipeline, $orderedStageIds) {
            foreach ($orderedStageIds as $index => $stageId) {
                PipelineStage::query()
                    ->where('pipeline_id', $pipeline->id)
                    ->where('id', $stageId)
                    ->update(['sort_order' => $index + 1]);
            }
        });

        RecruitmentActivityLogger::log($pipeline, 'pipeline.reordered', 'Pipeline stages reordered');

        return $pipeline->fresh('stages');
    }

    public function addStage(HiringPipeline $pipeline, array $data): PipelineStage
    {
        $maxOrder = $pipeline->stages()->max('sort_order') ?? 0;

        $stage = PipelineStage::create(array_merge($data, [
            'company_id' => $pipeline->company_id,
            'pipeline_id' => $pipeline->id,
            'slug' => $data['slug'] ?? Str::slug($data['name']),
            'sort_order' => $data['sort_order'] ?? ($maxOrder + 1),
            'created_by' => creatorId(),
        ]));

        RecruitmentActivityLogger::log($pipeline, 'pipeline.stage_added', "Stage {$stage->name} added");

        return $stage;
    }

    public function updateStage(PipelineStage $stage, array $data): PipelineStage
    {
        $stage->update($data);

        return $stage->fresh();
    }

    public function deleteStage(PipelineStage $stage): bool
    {
        if ($stage->applicationsAtStage()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stage' => __('Cannot delete stage with active applications.'),
            ]);
        }

        return (bool) $stage->delete();
    }
}
