<?php

namespace Modules\Recruitment\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Modules\Recruitment\Enums\ApplicationStatus;
use Modules\Recruitment\Enums\InterviewStatus;
use Modules\Recruitment\Enums\OfferStatus;
use Modules\Recruitment\Models\ApplicationStageHistory;
use Modules\Recruitment\Models\Interview;
use Modules\Recruitment\Models\JobPosting;
use Modules\Recruitment\Models\Offer;
use Modules\Recruitment\Models\RecruitmentApplication;

class RecruitmentAnalyticsService
{
    public function getDashboardData(?int $companyId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        return [
            'summary' => $this->getDashboardSummary($companyId),
            'funnel' => $this->getHiringFunnel($companyId, $dateFrom, $dateTo),
            'sources' => $this->getSourceEffectiveness($companyId, $dateFrom, $dateTo),
            'offer_acceptance_ratio' => $this->getOfferAcceptanceRatio($companyId, $dateFrom, $dateTo),
            'time_to_hire_days' => $this->getAverageTimeToHire($companyId, $dateFrom, $dateTo),
            'avg_stage_duration_days' => $this->getAverageStageDuration($companyId, $dateFrom, $dateTo),
            'recruiter_performance' => $this->getRecruiterPerformance($companyId, $dateFrom, $dateTo),
            'monthly_hires' => $this->getMonthlyHiresTrend($companyId, $dateFrom, $dateTo),
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ];
    }

    public function getDashboardSummary(?int $companyId = null): array
    {
        $companyId = $companyId ?? companyId();

        $openJobs = JobPosting::query()
            ->where('company_id', $companyId)
            ->where('is_published', true)
            ->where('status', 'Published')
            ->count();

        $candidatesInPipeline = RecruitmentApplication::query()
            ->where('company_id', $companyId)
            ->whereNotIn('status', [
                ApplicationStatus::Hired->value,
                ApplicationStatus::Rejected->value,
                ApplicationStatus::Withdrawn->value,
            ])
            ->count();

        $interviewsToday = Interview::query()
            ->where('company_id', $companyId)
            ->whereDate('scheduled_date', now()->toDateString())
            ->whereIn('status', [
                InterviewStatus::Scheduled->value,
                InterviewStatus::Rescheduled->value,
            ])
            ->count();

        $offersPending = Offer::query()
            ->where('company_id', $companyId)
            ->whereIn('status', [
                OfferStatus::PendingApproval->value,
                OfferStatus::Approved->value,
                OfferStatus::Draft->value,
                'Pending Approval',
                'Approved',
                'Draft',
            ])
            ->count();

        $hiresThisMonth = RecruitmentApplication::query()
            ->where('company_id', $companyId)
            ->where('status', ApplicationStatus::Hired->value)
            ->whereMonth('hired_at', now()->month)
            ->whereYear('hired_at', now()->year)
            ->count();

        return [
            'total_openings' => $openJobs,
            'candidates_in_pipeline' => $candidatesInPipeline,
            'interviews_today' => $interviewsToday,
            'offers_pending' => $offersPending,
            'hires_this_month' => $hiresThisMonth,
        ];
    }

