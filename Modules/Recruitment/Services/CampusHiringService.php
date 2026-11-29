<?php

namespace Modules\Recruitment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Recruitment\Enums\ApplicationStatus;
use Modules\Recruitment\Enums\CampusDriveStatus;
use Modules\Recruitment\Helpers\RecruitmentActivityLogger;
use Modules\Recruitment\Interfaces\CampusDriveRepositoryInterface;
use Modules\Recruitment\Interfaces\CollegeRepositoryInterface;
use Modules\Recruitment\Models\ApplicationStageHistory;
use Modules\Recruitment\Models\CampusDrive;
use Modules\Recruitment\Models\Candidate;
use Modules\Recruitment\Models\CandidateEducation;
use Modules\Recruitment\Models\CandidateProfile;
use Modules\Recruitment\Models\College;
use Modules\Recruitment\Models\HiringPipeline;
use Modules\Recruitment\Models\PipelineStage;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Helpers\RecruitmentRecipientResolver;
use Modules\Recruitment\Services\RecruitmentNotificationService;

class CampusHiringService
{
    public function __construct(
        protected CollegeRepositoryInterface $colleges,
        protected CampusDriveRepositoryInterface $drives,
        protected RecruitmentNotificationService $notifications,
    ) {}

    // ----- Colleges -------------------------------------------------------

    public function createCollege(array $data): College
    {
        if (empty($data['code'])) {
            $data['code'] = $this->colleges->generateCode();
        }

        /** @var College $college */
        $college = $this->colleges->create($data);

        RecruitmentActivityLogger::log($college, 'campus.college_created', "College {$college->name} created");

        return $college;
    }

    public function updateCollege(College $college, array $data): College
    {
        return $this->colleges->update($college, $data);
    }

    // ----- Drives ---------------------------------------------------------

    public function createDrive(array $data): CampusDrive
    {
        return DB::transaction(function () use ($data) {
            $data['drive_code'] = $data['drive_code'] ?? $this->drives->generateCode();
            $data['public_token'] = $data['public_token'] ?? Str::random(40);
            $data['pipeline_id'] = $data['pipeline_id'] ?? $this->defaultCampusPipelineId();
            $data = $this->applyCollegeLocation($data);

            /** @var CampusDrive $drive */
            $drive = $this->drives->create($data);

            RecruitmentActivityLogger::log($drive, 'campus.drive_created', "Campus drive {$drive->title} created");

            return $drive->load('college', 'pipeline');
        });
    }

    public function updateDrive(CampusDrive $drive, array $data): CampusDrive
    {
        $data = $this->applyCollegeLocation($data);

        return $this->drives->update($drive, $data);
    }

    public function changeStatus(CampusDrive $drive, CampusDriveStatus $status): CampusDrive
    {
        $drive->update(['status' => $status]);

        RecruitmentActivityLogger::log($drive, 'campus.drive_status_changed', "Status changed to {$status->label()}");

        return $drive->fresh();
    }

    public function regeneratePublicToken(CampusDrive $drive): CampusDrive
    {
        $drive->update(['public_token' => Str::random(40)]);

        return $drive->fresh();
    }

    // ----- Public application (no auth) -----------------------------------

