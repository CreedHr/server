<?php

namespace Modules\Recruitment\Controllers\Web;

use App\Models\Candidate;
use App\Models\Interview;
use App\Models\InterviewType;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Recruitment\Controllers\RecruitmentController;
use Modules\Recruitment\Interfaces\InterviewRepositoryInterface;
use Modules\Recruitment\Requests\ScheduleInterviewRequest;
use Modules\Recruitment\Services\InterviewService;

class InterviewController extends RecruitmentController
{
    public function __construct(
        protected InterviewService $service,
        protected InterviewRepositoryInterface $repository
    ) {}

    public function index(Request $request)
    {
        $interviews = $this->repository->getWithRelations(
            $this->filtersFromRequest($request),
            (int) ($request->per_page ?? 10)
        );

        return Inertia::render('hr/recruitment/interviews/index', [
            'interviews' => $interviews,
            'candidates' => Candidate::whereIn('created_by', getCompanyAndUsersId())
                ->select('id', 'first_name', 'last_name')->get(),
            'interviewTypes' => InterviewType::whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name')->get(),
            'employees' => User::with('employee')
                ->whereIn('type', ['manager', 'hr', 'employee'])
                ->whereIn('created_by', getCompanyAndUsersId())
                ->where('status', 'active')->select('id', 'name')->get()
                ->map(fn ($user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'employee_id' => $user->employee->employee_id ?? '',
                ]),
            'filters' => $request->all(['search', 'status', 'candidate_id', 'per_page']),
        ]);
    }

    public function store(ScheduleInterviewRequest $request)
    {
        $this->service->schedule($request->validated());

        return redirect()->back()->with('success', __('Interview scheduled successfully'));
    }

    public function update(ScheduleInterviewRequest $request, Interview $interview)
    {
        if ($response = $this->ensureTenantAccess($interview)) {
            return $response;
        }

        $interview->update($request->validated());

        return redirect()->back()->with('success', __('Interview updated successfully'));
    }

    public function destroy(Interview $interview)
    {
        if ($response = $this->ensureTenantAccess($interview)) {
            return $response;
        }

        $interview->delete();

        return redirect()->back()->with('success', __('Interview deleted successfully'));
    }

    public function updateStatus(Request $request, Interview $interview)
    {
        if ($response = $this->ensureTenantAccess($interview)) {
            return $response;
        }

        $request->validate(['status' => 'required|in:Scheduled,Completed,Cancelled,Rescheduled,No-show']);

        match ($request->status) {
            'Completed' => $this->service->complete($interview),
            'Cancelled' => $this->service->cancel($interview),
            default => $interview->update(['status' => $request->status]),
        };

        return redirect()->back()->with('success', __('Interview status updated successfully'));
    }

    public function reschedule(ScheduleInterviewRequest $request, Interview $interview)
    {
        if ($response = $this->ensureTenantAccess($interview)) {
            return $response;
        }

        $this->service->reschedule($interview, $request->validated());

        return redirect()->back()->with('success', __('Interview rescheduled successfully'));
    }

    public function calendar(Request $request)
    {
        $date = $request->input('date', now()->toDateString());
        $interviews = $this->repository->getScheduledForDate($date, [
            'candidate', 'job', 'panels.interviewer',
        ]);

        return Inertia::render('hr/recruitment/interviews/calendar', [
            'interviews' => $interviews,
            'selectedDate' => $date,
        ]);
    }

    public function getRoundsByCandidate(Candidate $candidate)
    {
        return response()->json(
            $candidate->job?->interviewRounds()->orderBy('sequence_number')->get() ?? []
        );
    }
}
