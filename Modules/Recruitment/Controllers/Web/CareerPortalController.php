<?php

namespace Modules\Recruitment\Controllers\Web;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\JobPostingRepositoryInterface;
use Modules\Recruitment\Models\JobPosting;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Requests\PublicCareerApplicationRequest;
use Modules\Recruitment\Services\RecruitmentApplicationService;

class CareerPortalController extends RecruitmentController
{
    public function __construct(
        protected JobPostingRepositoryInterface $jobPostings,
        protected RecruitmentApplicationService $applicationService,
    ) {}

    public function index(Request $request)
    {
        $jobs = $this->jobPostings->getPublishedForPortal([
            'search' => $request->search,
            'work_mode' => $request->work_mode,
            'location_id' => $request->location_id,
            'per_page' => $request->per_page ?? 12,
            'company_id' => $request->company_id,
        ]);

        return Inertia::render('careers/index', [
            'jobs' => $jobs,
            'filters' => $request->only(['search', 'work_mode', 'location_id']),
        ]);
    }

    public function show(string $slug)
    {
        $job = JobPosting::query()
            ->where('seo_slug', $slug)
            ->where('is_published', true)
            ->where('status', 'Published')
            ->with(['jobType', 'location', 'department', 'skills'])
            ->firstOrFail();

        $this->jobPostings->incrementViews($job);

        return Inertia::render('careers/show', [
            'job' => $job,
        ]);
    }

    public function apply(PublicCareerApplicationRequest $request, JobPosting $jobPosting)
    {
        if (! $jobPosting->is_published) {
            abort(404);
        }

        $application = $this->applicationService->apply($jobPosting, $request->validated());

        return redirect()
            ->route('careers.track', ['code' => $application->application_code])
            ->with('success', __('Application submitted successfully'));
    }

    public function track(Request $request)
    {
        $application = null;

        if ($request->code && $request->email) {
            $application = RecruitmentApplication::query()
                ->where('application_code', $request->code)
                ->whereHas('candidateProfile', fn ($q) => $q->where('email', $request->email))
                ->with(['jobPosting', 'currentStage', 'stageHistory.toStage'])
                ->first();
        }

        return Inertia::render('careers/track', [
            'application' => $application,
            'filters' => $request->only(['code', 'email']),
        ]);
    }
}
