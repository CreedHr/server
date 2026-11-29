<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Endpoints for the SPA's bespoke (non-CRUD) pages:
 *   GET  /dashboard                 KPIs, pulse, headcount growth, departments, exits by tenure
 *   GET  /attendance/today          the caller's attendance row for today (+ shift)
 *   POST /attendance/clock-in       { latitude?, longitude?, location? }
 *   POST /attendance/clock-out      { latitude?, longitude?, location? }
 *   GET  /plans                     plans table + caller's current plan and usage
 *   GET  /settings, PUT /settings   SPA settings document stored per company (settings.key = spa_settings)
 *   GET  /calendar?month=YYYY-MM    holidays, leave, interviews, training, meetings
 *   GET  /admin/overview            super-admin platform stats
 */
class WorkspaceController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        return new ApiContext($request->user());
    }

    /** Restrict a query on alias `$a` to the caller's tenant (no-op for super admin). */
    private function tenant(Builder $q, ApiContext $ctx, string $a = 't'): Builder
    {
        return $ctx->isSuperAdmin() ? $q : $q->whereIn("{$a}.created_by", $ctx->companyUserIds);
    }

    /** Employees clock in/out only when their Employee role holds clock-in-out. */
    private function assertCanClock(ApiContext $ctx): void
    {
        if ($ctx->isEmployee() && ! $ctx->can(\App\Api\PermissionMap::CLOCK)) {
            throw new HttpException(403, 'Your role does not allow clocking in or out.');
        }
    }

    /** Can the caller read this module (role permissions, plan)? Used to filter calendar events. */
    private function canRead(ApiContext $ctx, string $module): bool
    {
        return \App\Api\ModuleEngine::make($ctx, $module)->allows('read');
    }

    // ------------------------------------------------------------------ dashboard

    public function dashboard(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $today = now()->toDateString();

        $employees = $this->tenant(DB::table('employees as t')->join('users as u', 'u.id', '=', 't.user_id'), $ctx);
        $total = (clone $employees)->count();
        $userIds = (clone $employees)->pluck('t.user_id');

        $att = DB::table('attendance_records')->where('date', $today)->whereIn('employee_id', $userIds);
        $checkedIn = (clone $att)->whereNotNull('clock_in')->count();
        $late = (clone $att)->where('is_late', true)->count();
        $onLeave = DB::table('leave_applications')->whereIn('employee_id', $userIds)->where('status', 'approved')
            ->where('start_date', '<=', $today)->where('end_date', '>=', $today)->count();
        $absent = max(0, $total - $checkedIn - $onLeave);
        $rate = $total > 0 ? round($checkedIn / $total * 100, 1) : 0.0;

        $lastMonthTotal = (clone $employees)->where('t.created_at', '<', now()->startOfMonth())->count();
        $growthPct = $lastMonthTotal > 0 ? round(($total - $lastMonthTotal) / $lastMonthTotal * 100, 1) : ($total > 0 ? 100 : 0);

        $leaveDepts = DB::table('leave_applications as l')->join('employees as e', 'e.user_id', '=', 'l.employee_id')
            ->whereIn('l.employee_id', $userIds)->where('l.status', 'approved')
            ->where('l.start_date', '<=', $today)->where('l.end_date', '>=', $today)
            ->distinct()->count('e.department_id');

        $openRoles = $this->tenant(DB::table('job_postings as t'), $ctx)->where('t.status', 'Published')->whereNull('t.deleted_at')->count();
        $offersOut = $this->tenant(DB::table('offers as t'), $ctx)->whereIn('t.status', ['Released', 'Pending Approval', 'Approved'])->whereNull('t.deleted_at')->count();

        // headcount growth: cumulative employees at the end of each of the last 6 months
        $labels = [];
        $growth = [];
        for ($i = 5; $i >= 0; $i--) {
            $end = now()->subMonthsNoOverflow($i)->endOfMonth();
            $labels[] = $end->format('M');
            $growth[] = (clone $employees)->where(function ($w) use ($end) {
                $w->where('t.date_of_joining', '<=', $end)->orWhere(fn ($x) => $x->whereNull('t.date_of_joining')->where('t.created_at', '<=', $end));
            })->count();
        }

        $departments = (clone $employees)->leftJoin('departments as d', 'd.id', '=', 't.department_id')
            ->selectRaw("coalesce(d.name, 'Unassigned') as name, count(*) as c")->groupBy('d.name')
            ->orderByDesc('c')->limit(6)->get();

        // exits in the last 12 months by tenure bucket
        $buckets = ['<1y' => 0, '1-2y' => 0, '2-3y' => 0, '3-5y' => 0, '5y+' => 0];
        $exits = DB::table('resignations as r')->join('employees as e', 'e.user_id', '=', 'r.employee_id')
            ->whereIn('r.employee_id', $userIds)->where('r.resignation_date', '>=', now()->subYear())
            ->select('e.date_of_joining', 'r.last_working_day')
            ->unionAll(
                DB::table('terminations as x')->join('employees as e', 'e.user_id', '=', 'x.employee_id')
                    ->whereIn('x.employee_id', $userIds)->where('x.termination_date', '>=', now()->subYear())
                    ->select('e.date_of_joining', 'x.termination_date')
            )->get();
        foreach ($exits as $row) {
            $years = $row->date_of_joining ? Carbon::parse($row->date_of_joining)->diffInDays(Carbon::parse($row->last_working_day ?? now())) / 365 : 0;
            $key = $years < 1 ? '<1y' : ($years < 2 ? '1-2y' : ($years < 3 ? '2-3y' : ($years < 5 ? '3-5y' : '5y+')));
            $buckets[$key]++;
        }

        return response()->json([
            'pulse' => compact('rate', 'checkedIn', 'total', 'late', 'onLeave', 'absent'),
            'kpis' => [
                ['label' => 'Total employees', 'value' => (string) $total, 'delta' => sprintf('%+.1f%% vs last month', $growthPct), 'tone' => $growthPct >= 0 ? 'up' : 'down', 'note' => 'vs last month', 'icon' => 'users'],
                ['label' => 'Present today', 'value' => (string) $checkedIn, 'delta' => "{$rate}% rate", 'tone' => 'up', 'note' => 'check-in rate', 'icon' => 'check'],
                ['label' => 'On leave', 'value' => (string) $onLeave, 'delta' => $leaveDepts . ' department' . ($leaveDepts === 1 ? '' : 's'), 'tone' => 'down', 'note' => 'approved leave today', 'icon' => 'leave'],
                ['label' => 'Open roles', 'value' => (string) $openRoles, 'delta' => "{$offersOut} offers out", 'tone' => 'up', 'note' => 'published postings', 'icon' => 'briefcase'],
            ],
            'growth' => ['labels' => $labels, 'data' => $growth],
            'departments' => ['labels' => $departments->pluck('name'), 'data' => $departments->pluck('c')->map(fn ($c) => (int) $c)],
            'tenure' => ['labels' => array_keys($buckets), 'exits' => array_values($buckets)],
            'leaveBalance' => DB::table('leave_balances as b')->join('leave_types as lt', 'lt.id', '=', 'b.leave_type_id')
                ->where('b.employee_id', $ctx->user->id)->where('b.year', (int) date('Y'))
                ->get(['lt.name as type', 'b.remaining_days as left', 'b.allocated_days as total'])
                ->map(fn ($r) => ['type' => $r->type, 'left' => (float) $r->left, 'total' => (float) $r->total]),
        ]);
    }

    // ------------------------------------------------------------------ attendance

    public function today(Request $request): JsonResponse
    {
        $user = $request->user();
        $record = DB::table('attendance_records')->where('employee_id', $user->id)->where('date', now()->toDateString())->first();
        $shift = DB::table('employees as e')->join('shifts as s', 's.id', '=', 'e.shift_id')->where('e.user_id', $user->id)
            ->first(['s.name', 's.start_time', 's.end_time', 's.grace_period']);
        $branch = DB::table('employees as e')->join('branches as b', 'b.id', '=', 'e.branch_id')->where('e.user_id', $user->id)->value('b.name');

        return response()->json([
            'record' => $record ? $this->attendanceRow($record) : null,
            'shift' => $shift ? [
                'name' => $shift->name,
                'start' => substr($shift->start_time, 0, 5),
                'end' => substr($shift->end_time, 0, 5),
                'grace' => (int) $shift->grace_period,
            ] : null,
            'branch' => $branch,
        ]);
    }

    public function clockIn(Request $request): JsonResponse
    {
        $loc = $request->validate([
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'location' => 'nullable|string|max:500',
        ]);
        $ctx = $this->ctx($request);
        if ($ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Super admins do not record attendance.');
        }
        $this->assertCanClock($ctx);
        $user = $request->user();
        $today = now()->toDateString();
        $existing = DB::table('attendance_records')->where('employee_id', $user->id)->where('date', $today)->first();
        if ($existing && $existing->clock_in) {
            throw ValidationException::withMessages(['clock' => 'You are already clocked in today.']);
        }

        $emp = DB::table('employees')->where('user_id', $user->id)->first();
        $shift = $emp?->shift_id ? DB::table('shifts')->find($emp->shift_id) : null;
        $now = now();
        $isLate = false;
        if ($shift) {
            $limit = Carbon::parse($today . ' ' . $shift->start_time)->addMinutes((int) $shift->grace_period);
            $isLate = $now->greaterThan($limit);
        }

        $row = [
            'employee_id' => $user->id,
            'shift_id' => $emp->shift_id ?? null,
            'attendance_policy_id' => $emp->attendance_policy_id ?? null,
            'date' => $today,
            'clock_in' => $now->format('H:i:s'),
            'is_late' => $isLate,
            'is_absent' => false,
            'status' => 'present',
            'clock_in_latitude' => $loc['latitude'] ?? null,
            'clock_in_longitude' => $loc['longitude'] ?? null,
            'clock_in_location' => $loc['location'] ?? null,
            'updated_at' => $now,
        ];

        if ($existing) {
            DB::table('attendance_records')->where('id', $existing->id)->update($row);
            $id = $existing->id;
        } else {
            $id = DB::table('attendance_records')->insertGetId($row + ['created_by' => $user->id, 'created_at' => $now]);
        }

        return response()->json(['record' => $this->attendanceRow(DB::table('attendance_records')->find($id))]);
    }

    public function clockOut(Request $request): JsonResponse
    {
        $loc = $request->validate([
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'location' => 'nullable|string|max:500',
        ]);
        $this->assertCanClock($this->ctx($request));
        $user = $request->user();
        $record = DB::table('attendance_records')->where('employee_id', $user->id)->where('date', now()->toDateString())->first();
        if (! $record || ! $record->clock_in) {
            throw ValidationException::withMessages(['clock' => 'Clock in first.']);
        }
        if ($record->clock_out) {
            throw ValidationException::withMessages(['clock' => 'You have already clocked out today.']);
        }

        $now = now();
        $hours = round(max(0, $now->getTimestamp() - Carbon::parse($record->date . ' ' . $record->clock_in)->getTimestamp()) / 3600, 2);
        $shift = $record->shift_id ? DB::table('shifts')->find($record->shift_id) : null;
        $early = $shift ? $now->format('H:i:s') < $shift->end_time : false;
        $policy = $record->attendance_policy_id ? DB::table('attendance_policies')->find($record->attendance_policy_id) : null;
        $status = ($policy && $policy->half_day_threshold && $hours < (float) $policy->half_day_threshold) ? 'half_day' : $record->status;

        DB::table('attendance_records')->where('id', $record->id)->update([
            'clock_out' => $now->format('H:i:s'),
            'total_hours' => $hours,
            'is_early_departure' => $early,
            'status' => $status,
            'clock_out_latitude' => $loc['latitude'] ?? null,
            'clock_out_longitude' => $loc['longitude'] ?? null,
            'clock_out_location' => $loc['location'] ?? null,
            'updated_at' => $now,
        ]);

        return response()->json(['record' => $this->attendanceRow(DB::table('attendance_records')->find($record->id))]);
    }

    private function attendanceRow(object $r): array
    {
        return [
            'id' => (string) $r->id,
            'date' => substr($r->date, 0, 10),
            'checkIn' => $r->clock_in ? substr($r->clock_in, 0, 5) : null,
            'checkOut' => $r->clock_out ? substr($r->clock_out, 0, 5) : null,
            'hours' => $r->total_hours !== null ? (float) $r->total_hours : 0,
            'late' => (bool) $r->is_late,
            'status' => ucwords(str_replace('_', ' ', (string) $r->status)),
        ];
    }

    // ------------------------------------------------------------------ plans

    private function onPaidPlan(object $company): bool
    {
        $plan = $company->plan_id ? DB::table('plans')->find($company->plan_id) : null;

        return $plan && ! \App\Api\Billing::isFree($plan) && $company->is_trial !== 'on' && ! \App\Api\Billing::expired($company);
    }

    public function plans(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $plans = DB::table('plans')->where(fn ($w) => $w->whereNull('is_plan_enable')->orWhere('is_plan_enable', 'on'))
            ->orderBy('price')->get()->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'price' => (float) $p->price,
                'yearlyPrice' => (float) ($p->yearly_price ?? 0),
                'duration' => $p->duration,
                'description' => $p->description,
                'employees' => (int) $p->max_employees,
                'seats' => (int) $p->max_users,
                'storage' => (float) $p->storage_limit,
                'trialDays' => $p->is_trial === 'on' ? (int) $p->trial_day : 0,
                'isDefault' => (bool) $p->is_default,
            ]);

        $current = null;
        if ($ctx->companyId) {
            $company = DB::table('users')->find($ctx->companyId);
            $current = [
                'planId' => $company->plan_id,
                'expires' => $company->plan_expire_date,
                'usage' => [
                    'employees' => DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->count(),
                    'seats' => \App\Api\Billing::seatCount($ctx->companyId),
                    'storage' => round((float) DB::table('media')->whereIn('created_by', $ctx->companyUserIds)->sum('size') / 1073741824, 2),
                ],
                'pendingRequest' => DB::table('plan_requests')->where('user_id', $ctx->companyId)->where('status', 'pending')->value('plan_id'),
                'trialUsed' => $company->is_trial === 'on' || $company->is_trial === '1' || (bool) $company->trial_expire_date,
                'trialEnds' => $company->trial_expire_date,
                // QA M1-B8: no trial offer once a paid, unexpired plan is active
                'canTrial' => $ctx->tier === 'company' && ! $this->onPaidPlan($company),
                'expired' => \App\Api\Billing::expired($company),
            ];
        }

        return response()->json(['plans' => $plans, 'current' => $current]);
    }

    // ------------------------------------------------------------------ settings

    private function settingsOwner(ApiContext $ctx): int
    {
        return $ctx->companyId ?? $ctx->user->id;
    }

    public function settings(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $raw = DB::table('settings')->where('user_id', $this->settingsOwner($ctx))->where('key', 'spa_settings')->value('value');

        return response()->json(['settings' => $raw ? json_decode($raw, true) : (object) []]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if ($ctx->isEmployee()) {
            throw new HttpException(403, 'Only administrators can change settings.');
        }
        $data = $request->validate(['settings' => 'required|array']);
        foreach ($data['settings'] as $section => $values) {
            if (! is_array($values)) {
                throw ValidationException::withMessages(['settings' => "Section '{$section}' must be an object."]);
            }
            foreach ($values as $value) {
                if (! is_scalar($value) && $value !== null) {
                    throw ValidationException::withMessages(['settings' => 'Setting values must be text, numbers or booleans.']);
                }
            }
        }

        $owner = $this->settingsOwner($ctx);
        $updated = DB::table('settings')->where('user_id', $owner)->where('key', 'spa_settings')
            ->update(['value' => json_encode($data['settings']), 'updated_at' => now()]);
        if (! $updated) {
            DB::table('settings')->insert(['user_id' => $owner, 'key' => 'spa_settings', 'value' => json_encode($data['settings']), 'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['settings' => $data['settings']]);
    }

    // ------------------------------------------------------------------ calendar

    public function calendar(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? $request->query('month') : now()->format('Y-m');
        $start = Carbon::parse("{$month}-01")->startOfMonth()->subDays(7)->toDateString();
        $end = Carbon::parse("{$month}-01")->endOfMonth()->addDays(7)->toDateString();
        $emp = $ctx->isEmployee();
        if ($emp && ! $ctx->can(\App\Api\PermissionMap::PAGES['calendar'])) {
            throw new HttpException(403, 'Your role does not include the calendar.');
        }
        // employees: each kind of event follows the Employee role (module read permission);
        // own rows only unless the role reads company-wide (manage-any-x)
        $show = fn (string $module) => ! $emp || $this->canRead($ctx, $module);
        $wide = fn (string $module) => \App\Api\ModuleEngine::make($ctx, $module)->employeeWide();
        $self = fn (Builder $q, string $col) => $emp && ! $wide('leave') ? $q->where($col, $ctx->user->id) : $q;
        $events = [];

        foreach ($show('holidays') ? $this->tenant(DB::table('holidays as t'), $ctx)->whereBetween('t.start_date', [$start, $end])->get() : [] as $h) {
            $events[] = ['date' => $h->start_date, 'title' => $h->name, 'kind' => 'holiday', 'meta' => (string) $h->category];
        }
        $leave = ! $show('leave') ? [] : $self($this->tenant(DB::table('leave_applications as t'), $ctx), 't.employee_id')
            ->join('users as u', 'u.id', '=', 't.employee_id')->leftJoin('leave_types as lt', 'lt.id', '=', 't.leave_type_id')
            ->where('t.start_date', '<=', $end)->where('t.end_date', '>=', $start)->whereIn('t.status', ['approved', 'pending'])
            ->get(['t.start_date', 'u.name', 'lt.name as type', 't.total_days', 't.status']);
        foreach ($leave as $l) {
            $events[] = ['date' => $l->start_date, 'title' => "{$l->name} · {$l->type}", 'kind' => 'leave', 'meta' => "{$l->total_days} day(s) · {$l->status}"];
        }
        if (! $emp || $this->canRead($ctx, 'interviews')) {
            $interviews = $this->tenant(DB::table('interviews as t'), $ctx)->leftJoin('candidates as c', 'c.id', '=', 't.candidate_id')
                ->whereBetween('t.scheduled_date', [$start, $end])->whereNull('t.deleted_at')
                ->get(['t.scheduled_date', 't.scheduled_time', 'c.first_name', 'c.last_name', 't.round_name']);
            foreach ($interviews as $i) {
                $events[] = ['date' => $i->scheduled_date, 'title' => trim("{$i->first_name} {$i->last_name}"), 'kind' => 'interview', 'meta' => trim(substr((string) $i->scheduled_time, 0, 5) . ' ' . $i->round_name)];
            }
        }
        $sessions = ! $show('trainingSessions') ? [] : $this->tenant(DB::table('training_sessions as t'), $ctx)->leftJoin('training_programs as p', 'p.id', '=', 't.training_program_id')
            ->whereBetween(DB::raw('t.start_date::date'), [$start, $end])->get(['t.start_date', 'p.name', 't.location']);
        foreach ($sessions as $s) {
            $events[] = ['date' => substr($s->start_date, 0, 10), 'title' => (string) $s->name, 'kind' => 'training', 'meta' => (string) $s->location];
        }
        // QA M11-W4: recurring meetings appear on every occurrence; QA M11-W11: employees see only their meetings
        $meetings = $this->tenant(DB::table('meetings as t'), $ctx)->where('t.meeting_date', '<=', $end)
            ->where(fn ($w) => $w->where('t.meeting_date', '>=', $start)
                ->orWhere(fn ($r) => $r->whereIn('t.recurrence', ['Daily', 'Weekly', 'Monthly'])
                    ->where(fn ($u) => $u->whereNull('t.recurrence_end_date')->orWhere('t.recurrence_end_date', '>=', $start))));
        if ($emp && ! $show('meetings')) {
            $meetings->whereRaw('false');
        } elseif ($emp && ! $wide('meetings')) {
            $uid = (int) $ctx->user->id;
            $meetings->where(fn ($w) => $w->where('t.organizer_id', $uid)
                ->orWhereExists(fn ($x) => $x->from('meeting_attendees as a')->whereColumn('a.meeting_id', 't.id')->where('a.user_id', $uid)));
        }
        foreach ($meetings->get(['t.meeting_date', 't.title', 't.start_time', 't.recurrence', 't.recurrence_end_date']) as $m) {
            $meta = substr((string) $m->start_time, 0, 5);
            $step = ['Daily' => '+1 day', 'Weekly' => '+1 week', 'Monthly' => '+1 month'][$m->recurrence] ?? null;
            $until = min($end, $m->recurrence_end_date ? substr((string) $m->recurrence_end_date, 0, 10) : $end);
            $day = Carbon::parse($m->meeting_date);
            for ($i = 0; $i < 400 && $day->toDateString() <= ($step ? $until : $end); $i++) {
                if ($day->toDateString() >= $start) {
                    $events[] = ['date' => $day->toDateString(), 'title' => $m->title, 'kind' => 'meeting', 'meta' => $meta . ($step ? ' · ' . strtolower($m->recurrence) : '')];
                }
                if (! $step) {
                    break;
                }
                $day = $day->modify($step);
            }
        }

        usort($events, fn ($a, $b) => strcmp($a['date'], $b['date']));

        return response()->json(['month' => $month, 'events' => $events]);
    }

    // ------------------------------------------------------------------ super admin

    public function adminOverview(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if (! $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
        $companies = DB::table('users')->where('type', 'company');
        $revenue = DB::table('plan_orders')->where('status', 'approved');
        $months = [];
        $mrr = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = now()->subMonthsNoOverflow($i);
            $months[] = $m->format('M');
            $mrr[] = (float) (clone $revenue)->whereBetween('ordered_at', [$m->copy()->startOfMonth(), $m->copy()->endOfMonth()])->sum('final_price');
        }

        return response()->json([
            'companies' => (clone $companies)->count(),
            'activeCompanies' => (clone $companies)->where('status', 'active')->count(),
            'newCompaniesThisMonth' => (clone $companies)->where('created_at', '>=', now()->startOfMonth())->count(),
            'employees' => DB::table('employees')->count(),
            'revenue' => (float) (clone $revenue)->sum('final_price'),
            'pendingPlanRequests' => DB::table('plan_requests')->where('status', 'pending')->count(),
            'pendingOrders' => DB::table('plan_orders')->where('status', 'pending')->count(),
            'revenueTrend' => ['labels' => $months, 'data' => $mrr],
            'planMix' => DB::table('users as u')->join('plans as p', 'p.id', '=', 'u.plan_id')->where('u.type', 'company')
                ->selectRaw('p.name, count(*) as c')->groupBy('p.name')->pluck('c', 'p.name'),
        ]);
    }
}