    /**
     * Create a candidate + education + application from the public campus form.
     *
     * Runs in a guest context, so company_id / created_by are set explicitly
     * from the drive instead of relying on the authenticated user.
     */
    public function submitPublicApplication(CampusDrive $drive, array $data): RecruitmentApplication
    {
        return DB::transaction(function () use ($drive, $data) {
            $companyId = (int) $drive->company_id;
            $email = strtolower(trim($data['email']));

            $profile = CandidateProfile::query()
                ->where('company_id', $companyId)
                ->where('email', $email)
                ->first();

            $profileData = [
                'company_id' => $companyId,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $email,
                'phone' => $data['mobile'],
                'gender' => $data['gender'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'state' => $data['state'] ?? null,
                'zone' => $drive->zone,
                'country' => $drive->country,
                'pincode' => $data['pincode'] ?? null,
                'linkedin_url' => $data['linkedin_url'] ?? null,
                'github_url' => $data['github_url'] ?? null,
                'portfolio_url' => $data['portfolio_url'] ?? null,
                'preferred_role' => $data['preferred_role'] ?? null,
                'expected_salary' => $data['expected_salary'] ?? null,
                'relocate_ready' => (bool) ($data['relocate_ready'] ?? false),
                'skills' => $data['technical_skills'] ?? null,
                'resume_path' => $data['resume_path'] ?? ($profile->resume_path ?? null),
                'photo_path' => $data['photo_path'] ?? ($profile->photo_path ?? null),
                'duplicate_hash' => md5($companyId.'|'.$email),
                'declaration_accepted_at' => now(),
                'created_by' => $profile->created_by ?? $companyId,
            ];

            if ($profile) {
                $profile->fill($profileData);
                $profile->save();
            } else {
                $profile = CandidateProfile::create($profileData);
            }

            // One application per candidate per drive.
            $existing = RecruitmentApplication::query()
                ->where('campus_drive_id', $drive->id)
                ->where('candidate_profile_id', $profile->id)
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'email' => __('You have already applied for this campus drive.'),
                ]);
            }

            CandidateEducation::create([
                'company_id' => $companyId,
                'candidate_profile_id' => $profile->id,
                'qualification' => $data['qualification'],
                'stream' => $data['stream'] ?? null,
                'college_name' => $data['college_name'] ?? $drive->college?->name,
                'university' => $data['university'] ?? null,
                'passing_year' => $data['passing_year'] ?? null,
                'percentage' => $data['percentage'] ?? null,
                'cgpa' => $data['cgpa'] ?? null,
                'active_backlogs' => $data['active_backlogs'] ?? 0,
                'created_by' => $companyId,
            ]);

            $pipeline = $drive->pipeline_id
                ? HiringPipeline::with('stages')->find($drive->pipeline_id)
                : HiringPipeline::with('stages')->where('company_id', $companyId)->where('name', 'Campus Hiring')->first();
            $firstStage = $pipeline?->stages->sortBy('sort_order')->first();

            $application = RecruitmentApplication::create([
                'company_id' => $companyId,
                'campus_drive_id' => $drive->id,
                'job_posting_id' => null,
                'candidate_profile_id' => $profile->id,
                'pipeline_id' => $pipeline?->id,
                'current_stage_id' => $firstStage?->id,
                'application_code' => $this->generateApplicationCode($companyId),
                'status' => ApplicationStatus::Applied->value,
                'applied_at' => now()->toDateString(),
                'resume_path' => $profile->resume_path,
                'country' => $drive->country,
                'state' => $data['state'] ?? $drive->state,
                'zone' => $drive->zone,
                'city' => $data['city'] ?? $drive->city,
                'created_by' => $companyId,
            ]);

            // Legacy candidate record so campus candidates plug into the
            // existing interview / offer pipeline (which key off candidate_id).
            $candidate = Candidate::create([
                'company_id' => $companyId,
                'job_id' => null,
                'campus_drive_id' => $drive->id,
                'candidate_profile_id' => $profile->id,
                'source_id' => null,
                'first_name' => $profile->first_name,
                'last_name' => $profile->last_name,
                'email' => $profile->email,
                'phone' => $profile->phone,
                'resume_path' => $profile->resume_path,
                'skills' => $profile->skills,
                'linkedin_url' => $profile->linkedin_url,
                'portfolio_url' => $profile->portfolio_url,
                'status' => 'New',
                'application_date' => now()->toDateString(),
                'created_by' => $companyId,
            ]);

            $application->update(['candidate_id' => $candidate->id]);

            ApplicationStageHistory::create([
                'company_id' => $companyId,
                'application_id' => $application->id,
                'from_stage_id' => null,
                'to_stage_id' => $firstStage?->id,
                'from_status' => null,
                'to_status' => ApplicationStatus::Applied->value,
                'notes' => __('Applied via public campus form'),
                'moved_by' => $companyId,
                'moved_at' => now(),
                'created_by' => $companyId,
            ]);

            RecruitmentActivityLogger::log($application, 'campus.application_submitted', "Public application for {$drive->title}", [], $companyId);

            $payload = [
                'application_code' => $application->application_code,
                'drive_title' => $drive->title,
                'candidate_name' => $profile->full_name,
            ];

            $this->notifications->queue($application, 'campus.application.candidate', $profile->email, $profile->full_name, $payload);

            foreach (RecruitmentRecipientResolver::hrUsers($companyId) as $hr) {
                $this->notifications->queue($application, 'campus.application.hr', $hr->email, $hr->name, $payload);
            }

            return $application;
        });
    }

    private function generateApplicationCode(int $companyId): string
    {
        $count = RecruitmentApplication::query()->where('company_id', $companyId)->count() + 1;

        return 'APP-'.$companyId.'-'.str_pad((string) $count, 5, '0', STR_PAD_LEFT);
    }

    // ----- Offers & conversion -------------------------------------------

    public function createOffer(CampusDrive $drive, array $data): \Modules\Recruitment\Models\Offer
    {
        $candidate = Candidate::findOrFail($data['candidate_id']);

        return app(OfferService::class)->create(array_merge($data, [
            'company_id' => $drive->company_id,
            'campus_drive_id' => $drive->id,
            'job_id' => $candidate->job_id,
        ]));
    }

    public function driveOffers(CampusDrive $drive): \Illuminate\Support\Collection
    {
        return \Modules\Recruitment\Models\Offer::query()
            ->where('campus_drive_id', $drive->id)
            ->with('candidate')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($o) => [
                'id' => $o->id,
                'candidate_id' => $o->candidate_id,
                'candidate_name' => trim(($o->candidate->first_name ?? '').' '.($o->candidate->last_name ?? '')),
                'position' => $o->position,
                'salary' => $o->salary,
                'status' => $o->status instanceof \BackedEnum ? $o->status->value : $o->status,
                'joining_date' => optional($o->joining_date)->toDateString(),
                'expiration_date' => optional($o->expiration_date)->toDateString(),
            ]);
    }

    /**
     * Convert a joined candidate into a full employee (user + employee record),
     * mark the application Hired and move it to the "Joined" stage.
     */
    public function convertToEmployee(CampusDrive $drive, array $data): \App\Models\Employee
    {
        return DB::transaction(function () use ($drive, $data) {
            $candidate = Candidate::findOrFail($data['candidate_id']);
            $profile = $candidate->profile;

            $user = new \App\Models\User;
            $user->name = trim(($candidate->first_name ?? '').' '.($candidate->last_name ?? '')) ?: $data['email'];
            $user->email = $data['email'];
            $user->password = \Illuminate\Support\Facades\Hash::make($data['password']);
            $user->type = 'employee';
            $user->lang = 'en';
            $user->created_by = $drive->company_id;
            $user->save();

            if ($role = \Spatie\Permission\Models\Role::where('name', 'employee')->first()) {
                $user->assignRole($role);
            }

            $employee = new \App\Models\Employee;
            $employee->user_id = $user->id;
            $employee->employee_id = $data['employee_id'] ?? $this->generateEmployeeId();
            $employee->phone = $data['phone'] ?? $profile?->phone;
            $employee->date_of_birth = $data['date_of_birth'] ?? $profile?->date_of_birth;
            $employee->gender = $data['gender'] ?? $profile?->gender;
            $employee->branch_id = $data['branch_id'];
            $employee->department_id = $data['department_id'];
            $employee->designation_id = $data['designation_id'];
            $employee->shift_id = $data['shift_id'] ?? null;
            $employee->attendance_policy_id = $data['attendance_policy_id'] ?? null;
            $employee->date_of_joining = $data['date_of_joining'];
            $employee->employment_type = $data['employment_type'];
            $employee->city = $profile?->city;
            $employee->state = $profile?->state;
            $employee->country = $profile?->country;
            $employee->postal_code = $profile?->pincode;
            $employee->created_by = $drive->company_id;
            $employee->save();

            // Mark the campus application Hired + move to Joined stage.
            $application = RecruitmentApplication::query()
                ->where('campus_drive_id', $drive->id)
                ->where('candidate_id', $candidate->id)
                ->first();

            if ($application) {
                $joinedStage = PipelineStage::query()
                    ->where('pipeline_id', $application->pipeline_id)
                    ->where(fn ($q) => $q->where('stage_type', 'hired')->orWhere('name', 'ilike', '%Joined%'))
                    ->orderByDesc('sort_order')
                    ->first();

                $fromStage = $application->current_stage_id;
                $application->update([
                    'status' => ApplicationStatus::Hired->value,
                    'current_stage_id' => $joinedStage?->id ?? $application->current_stage_id,
                    'hired_at' => now(),
                ]);

                ApplicationStageHistory::create([
                    'company_id' => $drive->company_id,
                    'application_id' => $application->id,
                    'from_stage_id' => $fromStage,
                    'to_stage_id' => $joinedStage?->id ?? $fromStage,
                    'from_status' => null,
                    'to_status' => ApplicationStatus::Hired->value,
                    'notes' => __('Converted to employee (:eid)', ['eid' => $employee->employee_id]),
                    'moved_by' => creatorId(),
                    'moved_at' => now(),
                    'created_by' => creatorId(),
                ]);
            }

            $candidate->update(['status' => 'Hired']);

            \Modules\Recruitment\Models\Offer::query()
                ->where('campus_drive_id', $drive->id)
                ->where('candidate_id', $candidate->id)
                ->whereNull('joining_confirmed_at')
                ->update(['joining_confirmed_at' => now()]);

            RecruitmentActivityLogger::log($employee->user, 'campus.candidate_converted', "Candidate {$user->name} converted to employee {$employee->employee_id}");

            if ($profile?->email) {
                $this->notifications->queue($employee->user, 'campus.converted.candidate', $profile->email, $user->name, [
                    'drive_title' => $drive->title,
                    'employee_id' => $employee->employee_id,
                    'date_of_joining' => $data['date_of_joining'],
                ]);
            }

            return $employee;
        });
    }

    private function generateEmployeeId(): string
    {
        $count = \App\Models\Employee::query()->whereIn('created_by', getCompanyAndUsersId())->count() + 1;

        do {
            $candidateId = 'EMP-'.companyId().'-'.str_pad((string) $count, 4, '0', STR_PAD_LEFT);
            $count++;
        } while (\App\Models\Employee::where('employee_id', $candidateId)->exists());

        return $candidateId;
    }

    /**
     * Drive dashboard: stage funnel + status + area-wise breakdown.
     */
    public function driveDashboard(CampusDrive $drive): array
    {
        $drive->loadMissing('pipeline.stages');

        $applications = RecruitmentApplication::query()
            ->where('campus_drive_id', $drive->id)
            ->get(['id', 'current_stage_id', 'status', 'state', 'zone']);

        $byStage = $applications->groupBy('current_stage_id');

        $funnel = ($drive->pipeline?->stages ?? collect())
            ->sortBy('sort_order')
            ->map(fn (PipelineStage $stage) => [
                'id' => $stage->id,
                'name' => $stage->name,
                'stage_type' => $stage->stage_type instanceof \BackedEnum ? $stage->stage_type->value : $stage->stage_type,
                'color' => $stage->color,
                'count' => $byStage->get($stage->id, collect())->count(),
            ])->values();

        return [
            'totals' => [
                'applications' => $applications->count(),
                'shortlisted' => $applications->whereIn('status', ['Screening', 'Interview'])->count(),
                'selected' => $applications->where('status', 'Offer')->count(),
                'joined' => $applications->where('status', 'Hired')->count(),
                'rejected' => $applications->where('status', 'Rejected')->count(),
            ],
            'funnel' => $funnel,
            'by_state' => $applications->groupBy('state')
                ->map->count()
                ->reject(fn ($v, $k) => $k === '' || $k === null)
                ->map(fn ($count, $state) => ['state' => $state, 'count' => $count])
                ->values(),
            'by_zone' => $applications->groupBy('zone')
                ->map->count()
                ->reject(fn ($v, $k) => $k === '' || $k === null)
                ->map(fn ($count, $zone) => ['zone' => $zone, 'count' => $count])
                ->values(),
        ];
    }

    /**
     * Interviews scheduled under a drive, with candidate + feedback summary.
     */
    public function driveInterviews(CampusDrive $drive): \Illuminate\Support\Collection
    {
        return \Modules\Recruitment\Models\Interview::query()
            ->where('campus_drive_id', $drive->id)
            ->with(['candidate', 'interviewType', 'feedback'])
            ->orderByDesc('scheduled_date')
            ->orderByDesc('scheduled_time')
            ->get()
            ->map(function ($interview) {
                $ratings = $interview->feedback->pluck('overall_rating')->filter();

                return [
                    'id' => $interview->id,
                    'candidate_id' => $interview->candidate_id,
                    'candidate_name' => trim(($interview->candidate->first_name ?? '').' '.($interview->candidate->last_name ?? '')),
                    'round_name' => $interview->round_name,
                    'round_sequence' => $interview->round_sequence,
                    'mode' => $interview->mode,
                    'interview_type' => $interview->interviewType?->name,
                    'scheduled_date' => optional($interview->scheduled_date)->toDateString(),
                    'scheduled_time' => $interview->scheduled_time,
                    'duration' => $interview->duration,
                    'location' => $interview->location,
                    'meeting_link' => $interview->meeting_link,
                    'status' => $interview->status instanceof \BackedEnum ? $interview->status->value : $interview->status,
                    'result' => $interview->result,
                    'feedback_submitted' => (bool) $interview->feedback_submitted,
                    'feedback_count' => $interview->feedback->count(),
                    'interviewers' => $interview->interviewers ?? [],
                    'avg_rating' => $ratings->count() ? round($ratings->avg(), 1) : null,
                ];
            });
    }

    /**
     * Distinct location values for filter dropdowns (tenant-scoped).
     */
    public function filterOptions(): array
    {
        $colleges = College::query()->forTenant();

        return [
            'countries' => (clone $colleges)->whereNotNull('country')->distinct()->orderBy('country')->pluck('country')->values(),
            'states' => (clone $colleges)->whereNotNull('state')->distinct()->orderBy('state')->pluck('state')->values(),
            'zones' => (clone $colleges)->whereNotNull('zone')->distinct()->orderBy('zone')->pluck('zone')->values(),
        ];
    }

    /**
     * Cross-drive campus hiring analytics (tenant-scoped), with optional filters.
     */
    public function analytics(array $filters = []): array
    {
        $companyId = companyId();

        $driveQuery = CampusDrive::query()->where('company_id', $companyId);
        if (! empty($filters['zone'])) {
            $driveQuery->where('zone', $filters['zone']);
        }
        if (! empty($filters['state'])) {
            $driveQuery->where('state', $filters['state']);
        }
        $driveIds = $driveQuery->pluck('id');

        $applications = RecruitmentApplication::query()
            ->whereIn('campus_drive_id', $driveIds)
            ->with('campusDrive.college:id,name,tier')
            ->get(['id', 'campus_drive_id', 'status', 'state', 'zone', 'created_at']);

        $statusValue = fn ($a) => $a->status instanceof \BackedEnum ? $a->status->value : $a->status;

        $statusOrder = ['Applied', 'Screening', 'Interview', 'Offer', 'Hired', 'Rejected'];
        $byStatus = $applications->groupBy($statusValue)->map->count();

        $total = $applications->count();
        $joined = $byStatus->get('Hired', 0);
        $offered = $byStatus->get('Offer', 0) + $joined;

        $byCollege = $applications->groupBy(fn ($a) => $a->campusDrive?->college?->name ?? '—')
            ->map(fn ($group, $name) => [
                'college' => $name,
                'applicants' => $group->count(),
                'joined' => $group->filter(fn ($a) => $statusValue($a) === 'Hired')->count(),
            ])->sortByDesc('applicants')->take(10)->values();

        $groupBucket = fn (string $key) => $applications->groupBy(fn ($a) => $a->{$key} ?: '—')
            ->map(fn ($g, $k) => ['label' => $k, 'count' => $g->count()])
            ->reject(fn ($row) => $row['label'] === '—')
            ->sortByDesc('count')->values();

        return [
            'totals' => [
                'drives' => $driveIds->count(),
                'colleges' => College::query()->where('company_id', $companyId)->count(),
                'applications' => $total,
                'interviews' => \Modules\Recruitment\Models\Interview::query()->whereIn('campus_drive_id', $driveIds)->count(),
                'offers' => \Modules\Recruitment\Models\Offer::query()->whereIn('campus_drive_id', $driveIds)->count(),
                'joined' => $joined,
                'conversion_rate' => $total > 0 ? round(($joined / $total) * 100, 1) : 0,
                'offer_rate' => $total > 0 ? round(($offered / $total) * 100, 1) : 0,
            ],
            'funnel' => collect($statusOrder)->map(fn ($s) => [
                'status' => $s,
                'count' => $byStatus->get($s, 0),
            ])->values(),
            'by_college' => $byCollege,
            'by_zone' => $groupBucket('zone'),
            'by_state' => $groupBucket('state'),
        ];
    }

    private function applyCollegeLocation(array $data): array
    {
        if (! empty($data['college_id'])) {
            $college = College::query()->forTenant()->find($data['college_id']);
            if ($college) {
                $data['country'] = $data['country'] ?? $college->country;
                $data['state'] = $data['state'] ?? $college->state;
                $data['zone'] = $data['zone'] ?? $college->zone;
                $data['city'] = $data['city'] ?? $college->city;
            }
        }

        return $data;
    }

    private function defaultCampusPipelineId(): ?int
    {
        return HiringPipeline::query()->forTenant()
            ->where('name', 'Campus Hiring')
            ->value('id');
    }
}
