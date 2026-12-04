<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Recruitment\Models\CampusDrive;
use Modules\Recruitment\Models\JobPosting;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Requests\PublicCampusApplicationRequest;
use Modules\Recruitment\Requests\PublicCareerApplicationRequest;
use Modules\Recruitment\Services\CampusHiringService;
use Modules\Recruitment\Services\RecruitmentApplicationService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Public careers portal + campus application form (formerly routes/careers.php in the
 * Recruitment module, which is no longer loaded now that the web frontend is gone).
 */
class CareersController extends Controller
{
    public function __construct(
        protected RecruitmentApplicationService $applications,
        protected CampusHiringService $campus,
    ) {}

    /** GET /public/careers */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(50, max(1, (int) $request->query('per_page', 12)));

        $query = JobPosting::query()
            ->where('is_published', true)
            ->where('status', 'Published')
            ->where('is_internal', false)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->with(['jobType', 'location:id,name', 'department:id,name'])
            ->orderByDesc('publish_date')
            ->orderByDesc('id');

        if ($search = trim((string) $request->query('search'))) {
            $query->where(fn ($q) => $q->where('title', 'ilike', "%{$search}%")->orWhere('job_code', 'ilike', "%{$search}%"));
        }
        if ($mode = $request->query('work_mode')) {
            $query->where('work_mode', $mode);
        }
        if ($location = $request->query('location_id')) {
            $query->where('location_id', (int) $location);
        }
        if ($company = $request->query('company_id')) {
            $query->where('company_id', (int) $company);
        }

        $page = $query->paginate($perPage);
        $page->getCollection()->transform(fn (JobPosting $job) => $this->summary($job));

        return response()->json($page);
    }

    /** GET /public/careers/{slug} */
    public function show(string $slug): JsonResponse
    {
        $job = JobPosting::query()
            ->where('seo_slug', $slug)
            ->where('is_published', true)
            ->where('status', 'Published')
            ->where('is_internal', false)
            ->with(['jobType', 'location:id,name', 'department:id,name', 'skills'])
            ->first();

        if (! $job) {
            throw new NotFoundHttpException('Job not found.');
        }

        $job->increment('views_count');

        return response()->json($this->summary($job) + [
            'description' => $job->description,
            'requirements' => $job->requirements,
            'benefits' => $job->benefits,
            'skills' => $job->skills->pluck('name'),
            'deadline' => $job->application_deadline,
        ]);
    }

    /** POST /public/careers/{jobPosting}/apply (multipart: cv as `resume`) */
    public function apply(PublicCareerApplicationRequest $request, int $jobPosting): JsonResponse
    {
        $job = JobPosting::where('is_published', true)->find($jobPosting);
        if (! $job) {
            throw new NotFoundHttpException('Job not found.');
        }

        $data = $request->validated();
        if ($request->hasFile('resume')) {
            $data['resume_path'] = $request->file('resume')->store("careers/{$job->id}/resumes", 'public');
        }
        unset($data['resume']);

        $application = $this->applications->apply($job, $data);

        return response()->json([
            'message' => 'Application submitted successfully.',
            'applicationCode' => $application->application_code,
            'status' => $application->status,
            'job' => ['id' => $job->id, 'title' => $job->title],
        ], 201);
    }

    /** GET /public/careers/track?code=APP-…&email=… */
    public function track(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:100',
            'email' => 'required|email|max:255',
        ]);

        $application = RecruitmentApplication::query()
            ->where('application_code', $data['code'])
            ->whereHas('candidateProfile', fn ($q) => $q->whereRaw('lower(email) = lower(?)', [$data['email']]))
            ->with(['jobPosting:id,title,job_code', 'currentStage:id,name', 'stageHistory.toStage:id,name'])
            ->first();

        if (! $application) {
            throw new NotFoundHttpException('No application found for that code and email.');
        }

        return response()->json([
            'applicationCode' => $application->application_code,
            'status' => $application->status,
            'job' => $application->jobPosting ? [
                'id' => $application->jobPosting->id,
                'title' => $application->jobPosting->title,
                'code' => $application->jobPosting->job_code,
            ] : null,
            'currentStage' => $application->currentStage?->name,
            'appliedAt' => $application->applied_at,
            'history' => $application->stageHistory->map(fn ($h) => [
                'stage' => $h->toStage?->name,
                'at' => $h->created_at,
            ]),
        ]);
    }

    /** GET /public/campus/{token} */
    public function campus(string $token): JsonResponse
    {
        $drive = $this->resolveDrive($token);

        return response()->json([
            'title' => $drive->title,
            'token' => $drive->public_token,
            'campusType' => $drive->campus_type,
            'hiringType' => $drive->hiring_type,
            'description' => $drive->description,
            'eligibility' => $drive->eligibility_criteria,
            'driveDate' => $drive->drive_date,
            'registrationEnds' => $drive->registration_end_date,
            'venue' => $drive->venue,
            'college' => $drive->college?->name,
            'accepting' => $drive->acceptsApplications(),
        ]);
    }

    /** POST /public/campus/{token}/apply (multipart: resume required, photo optional) */
    public function campusApply(PublicCampusApplicationRequest $request, string $token): JsonResponse
    {
        $drive = $this->resolveDrive($token);
        if (! $drive->acceptsApplications()) {
            throw new HttpException(403, 'This drive is not accepting applications.');
        }

        $data = $request->validated();
        if ($request->hasFile('resume')) {
            $data['resume_path'] = $request->file('resume')->store("campus/{$drive->id}/resumes", 'public');
        }
        if ($request->hasFile('photo')) {
            $data['photo_path'] = $request->file('photo')->store("campus/{$drive->id}/photos", 'public');
        }
        unset($data['resume'], $data['photo']);

        $application = $this->campus->submitPublicApplication($drive, $data);

        return response()->json([
            'message' => 'Your application has been submitted successfully.',
            'applicationCode' => $application->application_code,
            'email' => $application->candidateProfile?->email,
        ], 201);
    }

    private function resolveDrive(string $token): CampusDrive
    {
        $drive = CampusDrive::with('college')->where('public_token', $token)->first();
        if (! $drive) {
            throw new NotFoundHttpException('Campus drive not found.');
        }

        return $drive;
    }

    private function summary(JobPosting $job): array
    {
        return [
            'id' => $job->id,
            'title' => $job->title,
            'slug' => $job->seo_slug,
            'code' => $job->job_code,
            'workMode' => $job->work_mode,
            'location' => $job->location?->name,
            'department' => $job->department?->name,
            'jobType' => $job->jobType?->name,
            'experience' => [$job->min_experience, $job->max_experience],
            'salary' => [$job->min_salary, $job->max_salary],
            'openings' => $job->openings_count,
            'featured' => (bool) $job->is_featured,
            'publishedAt' => $job->publish_date,
            'deadline' => $job->application_deadline,
        ];
    }
}