    public function getHiringFunnel(?int $companyId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $companyId = $companyId ?? companyId();
        [$from, $to] = $this->resolveDateRange($dateFrom, $dateTo);

        return RecruitmentApplication::query()
            ->where('company_id', $companyId)
            ->when($from, fn ($q) => $q->where('applied_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('applied_at', '<=', $to))
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();
    }

    public function getSourceEffectiveness(?int $companyId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $companyId = $companyId ?? companyId();
        [$from, $to] = $this->resolveDateRange($dateFrom, $dateTo);

        return RecruitmentApplication::query()
            ->where('company_id', $companyId)
            ->whereNotNull('source_id')
            ->when($from, fn ($q) => $q->where('applied_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('applied_at', '<=', $to))
            ->with('source:id,name')
            ->get()
            ->groupBy(fn ($row) => $row->source?->name ?? 'Unknown')
            ->map(fn ($group) => [
                'total' => $group->count(),
                'hired' => $group->where('status', ApplicationStatus::Hired->value)->count(),
            ])
            ->toArray();
    }

    public function getOfferAcceptanceRatio(?int $companyId = null, ?string $dateFrom = null, ?string $dateTo = null): ?float
    {
        $companyId = $companyId ?? companyId();
        [$from, $to] = $this->resolveDateRange($dateFrom, $dateTo);

        $releasedQuery = Offer::query()
            ->where('company_id', $companyId)
            ->whereIn('status', [
                OfferStatus::Released->value,
                OfferStatus::Accepted->value,
                OfferStatus::Rejected->value,
                'Released',
                'Accepted',
                'Rejected',
                'Expired',
            ])
            ->when($from, fn ($q) => $q->where('offer_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('offer_date', '<=', $to));

        $released = (clone $releasedQuery)->count();

        if ($released === 0) {
            return null;
        }

        $accepted = (clone $releasedQuery)
            ->whereIn('status', [OfferStatus::Accepted->value, 'Accepted'])
            ->count();

        return round(($accepted / $released) * 100, 2);
    }

    public function getAverageTimeToHire(?int $companyId = null, ?string $dateFrom = null, ?string $dateTo = null): ?float
    {
        $companyId = $companyId ?? companyId();
        [$from, $to] = $this->resolveDateRange($dateFrom, $dateTo);

        $hires = RecruitmentApplication::query()
            ->where('company_id', $companyId)
            ->where('status', ApplicationStatus::Hired->value)
            ->whereNotNull('applied_at')
            ->whereNotNull('hired_at')
            ->when($from, fn ($q) => $q->where('hired_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('hired_at', '<=', $to))
            ->get(['applied_at', 'hired_at']);

        if ($hires->isEmpty()) {
            return null;
        }

        $days = $hires->map(fn ($app) => Carbon::parse($app->applied_at)->diffInDays(Carbon::parse($app->hired_at)));

        return round($days->avg(), 1);
    }

    public function getAverageStageDuration(?int $companyId = null, ?string $dateFrom = null, ?string $dateTo = null): ?float
    {
        $companyId = $companyId ?? companyId();
        [$from, $to] = $this->resolveDateRange($dateFrom, $dateTo);

        $histories = ApplicationStageHistory::query()
            ->where('company_id', $companyId)
            ->when($from, fn ($q) => $q->where('moved_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('moved_at', '<=', $to))
            ->orderBy('application_id')
            ->orderBy('moved_at')
            ->get(['application_id', 'moved_at']);

        if ($histories->count() < 2) {
            return null;
        }

        $durations = collect();

        $histories->groupBy('application_id')->each(function (Collection $entries) use ($durations) {
            $previous = null;
            foreach ($entries as $entry) {
                if ($previous) {
                    $durations->push(Carbon::parse($previous->moved_at)->diffInDays(Carbon::parse($entry->moved_at)));
                }
                $previous = $entry;
            }
        });

        return $durations->isEmpty() ? null : round($durations->avg(), 1);
    }

    public function getRecruiterPerformance(?int $companyId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $companyId = $companyId ?? companyId();
        [$from, $to] = $this->resolveDateRange($dateFrom, $dateTo);

        return ApplicationStageHistory::query()
            ->where('company_id', $companyId)
            ->whereNotNull('moved_by')
            ->when($from, fn ($q) => $q->where('moved_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('moved_at', '<=', $to))
            ->with('movedByUser:id,name')
            ->get()
            ->groupBy('moved_by')
            ->map(fn ($group, $userId) => [
                'user_id' => (int) $userId,
                'name' => $group->first()->movedByUser?->name ?? 'Unknown',
                'stage_moves' => $group->count(),
                'applications_touched' => $group->pluck('application_id')->unique()->count(),
            ])
            ->sortByDesc('stage_moves')
            ->values()
            ->take(10)
            ->toArray();
    }

    public function getMonthlyHiresTrend(?int $companyId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $companyId = $companyId ?? companyId();
        [$from, $to] = $this->resolveDateRange($dateFrom, $dateTo, defaultMonths: 6);

        return RecruitmentApplication::query()
            ->where('company_id', $companyId)
            ->where('status', ApplicationStatus::Hired->value)
            ->whereNotNull('hired_at')
            ->where('hired_at', '>=', $from)
            ->where('hired_at', '<=', $to)
            ->get(['hired_at'])
            ->groupBy(fn ($row) => Carbon::parse($row->hired_at)->format('Y-m'))
            ->map->count()
            ->sortKeys()
            ->toArray();
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    protected function resolveDateRange(?string $dateFrom, ?string $dateTo, int $defaultMonths = 12): array
    {
        $from = $dateFrom
            ? Carbon::parse($dateFrom)->startOfDay()
            : now()->subMonths($defaultMonths)->startOfDay();

        $to = $dateTo
            ? Carbon::parse($dateTo)->endOfDay()
            : now()->endOfDay();

        return [$from, $to];
    }
}
