<?php

namespace Modules\Recruitment\Controllers\Api;

use Illuminate\Http\Request;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Services\RecruitmentAnalyticsService;

class RecruitmentAnalyticsController extends RecruitmentController
{
    public function __construct(
        protected RecruitmentAnalyticsService $analytics
    ) {}

    public function index(Request $request)
    {
        return response()->json(
            $this->analytics->getDashboardData(
                companyId(),
                $request->input('date_from'),
                $request->input('date_to')
            )
        );
    }
}
