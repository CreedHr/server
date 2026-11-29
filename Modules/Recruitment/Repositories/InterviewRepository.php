<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Modules\Recruitment\Interfaces\InterviewRepositoryInterface;
use Modules\Recruitment\Models\Interview;

class InterviewRepository extends BaseRecruitmentRepository implements InterviewRepositoryInterface
{
    protected function model(): string
    {
        return Interview::class;
    }

    public function getWithRelations(array $filters = [], int $perPage = 15)
    {
        return $this->paginate($filters, $perPage, [
            'candidate',
            'job',
            'round',
            'pipelineStage',
            'interviewType',
            'panels.interviewer',
        ]);
    }

    protected function applyFilters(Builder $query, array $filters): void
    {
        parent::applyFilters($query, $filters);

        if (! empty($filters['candidate_id']) && $filters['candidate_id'] !== 'all') {
            $query->where('candidate_id', $filters['candidate_id']);
        }

        if (! empty($filters['scheduled_date'])) {
            $query->whereDate('scheduled_date', $filters['scheduled_date']);
        }
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $query->whereHas('candidate', function (Builder $q) use ($search) {
            $q->where('first_name', 'ilike', "%{$search}%")
                ->orWhere('last_name', 'ilike', "%{$search}%");
        });
    }

    public function getScheduledForDate(string $date, array $with = [])
    {
        return Interview::query()
            ->forTenant()
            ->whereDate('scheduled_date', $date)
            ->whereIn('status', ['Scheduled', 'Rescheduled'])
            ->with($with)
            ->orderBy('scheduled_time')
            ->get();
    }

    public function getUpcomingForInterviewer(int $userId, int $limit = 10)
    {
        return Interview::query()
            ->forTenant()
            ->where('scheduled_date', '>=', now()->toDateString())
            ->whereIn('status', ['Scheduled', 'Rescheduled'])
            ->where(function (Builder $q) use ($userId) {
                $q->whereJsonContains('interviewers', $userId)
                    ->orWhereHas('panels', fn (Builder $p) => $p->where('interviewer_id', $userId));
            })
            ->with(['candidate', 'job', 'round'])
            ->orderBy('scheduled_date')
            ->orderBy('scheduled_time')
            ->limit($limit)
            ->get();
    }
}
