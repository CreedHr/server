<?php

namespace Modules\Recruitment\Controllers\Web;

use App\Models\AttendancePolicy;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Designation;
use App\Models\InterviewType;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Enums\CampusDriveStatus;
use Modules\Recruitment\Enums\InterviewStatus;
use Modules\Recruitment\Interfaces\CampusDriveRepositoryInterface;
use Modules\Recruitment\Models\CampusDrive;
use Modules\Recruitment\Models\College;
use Modules\Recruitment\Models\HiringPipeline;
use Modules\Recruitment\Models\Interview;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Requests\ConvertCandidateToEmployeeRequest;
use Modules\Recruitment\Requests\ScheduleCampusInterviewRequest;
use Modules\Recruitment\Requests\StoreCampusDriveRequest;
use Modules\Recruitment\Requests\StoreCampusOfferRequest;
use Modules\Recruitment\Requests\UpdateCampusDriveRequest;
use Modules\Recruitment\Services\CampusHiringService;
use Modules\Recruitment\Services\InterviewService;

class CampusDriveController extends RecruitmentController
{
    public function __construct(
        protected CampusHiringService $service,
        protected CampusDriveRepositoryInterface $repository,
        protected InterviewService $interviewService,
    ) {}

    public function index(Request $request)
    {
        $filters = $request->only([
            'search', 'status', 'state', 'zone', 'campus_type', 'hiring_type', 'college_id', 'per_page', 'sort_by', 'sort_dir',
        ]);

        return Inertia::render('hr/recruitment/campus-drives/index', [
            'drives' => $this->repository->getWithRelations($filters, (int) ($request->per_page ?? 15)),
            'colleges' => College::query()->forTenant()->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'state', 'zone', 'city', 'country']),
            'pipelines' => HiringPipeline::query()->forTenant()->where('is_active', true)
                ->orderBy('name')->get(['id', 'name']),
            'filterOptions' => $this->service->filterOptions(),
            'statusOptions' => $this->statusOptions(),
            'filters' => $filters,
        ]);
    }

    public function show(CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $drive->load('college', 'pipeline.stages');

        return Inertia::render('hr/recruitment/campus-drives/show', [
            'drive' => $drive,
            'dashboard' => $this->service->driveDashboard($drive),
            'publicUrl' => route('campus.apply.show', $drive->public_token),
            'statusOptions' => $this->statusOptions(),
        ]);
    }

    public function analytics(Request $request)
    {
        $filters = $request->only(['zone', 'state']);

        return Inertia::render('hr/recruitment/campus-drives/analytics', [
            'analytics' => $this->service->analytics($filters),
            'filterOptions' => $this->service->filterOptions(),
            'filters' => $filters,
        ]);
    }

    public function kanban(CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $drive->load('college', 'pipeline.stages');

        return Inertia::render('hr/recruitment/campus-drives/kanban', [
            'drive' => $drive,
            'kanban' => $this->repository->kanbanForDrive($drive),
        ]);
    }

    public function interviews(CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $drive->load('college');

        $applicants = RecruitmentApplication::query()
            ->where('campus_drive_id', $drive->id)
            ->whereNotNull('candidate_id')
            ->with('candidateProfile')
            ->get()
            ->map(fn (RecruitmentApplication $a) => [
                'candidate_id' => $a->candidate_id,
                'application_id' => $a->id,
                'pipeline_stage_id' => $a->current_stage_id,
                'name' => $a->candidateProfile?->full_name ?? '—',
                'email' => $a->candidateProfile?->email,
            ])->values();

        return Inertia::render('hr/recruitment/campus-drives/interviews', [
            'drive' => $drive,
            'interviews' => $this->service->driveInterviews($drive),
            'applicants' => $applicants,
            'interviewTypes' => InterviewType::whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name')->get(),
            'interviewers' => User::whereIn('type', ['manager', 'hr', 'employee'])
                ->whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name')->get(),
        ]);
    }

    public function scheduleInterview(ScheduleCampusInterviewRequest $request, CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $data = $request->validated();
        $data['company_id'] = $drive->company_id;
        $data['campus_drive_id'] = $drive->id;
        $data['job_id'] = null;
        $data['round_id'] = null;

        $this->interviewService->schedule($data);

        return redirect()->back()->with('success', __('Interview scheduled successfully'));
    }

    public function updateInterviewStatus(Request $request, CampusDrive $drive, Interview $interview)
    {
        if ($response = $this->ensureTenantAccess($interview)) {
            return $response;
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(InterviewStatus::values())],
            'result' => ['nullable', Rule::in(['selected', 'rejected', 'on_hold', 'pending'])],
        ]);

        match ($validated['status']) {
            InterviewStatus::Completed->value => $this->interviewService->complete($interview),
            InterviewStatus::Cancelled->value => $this->interviewService->cancel($interview),
            default => $interview->update(['status' => $validated['status']]),
        };

        if (array_key_exists('result', $validated) && $validated['result']) {
            $interview->update(['result' => $validated['result']]);
        }

        return redirect()->back()->with('success', __('Interview updated'));
    }

    public function offers(CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $drive->load('college');

        $candidates = RecruitmentApplication::query()
            ->where('campus_drive_id', $drive->id)
            ->whereNotNull('candidate_id')
            ->with('candidateProfile')
            ->get()
            ->map(fn (RecruitmentApplication $a) => [
                'candidate_id' => $a->candidate_id,
                'name' => $a->candidateProfile?->full_name ?? '—',
                'email' => $a->candidateProfile?->email,
                'status' => $a->status instanceof \BackedEnum ? $a->status->value : $a->status,
            ])->values();

        $companyIds = getCompanyAndUsersId();

        return Inertia::render('hr/recruitment/campus-drives/offers', [
            'drive' => $drive,
            'offers' => $this->service->driveOffers($drive),
            'candidates' => $candidates,
            'departments' => Department::whereIn('created_by', $companyIds)->where('status', 'active')->select('id', 'name')->get(),
            'branches' => Branch::whereIn('created_by', $companyIds)->select('id', 'name')->get(),
            'designations' => Designation::whereIn('created_by', $companyIds)->select('id', 'name')->get(),
            'shifts' => Shift::whereIn('created_by', $companyIds)->select('id', 'name')->get(),
            'attendancePolicies' => AttendancePolicy::whereIn('created_by', $companyIds)->select('id', 'name')->get(),
        ]);
    }

    public function storeOffer(StoreCampusOfferRequest $request, CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $this->service->createOffer($drive, $request->validated());

        return redirect()->back()->with('success', __('Offer created successfully'));
    }

    public function updateOfferStatus(Request $request, CampusDrive $drive, \Modules\Recruitment\Models\Offer $offer)
    {
        if ($response = $this->ensureTenantAccess($offer)) {
            return $response;
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['release', 'accept', 'decline'])],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $offerService = app(\Modules\Recruitment\Services\OfferService::class);

        try {
            match ($validated['action']) {
                'release' => $offerService->release($offer),
                'accept' => $offerService->recordResponse($offer, 'accept'),
                'decline' => $offerService->recordResponse($offer, 'reject', $validated['reason'] ?? null),
            };
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->with('error', collect($e->errors())->flatten()->first());
        }

        return redirect()->back()->with('success', __('Offer updated'));
    }

    public function convertToEmployee(ConvertCandidateToEmployeeRequest $request, CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $this->service->convertToEmployee($drive, $request->validated());

        return redirect()->back()->with('success', __('Candidate converted to employee successfully'));
    }

    public function store(StoreCampusDriveRequest $request)
    {
        $this->service->createDrive($request->validated());

        return redirect()->back()->with('success', __('Campus drive created successfully'));
    }

    public function update(UpdateCampusDriveRequest $request, CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $this->service->updateDrive($drive, $request->validated());

        return redirect()->back()->with('success', __('Campus drive updated successfully'));
    }

    public function changeStatus(Request $request, CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(CampusDriveStatus::values())],
        ]);

        $this->service->changeStatus($drive, CampusDriveStatus::from($validated['status']));

        return redirect()->back()->with('success', __('Drive status updated'));
    }

    public function regenerateToken(CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        $this->service->regeneratePublicToken($drive);

        return redirect()->back()->with('success', __('Public application link regenerated'));
    }

    public function destroy(CampusDrive $drive)
    {
        if ($response = $this->ensureTenantAccess($drive)) {
            return $response;
        }

        if ($drive->applications()->exists()) {
            return redirect()->back()->with('error', __('Cannot delete a drive that already has applications.'));
        }

        $drive->delete();

        return redirect()->back()->with('success', __('Campus drive deleted successfully'));
    }

    private function statusOptions(): array
    {
        return collect(CampusDriveStatus::cases())
            ->map(fn (CampusDriveStatus $s) => ['value' => $s->value, 'label' => $s->label()])
            ->all();
    }
}
