<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        // the platform never sees client rows (aggregates for the super admin come from adminOverview)
        return $ctx->isSuperAdmin() ? $q->whereRaw('1 = 0') : $q->whereIn("{$a}.created_by", $ctx->companyUserIds);
    }

    // ------------------------------------------------------------------ announcements (Phase 2 #0011)

    /**
     * Announcements the caller should see right now: their company's, started, not ended; for a
     * person with an employee profile only company-wide ones or those aimed at their department
     * or branch. The super admin sees none (client confidentiality).
     */
    private function visibleAnnouncements(ApiContext $ctx): Builder
    {
        $today = now()->toDateString();
        $q = $this->tenant(DB::table('announcements as a'), $ctx, 'a')
            ->where('a.start_date', '<=', $today)
            ->where(fn ($w) => $w->whereNull('a.end_date')->orWhere('a.end_date', '>=', $today));
        $ownEmployee = DB::table('employees')->where('user_id', $ctx->user->id)->first();
        if ($ownEmployee) {
            $deptId = $ownEmployee->department_id;
            $branchId = $ownEmployee->branch_id;
            $q->where(function ($w) use ($deptId, $branchId) {
                $w->where('a.is_company_wide', true)
                    ->orWhereExists(fn ($x) => $x->from('announcement_department as ad')->whereColumn('ad.announcement_id', 'a.id')->where('ad.department_id', $deptId))
                    ->orWhereExists(fn ($x) => $x->from('announcement_branch as ab')->whereColumn('ab.announcement_id', 'a.id')->where('ab.branch_id', $branchId));
            });
        }

        return $q;
    }

    /** POST /announcements/{id}/read — the caller opened an announcement (dashboard unread badge). */
    public function readAnnouncement(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        if (! $this->visibleAnnouncements($ctx)->where('a.id', $id)->exists()) {
            throw new HttpException(404, 'Announcement not found.');
        }
        $seen = DB::table('announcement_views')->where('announcement_id', $id)->where('employee_id', $ctx->user->id)->exists();
        if (! $seen) {
            DB::table('announcement_views')->insert([
                'announcement_id' => $id, 'employee_id' => $ctx->user->id,
                'viewed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $unread = $this->visibleAnnouncements($ctx)
            ->whereNotExists(fn ($x) => $x->from('announcement_views as v')->whereColumn('v.announcement_id', 'a.id')->where('v.employee_id', $ctx->user->id))
            ->count();

        return response()->json(['read' => true, 'unreadAnnouncements' => $unread]);
    }

    /** GET /celebrations — birthdays and work anniversaries for the Overview / mobile Today (Phase 2 row 145). */
    public function celebrations(Request $request): JsonResponse
    {
        $days = max(0, min(30, (int) $request->query('days', 7)));

        return response()->json(\App\Api\Celebrations::forViewer($this->ctx($request), $days));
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

        // ---- widgets: birthdays in the next 30 days, colleagues on leave today, published announcements
        $birthdays = [];
        $people = (clone $employees)->leftJoin('departments as d', 'd.id', '=', 't.department_id')
            ->whereNotNull('t.date_of_birth')
            ->get(['t.id', 'u.name', 'u.avatar', 't.date_of_birth', 'd.name as department']);
        foreach ($people as $p) {
            $next = Carbon::parse($p->date_of_birth)->year((int) now()->year)->startOfDay();
            if ($next->lt(now()->startOfDay())) {
                $next = $next->addYear();
            }
            $days = (int) now()->startOfDay()->diffInDays($next);
            if ($days <= 30) {
                $birthdays[] = [
                    'id' => (string) $p->id,
                    'name' => (string) $p->name,
                    'avatar' => $p->avatar,
                    'department' => $p->department,
                    'date' => $next->toDateString(),
                    'label' => $days === 0 ? 'Today' : $next->format('M j'),
                    'daysAway' => $days,
                    'isToday' => $days === 0,
                ];
            }
        }
        usort($birthdays, fn ($a, $b) => $a['daysAway'] <=> $b['daysAway']);

        // work anniversaries in the next 30 days (1 year or more)
        $anniversaries = [];
        $tenured = (clone $employees)->whereNotNull('t.date_of_joining')
            ->get(['t.id', 'u.name', 'u.avatar', 't.date_of_joining']);
        foreach ($tenured as $p) {
            $joined = Carbon::parse($p->date_of_joining);
            $next = $joined->copy()->year((int) now()->year)->startOfDay();
            if ($next->lt(now()->startOfDay())) {
                $next = $next->addYear();
            }
            $years = $next->year - $joined->year;
            $days = (int) now()->startOfDay()->diffInDays($next);
            if ($years >= 1 && $days <= 30) {
                $anniversaries[] = [
                    'id' => (string) $p->id,
                    'name' => (string) $p->name,
                    'avatar' => $p->avatar,
                    'kind' => 'anniversary',
                    'date' => $next->toDateString(),
                    'label' => $days === 0 ? 'Today' : $next->format('M j'),
                    'years' => $years,
                    'daysAway' => $days,
                    'isToday' => $days === 0,
                ];
            }
        }
        usort($anniversaries, fn ($a, $b) => $a['daysAway'] <=> $b['daysAway']);

        $colleaguesOnLeave = DB::table('leave_applications as l')
            ->join('users as u', 'u.id', '=', 'l.employee_id')
            ->leftJoin('leave_types as lt', 'lt.id', '=', 'l.leave_type_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'l.employee_id')
            ->whereIn('l.employee_id', $userIds)->where('l.status', 'approved')
            ->where('l.start_date', '<=', $today)->where('l.end_date', '>=', $today)
            ->orderBy('l.end_date')
            ->get(['l.employee_id', 'u.name', 'u.avatar', 'lt.name as type', 'l.end_date', 'l.total_days', 'e.department_id'])
            ->map(fn ($r) => [
                'id' => (string) $r->employee_id,
                'name' => (string) $r->name,
                'avatar' => $r->avatar,
                'type' => $r->type ?? 'Leave',
                'until' => Carbon::parse($r->end_date)->format('M j'),
                'isToday' => Carbon::parse($r->end_date)->isToday(),
            ])->values();

        // Phase 2 #0011: the Overview shows the caller's current announcements (unread first)
        $announcementQuery = $this->visibleAnnouncements($ctx);
        $publishedIds = (clone $announcementQuery)->pluck('a.id');
        $readIds = DB::table('announcement_views')->where('employee_id', $ctx->user->id)
            ->whereIn('announcement_id', $publishedIds)->distinct()->pluck('announcement_id')->map(fn ($v) => (int) $v)->all();
        $announcements = $announcementQuery
            ->orderByRaw('case when exists (select 1 from announcement_views v where v.announcement_id = a.id and v.employee_id = ?) then 1 else 0 end', [$ctx->user->id])
            ->orderByDesc('a.is_high_priority')->orderByDesc('a.start_date')->orderByDesc('a.id')
            ->limit(5)
            ->get(['a.id', 'a.title', 'a.category', 'a.description', 'a.content', 'a.start_date', 'a.end_date', 'a.is_high_priority'])
            ->map(fn ($a) => [
                'id' => (string) $a->id,
                'title' => (string) $a->title,
                'category' => (string) $a->category,
                'excerpt' => Str::limit((string) ($a->description ?: $a->content), 110),
                'body' => (string) $a->content,
                'date' => Carbon::parse($a->start_date)->format('M j'),
                'until' => $a->end_date ? Carbon::parse($a->end_date)->format('M j, Y') : null,
                'priority' => (bool) $a->is_high_priority,
                'read' => in_array((int) $a->id, $readIds, true),
            ]);
        $unreadAnnouncements = max(0, $publishedIds->count() - count($readIds));
        $totalAnnouncements = $publishedIds->count();

        // everything the approver acts on: leave, WFH and regularisations still pending
        $pendingApprovals = 0;
        foreach (['leave_applications', 'wfh_application', 'attendance_regularizations'] as $table) {
            $pendingApprovals += DB::table($table)->whereIn('employee_id', $userIds)->where('status', 'pending')->count();
        }
        $myPendingLeaves = 0;
        foreach (['leave_applications', 'wfh_application', 'attendance_regularizations'] as $table) {
            $myPendingLeaves += DB::table($table)->where('employee_id', $ctx->user->id)->where('status', 'pending')->count();
        }

        // Employees only ever see their own numbers: no company headcount, pulse, charts or
        // colleagues' leave. Birthdays/anniversaries and announcements stay (company-wide by nature).
        if ($ctx->isEmployee()) {
            $uid = $ctx->user->id;
            $monthStart = now()->startOfMonth()->toDateString();
            $mine = DB::table('attendance_records')->where('employee_id', $uid)->whereBetween('date', [$monthStart, $today]);
            $present = (clone $mine)->whereIn('status', ['present', 'wfh', 'half_day'])->count();
            $myLate = (clone $mine)->where('is_late', true)->count();
            $myLeave = (clone $mine)->where('status', 'on_leave')->count();
            $workdays = 0;
            for ($d = now()->startOfMonth(); $d->lte(now()); $d->addDay()) {
                $workdays += $d->isWeekend() ? 0 : 1;
            }
            $myAbsent = max(0, $workdays - $present - $myLeave);

            return response()->json([
                'pulse' => [
                    'rate' => $workdays > 0 ? round(min(100, $present / $workdays * 100), 1) : 0.0,
                    'checkedIn' => $present, 'total' => $workdays, 'late' => $myLate, 'onLeave' => $myLeave, 'absent' => $myAbsent,
                ],
                'birthdays' => $birthdays,
                'anniversaries' => $anniversaries,
                'onLeaveToday' => [],
                'announcements' => $announcements,
                'unreadAnnouncements' => $unreadAnnouncements,
                'totalAnnouncements' => $totalAnnouncements,
                'pendingApprovals' => 0,
                'myPendingLeaves' => $myPendingLeaves,
                'kpis' => [
                    ['label' => 'Days present', 'value' => (string) $present, 'delta' => "of {$workdays} working days", 'tone' => 'up', 'note' => 'this month', 'icon' => 'check'],
                    ['label' => 'Late arrivals', 'value' => (string) $myLate, 'delta' => 'this month', 'tone' => $myLate ? 'down' : 'up', 'note' => 'this month', 'icon' => 'clock'],
                    ['label' => 'Leave days', 'value' => (string) $myLeave, 'delta' => 'this month', 'tone' => 'down', 'note' => 'approved leave', 'icon' => 'leave'],
                    ['label' => 'Pending requests', 'value' => (string) $myPendingLeaves, 'delta' => 'awaiting approval', 'tone' => 'up', 'note' => 'leave, WFH, regularisation', 'icon' => 'briefcase'],
                ],
                'growth' => ['labels' => [], 'data' => []],
                'departments' => ['labels' => [], 'data' => []],
                'tenure' => ['labels' => [], 'exits' => []],
                'leaveBalance' => $this->leaveBalanceFor($uid),
            ]);
        }

        return response()->json([
            'pulse' => compact('rate', 'checkedIn', 'total', 'late', 'onLeave', 'absent'),
            'birthdays' => $birthdays,
            'anniversaries' => $anniversaries,
            'onLeaveToday' => $colleaguesOnLeave,
            'announcements' => $announcements,
            'unreadAnnouncements' => $unreadAnnouncements,
            'totalAnnouncements' => $totalAnnouncements,
            'pendingApprovals' => $pendingApprovals,
            'myPendingLeaves' => $myPendingLeaves,
            'kpis' => [
                ['label' => 'Total employees', 'value' => (string) $total, 'delta' => sprintf('%+.1f%% vs last month', $growthPct), 'tone' => $growthPct >= 0 ? 'up' : 'down', 'note' => 'vs last month', 'icon' => 'users'],
                ['label' => 'Present today', 'value' => (string) $checkedIn, 'delta' => "{$rate}% rate", 'tone' => 'up', 'note' => 'check-in rate', 'icon' => 'check'],
                ['label' => 'On leave', 'value' => (string) $onLeave, 'delta' => $leaveDepts . ' department' . ($leaveDepts === 1 ? '' : 's'), 'tone' => 'down', 'note' => 'approved leave today', 'icon' => 'leave'],
                ['label' => 'Open roles', 'value' => (string) $openRoles, 'delta' => "{$offersOut} offers out", 'tone' => 'up', 'note' => 'published postings', 'icon' => 'briefcase'],
            ],
            'growth' => ['labels' => $labels, 'data' => $growth],
            'departments' => ['labels' => $departments->pluck('name'), 'data' => $departments->pluck('c')->map(fn ($c) => (int) $c)],
            'tenure' => ['labels' => array_keys($buckets), 'exits' => array_values($buckets)],
            'leaveBalance' => $this->leaveBalanceFor($ctx->user->id),
        ]);
    }

    private function leaveBalanceFor(int $userId)
    {
        return DB::table('leave_balances as b')->join('leave_types as lt', 'lt.id', '=', 'b.leave_type_id')
            ->where('b.employee_id', $userId)->where('b.year', (int) date('Y'))
            ->get(['lt.name as type', 'b.remaining_days as left', 'b.allocated_days as total', 'b.used_days as used'])
            ->map(fn ($r) => [
                'type' => $r->type,
                'left' => (float) $r->left,
                'used' => (float) $r->used,
                'total' => (float) $r->total,
            ]);
    }

    // ------------------------------------------------------------------ attendance

    public function today(Request $request): JsonResponse
    {
        $user = $request->user();
        $record = DB::table('attendance_records')->where('employee_id', $user->id)->where('date', now()->toDateString())->first();
        if ($record) {
            $record = $this->nameMissingLocations($record);
        }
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
            // company owners / super admins have no employee profile and never clock in
            'canClock' => self::hasEmployeeProfile($user),
        ]);
    }

    private static function hasEmployeeProfile($user): bool
    {
        // Attendance is gated by an actual employee profile, not by the role name: an HR user who
        // is also an employee can clock in, an HR user without a profile cannot (and is never
        // shown an enabled clock button). Company owners / super admins have no profile.
        return \App\Api\ActiveRole::hasEmployeeProfile($user);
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
        $user = $request->user();
        if (! self::hasEmployeeProfile($user)) {
            throw new HttpException(403, 'Attendance is recorded for employees only.');
        }
        $today = now()->toDateString();
        $existing = DB::table('attendance_records')->where('employee_id', $user->id)->where('date', $today)->first();
        if ($existing && $existing->clock_in) {
            throw ValidationException::withMessages(['clock' => 'You are already clocked in today.']);
        }

        $emp = DB::table('employees')->where('user_id', $user->id)->first();
        $attendanceReady = \App\Api\Attendance::ready();
        // the day's roster shift wins over the default shift; a locked month or a geofence can refuse the punch
        $shift = $attendanceReady ? \App\Api\Attendance::shiftFor((int) $user->id, $today)
            : ($emp?->shift_id ? DB::table('shifts')->find($emp->shift_id) : null);
        $geo = ['off', null];
        if ($attendanceReady) {
            \App\Api\Attendance::assertOpen(\App\Api\Attendance::companyOf((int) $user->id), $today, 'clock');
            $geo = \App\Api\Attendance::geofence((int) $user->id, isset($loc['latitude']) ? (float) $loc['latitude'] : null, isset($loc['longitude']) ? (float) $loc['longitude'] : null);
        }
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
            'clock_in_location' => self::placeName($loc),
            'updated_at' => $now,
        ];
        if ($attendanceReady) {
            $row['shift_id'] = $shift->id ?? ($emp->shift_id ?? null);
            $row += ['punch_source' => 'web', 'geo_status' => $geo[0] === 'off' ? null : $geo[0],
                'geo_distance_m' => $geo[1], 'late_minutes' => \App\Api\Attendance::lateMinutes($shift, $today, $now->format('H:i:s'))];
        }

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
            'clock_out_location' => self::placeName($loc),
            'updated_at' => $now,
        ]);

        return response()->json(['record' => $this->attendanceRow(DB::table('attendance_records')->find($record->id))]);
    }

    /** Readable place for a punch: the geocoded name, else what the client sent (coordinates). */
    private static function placeName(array $loc): ?string
    {
        if (isset($loc['latitude'], $loc['longitude'])) {
            $name = \App\Api\ReverseGeocoder::name((float) $loc['latitude'], (float) $loc['longitude']);
            if ($name) {
                return $name;
            }
        }

        return $loc['location'] ?? null;
    }

    /** True when a stored location is empty or only "lat, lng" (no place name yet). */
    private static function needsName(?string $location): bool
    {
        return $location === null || $location === '' || preg_match('/^-?\d+(\.\d+)?,\s*-?\d+(\.\d+)?/', $location) === 1;
    }

    /** Fill in place names for today's punches saved before geocoding existed (or when it failed). */
    private function nameMissingLocations(object $record): object
    {
        $patch = [];
        foreach (['in', 'out'] as $kind) {
            $lat = $record->{"clock_{$kind}_latitude"} ?? null;
            $lng = $record->{"clock_{$kind}_longitude"} ?? null;
            if ($lat !== null && $lng !== null && self::needsName($record->{"clock_{$kind}_location"} ?? null)) {
                $name = \App\Api\ReverseGeocoder::name((float) $lat, (float) $lng);
                if ($name) {
                    $patch["clock_{$kind}_location"] = $name;
                }
            }
        }
        if ($patch) {
            DB::table('attendance_records')->where('id', $record->id)->update($patch);
            foreach ($patch as $column => $value) {
                $record->{$column} = $value;
            }
        }

        return $record;
    }

    private function attendanceRow(object $r): array
    {
        return [
            'id' => (string) $r->id,
            'date' => substr($r->date, 0, 10),
            'checkIn' => $r->clock_in ? substr($r->clock_in, 0, 5) : null,
            'checkOut' => $r->clock_out ? substr($r->clock_out, 0, 5) : null,
            // absolute timestamps so a phone in another timezone still counts the right hours
            'checkInAt' => $r->clock_in ? Carbon::parse(substr($r->date, 0, 10) . ' ' . $r->clock_in)->toIso8601String() : null,
            'checkOutAt' => $r->clock_out ? Carbon::parse(substr($r->date, 0, 10) . ' ' . $r->clock_out)->toIso8601String() : null,
            'hours' => $r->total_hours !== null ? (float) $r->total_hours : 0,
            'late' => (bool) $r->is_late,
            'status' => ucwords(str_replace('_', ' ', (string) $r->status)),
            // where the employee actually clocked in/out (captured by the mobile app)
            'checkInLocation' => $r->clock_in_location ?? null,
            'checkOutLocation' => $r->clock_out_location ?? null,
            'latitude' => $r->clock_in_latitude !== null ? (float) $r->clock_in_latitude : ($r->clock_out_latitude !== null ? (float) $r->clock_out_latitude : null),
            'longitude' => $r->clock_in_longitude !== null ? (float) $r->clock_in_longitude : ($r->clock_out_longitude !== null ? (float) $r->clock_out_longitude : null),
        ];
    }

    // ------------------------------------------------------------------ pay

    /**
     * The caller's own salary: monthly structure, annualised breakup and latest payslip.
     * Reads the real employee_salaries row (+ salary_components) and falls back to the most
     * recent payroll entry so the numbers always match payroll.
     *
     *   GET /pay/summary
     */
    public function paySummary(Request $request): JsonResponse
    {
        $user = $request->user();
        // statutory payroll: the approved salary revision and the latest processed entry
        if (\App\Api\Payroll::ready() && ($revision = \App\Api\PayrollEngine::revisionFor((int) $user->id, now()->toDateString()))) {
            return response()->json($this->revisionPaySummary((int) $user->id, $revision));
        }
        $salary = DB::table('employee_salaries')->where('employee_id', $user->id)
            ->where('is_active', true)->orderByDesc('id')->first();
        $entry = DB::table('payroll_entries')->where('employee_id', $user->id)->orderByDesc('id')->first();
        $payslip = DB::table('payslips')->where('employee_id', $user->id)->orderByDesc('id')->first();

        $basic = $salary ? (float) $salary->basic_salary : 0.0;

        // employee_salaries.components may hold ids, id→amount maps or component objects
        $rawComponents = $salary && $salary->components ? json_decode((string) $salary->components, true) : [];
        $ids = [];
        $overrides = [];
        foreach ((array) $rawComponents as $key => $value) {
            if (is_array($value)) {
                $id = $value['id'] ?? (is_numeric($key) ? $key : null);
                if ($id !== null) {
                    $ids[] = (int) $id;
                    if (isset($value['amount'])) {
                        $overrides[(int) $id] = (float) $value['amount'];
                    }
                }
            } elseif (is_numeric($value)) {
                $ids[] = (int) $value;
            } elseif (is_numeric($key)) {
                $ids[] = (int) $key;
                $overrides[(int) $key] = is_numeric($value) ? (float) $value : 0.0;
            }
        }
        $ids = array_values(array_unique($ids));

        $components = $ids ? DB::table('salary_components')->whereIn('id', $ids)->where('status', 'active')->get() : collect();
        $amountOf = function ($row) use ($basic, $overrides): float {
            if (isset($overrides[$row->id])) {
                return round($overrides[$row->id], 2);
            }
            return $row->calculation_type === 'percentage'
                ? round($basic * (float) $row->percentage_of_basic / 100, 2)
                : round((float) $row->default_amount, 2);
        };

        $earnings = [];
        $deductions = [];
        $perks = 0.0;
        $taxable = 0.0;
        foreach ($components as $row) {
            $amount = $amountOf($row);
            if ($row->type === 'deduction') {
                $deductions[] = ['name' => (string) $row->name, 'amount' => $amount, 'annual' => round($amount * 12, 2)];
            } else {
                $earnings[] = ['name' => (string) $row->name, 'amount' => $amount, 'annual' => round($amount * 12, 2)];
                if ($row->is_taxable) {
                    $taxable += $amount;
                } else {
                    $perks += $amount;
                }
            }
        }
        usort($earnings, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        // no structure but a processed payroll entry: reuse the stored earnings breakdown
        if (empty($earnings) && $entry && $entry->earnings_breakdown) {
            $stored = json_decode((string) $entry->earnings_breakdown, true) ?: [];
            foreach ($stored as $name => $value) {
                $amount = (float) $value;
                if ($name === 'Basic Salary' || (float) $basic > 0 && $amount === (float) $basic) {
                    continue;
                }
                $earnings[] = ['name' => (string) $name, 'amount' => $amount, 'annual' => round($amount * 12, 2)];
                $taxable += $amount;
            }
            usort($earnings, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        }
        if ($basic <= 0 && $entry) {
            $basic = (float) $entry->basic_salary;
        }

        $bonus = $entry ? round((float) $entry->overtime_amount, 2) : 0.0;
        $regular = round($basic + $taxable, 2);
        $grossMonthly = round($regular + $perks + $bonus, 2);
        $deductionsMonthly = round(array_sum(array_column($deductions, 'amount')), 2);
        $netMonthly = round($grossMonthly - $deductionsMonthly, 2);

        $breakdown = [];
        if ($grossMonthly > 0) {
            $rows = array_merge([['name' => 'Basic', 'amount' => round($basic, 2), 'annual' => round($basic * 12, 2)]], $earnings);
            $annualTotal = array_sum(array_column($rows, 'annual')) ?: 1;
            foreach ($rows as $row) {
                $row['percent'] = round($row['annual'] / $annualTotal * 100, 1);
                $breakdown[] = $row;
            }
            if ($perks > 0) {
                $breakdown[] = [
                    'name' => 'Perks',
                    'amount' => round($perks, 2),
                    'annual' => round($perks * 12, 2),
                    'percent' => round($perks * 12 / $annualTotal * 100, 1),
                ];
            }
        }

        return response()->json([
            'currency' => 'INR',
            'hasSalary' => $grossMonthly > 0,
            'monthly' => [
                'basic' => round($basic, 2),
                'regular' => $regular,
                'bonus' => $bonus,
                'perks' => round($perks, 2),
                'others' => 0.0,
                'gross' => $grossMonthly,
                'deductions' => $deductionsMonthly,
                'net' => $netMonthly,
            ],
            'annual' => [
                'gross' => round($grossMonthly * 12, 2),
                'deductions' => round($deductionsMonthly * 12, 2),
                'net' => round($netMonthly * 12, 2),
            ],
            'breakdown' => $breakdown,
            'deductions' => $deductions,
            'latestPayslip' => $payslip ? [
                'id' => (string) $payslip->id,
                'number' => (string) $payslip->payslip_number,
                'period' => Carbon::parse($payslip->pay_period_start)->format('M Y'),
                'from' => Carbon::parse($payslip->pay_period_start)->format('M j'),
                'to' => Carbon::parse($payslip->pay_period_end)->format('M j'),
                'status' => ucfirst((string) $payslip->status),
            ] : null,
        ]);
    }

    /**
     * Same shape as paySummary() for employees on a salary revision: earnings from the approved
     * CTC breakdown; PF, ESIC, PT, LWF, TDS and other deductions from the latest processed payroll
     * entry (or the structure's own deductions when payroll has not run yet).
     */
    private function revisionPaySummary(int $userId, object $revision): array
    {
        $lines = json_decode((string) $revision->breakdown, true) ?: [];
        $entry = DB::table('payroll_entries as pe')->join('payroll_runs as r', 'r.id', '=', 'pe.payroll_run_id')
            ->where('pe.employee_id', $userId)->where('pe.engine', 2)->where('r.run_type', 'regular')
            ->whereNotIn('r.status', ['draft', 'cancelled'])->orderByDesc('r.pay_period_start')->first(['pe.*']);
        $payslip = DB::table('payslips')->where('employee_id', $userId)->orderByDesc('id')->first();
        $basic = 0.0;
        $taxable = 0.0;
        $perks = 0.0;
        $earnings = [];
        $deductions = [];
        foreach ($lines as $l) {
            $amount = round((float) $l['monthly'], 2);
            if ($l['kind'] === 'deduction') {
                $deductions[] = ['name' => $l['name'], 'amount' => $amount, 'annual' => round($amount * 12, 2)];
                continue;
            }
            if (($l['code'] ?? '') === 'BASIC') {
                $basic = $amount;
                continue;
            }
            $earnings[] = ['name' => $l['name'], 'amount' => $amount, 'annual' => round($amount * 12, 2)];
            ($l['taxable'] ?? true) ? $taxable += $amount : $perks += $amount;
        }
        if ($entry) {
            $deductions = [];   // payroll has the real figures
            foreach (['Provident Fund' => $entry->pf_employee, 'ESIC' => $entry->esic_employee, 'Professional Tax' => $entry->pt,
                'Labour Welfare Fund' => $entry->lwf_employee, 'Income Tax (TDS)' => $entry->tds, 'Loan recovery' => $entry->loan_recovery,
                'Other deductions' => $entry->other_deductions] as $name => $value) {
                if ((float) $value > 0) {
                    $deductions[] = ['name' => $name, 'amount' => round((float) $value, 2), 'annual' => round((float) $value * 12, 2)];
                }
            }
        }
        usort($earnings, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        $regular = round($basic + $taxable, 2);
        $gross = round($regular + $perks, 2);
        $deductionsMonthly = round(array_sum(array_column($deductions, 'amount')), 2);
        // recurring take-home: the entry's net_pay also carries one-time bonus / arrears, which must not be annualised
        $net = round($gross - $deductionsMonthly, 2);
        $rows = array_merge([['name' => 'Basic', 'amount' => $basic, 'annual' => round($basic * 12, 2)]], $earnings);
        $annualTotal = array_sum(array_column($rows, 'annual')) ?: 1;
        $breakdown = array_map(fn ($row) => $row + ['percent' => round($row['annual'] / $annualTotal * 100, 1)], $rows);

        return [
            'currency' => 'INR',
            'hasSalary' => $gross > 0,
            'annualCtc' => round((float) $revision->annual_ctc, 2),
            'effectiveFrom' => $revision->effective_from,
            'monthly' => ['basic' => $basic, 'regular' => $regular, 'bonus' => $entry ? round((float) $entry->adjustments, 2) : 0.0, 'perks' => round($perks, 2),
                'others' => 0.0, 'gross' => $gross, 'deductions' => $deductionsMonthly, 'net' => $net],
            'annual' => ['gross' => round($gross * 12, 2), 'deductions' => round($deductionsMonthly * 12, 2), 'net' => round($net * 12, 2)],
            'breakdown' => $breakdown,
            'deductions' => $deductions,
            'latestPayslip' => $payslip ? [
                'id' => (string) $payslip->id, 'number' => (string) $payslip->payslip_number,
                'period' => Carbon::parse($payslip->pay_period_start)->format('M Y'), 'from' => Carbon::parse($payslip->pay_period_start)->format('M j'),
                'to' => Carbon::parse($payslip->pay_period_end)->format('M j'), 'status' => ucfirst((string) $payslip->status),
            ] : null,
        ];
    }

    // ------------------------------------------------------------------ plans

    public function plans(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $plans = DB::table('plans')->where(fn ($w) => $w->whereNull('is_plan_enable')->orWhere('is_plan_enable', 'on'))
            ->orderBy('sort_order')->orderBy('price')->get()->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'price' => (float) $p->price,
                'quarterlyPrice' => \App\Api\Subscriptions::priceFor($p, 'quarterly'),
                'yearlyPrice' => \App\Api\Subscriptions::priceFor($p, 'yearly'),
                'enterprise' => (bool) ($p->is_enterprise ?? false),
                'modules' => $p->modules ? array_values(array_map(fn ($m) => \App\Api\Billing::MODULE_GROUPS[$m] ?? $m, json_decode($p->modules, true) ?: [])) : null,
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
                    'seats' => DB::table('users')->where('created_by', $ctx->companyId)->where('type', '!=', 'employee')->count(),
                    'storage' => round((float) DB::table('media')->whereIn('created_by', $ctx->companyUserIds)->sum('size') / 1073741824, 2),
                ],
                'pendingRequest' => DB::table('plan_requests')->where('user_id', $ctx->companyId)->where('status', 'pending')->value('plan_id'),
                'trialUsed' => $company->is_trial === 'on' || $company->is_trial === '1' || (bool) $company->trial_expire_date,
                'trialEnds' => $company->trial_expire_date,
                'canTrial' => $ctx->tier === 'company',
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
        $self = fn (Builder $q, string $col) => $ctx->isEmployee() ? $q->where($col, $ctx->user->id) : $q;
        // Phase 2: each kind of event only while its feature is switched on (plan, platform, Settings → Features)
        $on = fn (string $module) => \App\Api\Billing::planAllows($ctx->companyId, $module);
        $events = [];

        // Phase 2 #0005: an employee sees only the holidays mapped to them (legal entity / unit / branch / location)
        $mine = $ctx->isEmployee() && \App\Api\Holidays::ready()
            ? array_flip(array_map(fn ($h) => (int) $h->id, \App\Api\Holidays::applicable((int) $ctx->user->id, $start, $end, true)))
            : null;
        foreach (! $on('holidays') ? [] : $this->tenant(DB::table('holidays as t'), $ctx)->whereBetween('t.start_date', [$start, $end])->get() as $h) {
            if ($mine !== null && ! isset($mine[(int) $h->id])) {
                continue;
            }
            $events[] = ['date' => $h->start_date, 'title' => $h->name, 'kind' => 'holiday', 'meta' => (string) $h->category];
        }
        $leave = ! $on('leave') ? [] : $self($this->tenant(DB::table('leave_applications as t'), $ctx), 't.employee_id')
            ->join('users as u', 'u.id', '=', 't.employee_id')->leftJoin('leave_types as lt', 'lt.id', '=', 't.leave_type_id')
            ->where('t.start_date', '<=', $end)->where('t.end_date', '>=', $start)->whereIn('t.status', ['approved', 'pending'])
            ->get(['t.start_date', 'u.name', 'lt.name as type', 't.total_days', 't.status']);
        foreach ($leave as $l) {
            $events[] = ['date' => $l->start_date, 'title' => "{$l->name} · {$l->type}", 'kind' => 'leave', 'meta' => "{$l->total_days} day(s) · {$l->status}"];
        }
        if (! $ctx->isEmployee() && $on('interviews')) {
            $interviews = $this->tenant(DB::table('interviews as t'), $ctx)->leftJoin('candidates as c', 'c.id', '=', 't.candidate_id')
                ->whereBetween('t.scheduled_date', [$start, $end])->whereNull('t.deleted_at')
                ->get(['t.scheduled_date', 't.scheduled_time', 'c.first_name', 'c.last_name', 't.round_name']);
            foreach ($interviews as $i) {
                $events[] = ['date' => $i->scheduled_date, 'title' => trim("{$i->first_name} {$i->last_name}"), 'kind' => 'interview', 'meta' => trim(substr((string) $i->scheduled_time, 0, 5) . ' ' . $i->round_name)];
            }
        }
        $sessions = ! $on('trainingSessions') ? [] : $this->tenant(DB::table('training_sessions as t'), $ctx)->leftJoin('training_programs as p', 'p.id', '=', 't.training_program_id')
            ->whereBetween(DB::raw('t.start_date::date'), [$start, $end])->get(['t.start_date', 'p.name', 't.location']);
        foreach ($sessions as $s) {
            $events[] = ['date' => substr($s->start_date, 0, 10), 'title' => (string) $s->name, 'kind' => 'training', 'meta' => (string) $s->location];
        }
        $meetings = ! $on('meetings') ? [] : $this->tenant(DB::table('meetings as t'), $ctx)->whereBetween('t.meeting_date', [$start, $end])
            ->get(['t.meeting_date', 't.title', 't.start_time']);
        foreach ($meetings as $m) {
            $events[] = ['date' => $m->meeting_date, 'title' => $m->title, 'kind' => 'meeting', 'meta' => substr((string) $m->start_time, 0, 5)];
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
