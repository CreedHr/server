<?php

namespace Modules\Recruitment\Controllers\Web;

use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Services\RecruitmentAnalyticsService;

class RecruitmentAnalyticsController extends RecruitmentController
{
    public function __construct(
        protected RecruitmentAnalyticsService $analytics
    ) {}

    public function dashboard(\Illuminate\Http\Request $request)
    {
        $data = $this->analytics->getDashboardData(
            companyId(),
            $request->input('date_from'),
            $request->input('date_to')
        );

        return Inertia::render('hr/recruitment/analytics/dashboard', [
            'summary' => $data['summary'],
            'funnel' => $data['funnel'],
            'sources' => $data['sources'],
            'offerAcceptanceRatio' => $data['offer_acceptance_ratio'],
            'timeToHireDays' => $data['time_to_hire_days'],
            'avgStageDurationDays' => $data['avg_stage_duration_days'],
            'recruiterPerformance' => $data['recruiter_performance'],
            'monthlyHires' => $data['monthly_hires'],
            'filters' => $data['filters'],
        ]);
    }
}
