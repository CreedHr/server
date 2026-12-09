<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\Attendance;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Http\Controllers\Controller;
use App\Api\SchemaCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Dashboard analytics (trend charts and report data for the overview page).
 *
 *   GET /dashboard/insights?months=3|6|12&department=&branch=
 *
 * Every section is computed only when the caller may read the underlying module, and only over
 * the people the caller can see (Attendance::scopeUsers: HR → company, manager → team, employee → self),
 * narrowed by the optional department / branch filters. Sections the caller may not see are omitted.
 */
class DashboardController extends Controller
{
    public function insights(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if (! $ctx->companyId || $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Dashboard analytics belong to a company account.');
        }
        $months = in_array((int) $request->query('months', 6), [3, 6, 12], true) ? (int) $request->query('months', 6) : 6;
        $users = $this->people($ctx, $request);
        $ids = $users ?: [0];
        $monthKeys = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $monthKeys[] = now()->startOfMonth()->subMonthsNoOverflow($i)->format('Y-m');
        }
        $from = $monthKeys[0] . '-01';
        $today = now()->toDateString();
        $label = fn (string $ym) => date('M y', strtotime($ym . '-01'));
        $hr = ! $ctx->isEmployee();

        $out = [
            'months' => $months,
            'labels' => array_map($label, $monthKeys),
            'monthKeys' => $monthKeys,
            'company' => DB::table('users')->where('id', $ctx->companyId)->value('name'),
            'generatedAt' => now()->toIso8601String(),
            'people' => count($users),
            'filters' => $this->filterOptions($ctx),
        ];

        // ---------------------------------------------------------------- attendance: last 30 days
        if ($this->can($ctx, 'attendance')) {
            $start = now()->subDays(29)->toDateString();
            $rows = DB::table('attendance_records')->whereIn('employee_id', $ids)->whereBetween('date', [$start, $today])
                ->selectRaw("date::date as d, sum(case when status in ('present','half_day','on_duty') or clock_in is not null then 1 else 0 end) as present,
                    sum(case when is_late then 1 else 0 end) as late, sum(case when status = 'absent' then 1 else 0 end) as absent,
                    sum(case when status in ('holiday','weekend') then 1 else 0 end) as off, avg(nullif(total_hours, 0)) as hours")
                ->groupByRaw('date::date')->get()->keyBy(fn ($r) => substr((string) $r->d, 0, 10));
            $days = [];
            $dates = [];
            $offDays = [];
            $present = [];
            $late = [];
            $hours = [];
            for ($i = 29; $i >= 0; $i--) {
                $d = now()->subDays($i)->toDateString();
                $r = $rows[$d] ?? null;
                $days[] = date('d M', strtotime($d));
                $dates[] = $d;
                // a weekend / holiday for most people (or a weekend with nothing recorded) is not a working day
                $offDays[] = $r ? (int) $r->off >= max(1, (int) $r->present) : in_array((int) date('N', strtotime($d)), [6, 7], true);
                $working = count($users) - (int) ($r->off ?? 0);
                $present[] = $r && $working > 0 ? round(min(100, (int) $r->present / $working * 100), 1) : null;
                $late[] = (int) ($r->late ?? 0);
                $hours[] = $r && $r->hours ? round((float) $r->hours, 1) : null;
            }
            $vals = array_values(array_filter($present, fn ($v) => $v !== null));
            $out['attendance'] = ['labels' => $days, 'dates' => $dates, 'offDay' => $offDays, 'presentRate' => $present, 'late' => $late, 'avgHours' => $hours,
                'average' => $vals ? round(array_sum($vals) / count($vals), 1) : null];
        }

        // ---------------------------------------------------------------- leave: days by type and by month
        if ($this->can($ctx, 'leave')) {
            $leaves = DB::table('leave_applications as l')->leftJoin('leave_types as t', 't.id', '=', 'l.leave_type_id')
                ->whereIn('l.employee_id', $ids)->where('l.status', 'approved')->where('l.start_date', '>=', $from)->where('l.start_date', '<=', $today)
                ->get(['l.start_date', 'l.total_days', 't.name as type']);
            $byType = [];
            $byMonth = array_fill_keys($monthKeys, 0.0);
            foreach ($leaves as $l) {
                $byType[$l->type ?: 'Other'] = ($byType[$l->type ?: 'Other'] ?? 0) + (float) $l->total_days;
                $k = substr((string) $l->start_date, 0, 7);
                if (isset($byMonth[$k])) {
                    $byMonth[$k] += (float) $l->total_days;
                }
            }
            arsort($byType);
            $out['leave'] = ['byType' => ['labels' => array_keys($byType), 'data' => array_map(fn ($v) => round($v, 1), array_values($byType))],
                'byMonth' => array_map(fn ($v) => round($v, 1), array_values($byMonth)), 'total' => round(array_sum($byType), 1)];
        }

        // ---------------------------------------------------------------- headcount flow: joiners vs exits
        if ($hr && $this->can($ctx, 'employees')) {
            $joins = array_fill_keys($monthKeys, 0);
            foreach (DB::table('employees')->whereIn('user_id', $ids)->where('date_of_joining', '>=', $from)->pluck('date_of_joining') as $d) {
                $k = substr((string) $d, 0, 7);
                if (isset($joins[$k])) {
                    $joins[$k]++;
                }
            }
            $exits = array_fill_keys($monthKeys, 0);
            if (SchemaCache::hasTable('separation_cases')) {
                $company = DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->pluck('user_id');
                $filtered = $request->filled('department') || $request->filled('branch')
                    ? DB::table('employees')->whereIn('user_id', $company)->when($request->filled('department'), fn ($q) => $q->where('department_id', (int) $request->query('department')))
                        ->when($request->filled('branch'), fn ($q) => $q->where('branch_id', (int) $request->query('branch')))->pluck('user_id')
                    : $company;
                foreach (DB::table('separation_cases')->whereIn('employee_id', $filtered)->whereNotIn('status', ['withdrawn', 'retained'])
                    ->whereBetween('last_working_day', [$from, $today])->pluck('last_working_day') as $d) {
                    $k = substr((string) $d, 0, 7);
                    if (isset($exits[$k])) {
                        $exits[$k]++;
                    }
                }
            }
            $headcount = [];
            foreach ($monthKeys as $k) {
                $end = date('Y-m-t', strtotime($k . '-01'));
                $headcount[] = DB::table('employees')->whereIn('user_id', $ids)
                    ->where(fn ($w) => $w->where('date_of_joining', '<=', $end)->orWhere(fn ($x) => $x->whereNull('date_of_joining')->where('created_at', '<=', $end . ' 23:59:59')))->count();
            }
            $emps = DB::table('employees')->whereIn('user_id', $ids)->get(['gender', 'date_of_birth']);
            $gender = [];
            $ages = ['< 25' => 0, '25–34' => 0, '35–44' => 0, '45+' => 0];
            foreach ($emps as $e) {
                $g = $e->gender ? ucfirst(strtolower((string) $e->gender)) : 'Not stated';
                $gender[$g] = ($gender[$g] ?? 0) + 1;
                if ($e->date_of_birth) {
                    $age = (int) floor((time() - strtotime((string) $e->date_of_birth)) / (365.25 * 86400));
                    $ages[$age < 25 ? '< 25' : ($age < 35 ? '25–34' : ($age < 45 ? '35–44' : '45+'))]++;
                }
            }
            $avg = array_sum($headcount) / max(count($headcount), 1);
            $out['workforce'] = ['joiners' => array_values($joins), 'exits' => array_values($exits), 'headcount' => $headcount,
                'attrition' => $avg > 0 ? round(array_sum($exits) / $avg * (12 / $months) * 100, 1) : 0.0,
                'gender' => ['labels' => array_keys($gender), 'data' => array_values($gender)],
                'age' => ['labels' => array_keys($ages), 'data' => array_values($ages)]];
        }

        // ---------------------------------------------------------------- payroll cost by month (HR / payroll only)
        if ($hr && $this->can($ctx, 'payrollRuns')) {
            $runs = DB::table('payroll_runs')->where(fn ($q) => $q->where('company_id', $ctx->companyId)->orWhere(fn ($x) => $x->whereNull('company_id')->whereIn('created_by', $ctx->companyUserIds)))
                ->where(fn ($q) => $q->where('run_type', 'regular')->orWhereNull('run_type'))->whereNotIn('status', ['draft', 'cancelled'])
                ->where('pay_period_start', '>=', $from)->get(['id', 'pay_period_start']);
            $gross = array_fill_keys($monthKeys, 0.0);
            $net = array_fill_keys($monthKeys, 0.0);
            $cost = array_fill_keys($monthKeys, 0.0);
            $statutory = ['PF' => 0.0, 'ESIC' => 0.0, 'PT' => 0.0, 'TDS' => 0.0];
            $hasV2 = SchemaCache::hasColumn('payroll_entries', 'employer_cost');
            foreach ($runs as $run) {
                $k = substr((string) $run->pay_period_start, 0, 7);
                if (! isset($gross[$k])) {
                    continue;
                }
                $cols = 'coalesce(sum(gross_pay),0) as g, coalesce(sum(net_pay),0) as n' . ($hasV2
                    ? ', coalesce(sum(case when coalesce(employer_cost, 0) > 0 then employer_cost else gross_pay end),0) as c, coalesce(sum(pf_employee + pf_employer_epf + pf_employer_eps),0) as pf, coalesce(sum(esic_employee + esic_employer),0) as esic, coalesce(sum(pt),0) as pt, coalesce(sum(tds),0) as tds'
                    : ', coalesce(sum(gross_pay),0) as c');
                $s = DB::table('payroll_entries')->where('payroll_run_id', $run->id)->whereIn('employee_id', $ids)->selectRaw($cols)->first();
                $gross[$k] += (float) $s->g;
                $net[$k] += (float) $s->n;
                $cost[$k] += (float) $s->c;
                if ($hasV2) {
                    $statutory['PF'] += (float) $s->pf;
                    $statutory['ESIC'] += (float) $s->esic;
                    $statutory['PT'] += (float) $s->pt;
                    $statutory['TDS'] += (float) $s->tds;
                }
            }
            $round = fn (array $a) => array_map(fn ($v) => round($v, 2), array_values($a));
            $out['payroll'] = ['gross' => $round($gross), 'net' => $round($net), 'employerCost' => $round($cost),
                'statutory' => ['labels' => array_keys($statutory), 'data' => array_map(fn ($v) => round($v, 2), array_values($statutory))],
                'total' => round(array_sum($cost), 2)];
        }

        // ---------------------------------------------------------------- expenses by category
        if ($this->can($ctx, 'expenseClaims') && SchemaCache::hasColumn('trip_expenses', 'category_id')) {
            $rows = DB::table('trip_expenses as x')->join('expense_claims as c', 'c.id', '=', 'x.claim_id')->leftJoin('expense_categories as k', 'k.id', '=', 'x.category_id')
                ->whereIn('c.employee_id', $ids)->whereNotIn('c.status', ['draft', 'cancelled', 'rejected'])->where('x.expense_date', '>=', $from)
                ->groupBy('k.name')->selectRaw("coalesce(k.name, 'Other') as name, sum(coalesce(x.approved_amount, x.amount_inr, x.amount)) as total")
                ->orderByDesc('total')->get();
            $byMonth = array_fill_keys($monthKeys, 0.0);
            foreach (DB::table('trip_expenses as x')->join('expense_claims as c', 'c.id', '=', 'x.claim_id')->whereIn('c.employee_id', $ids)
                ->whereNotIn('c.status', ['draft', 'cancelled', 'rejected'])->where('x.expense_date', '>=', $from)
                ->get(['x.expense_date', DB::raw('coalesce(x.approved_amount, x.amount_inr, x.amount) as v')]) as $x) {
                $k = substr((string) $x->expense_date, 0, 7);
                if (isset($byMonth[$k])) {
                    $byMonth[$k] += (float) $x->v;
                }
            }
            $out['expenses'] = ['byCategory' => ['labels' => $rows->pluck('name')->all(), 'data' => $rows->map(fn ($r) => round((float) $r->total, 2))->all()],
                'byMonth' => array_map(fn ($v) => round($v, 2), array_values($byMonth)), 'total' => round((float) $rows->sum('total'), 2)];
        }

        // ---------------------------------------------------------------- hiring funnel (company-wide, not filtered by people)
        if ($hr && $this->can($ctx, 'recruitment')) {
            $stages = ['New', 'Screening', 'Interview', 'Offer', 'Hired'];
            $counts = $this->engine($ctx, 'recruitment')->baseQuery()->whereNull('t.deleted_at')->where('t.created_at', '>=', $from)
                ->groupBy('t.status')->selectRaw('t.status, count(*) as c')->pluck('c', 'status');
            // a candidate further down the funnel has passed every earlier stage
            $funnel = [];
            $running = 0;
            foreach (array_reverse($stages) as $s) {
                $running += (int) ($counts[$s] ?? 0) + ($s === 'New' ? (int) ($counts['Applied'] ?? 0) : 0);
                $funnel[$s] = $running;
            }
            $funnel = array_reverse($funnel, true);
            $out['hiring'] = ['labels' => array_keys($funnel), 'data' => array_values($funnel), 'rejected' => (int) ($counts['Rejected'] ?? 0)];
        }

        // ---------------------------------------------------------------- performance: final rating distribution
        if ($this->can($ctx, 'performance') && SchemaCache::hasColumn('employee_reviews', 'final_rating')) {
            $ratings = DB::table('employee_reviews')->whereIn('employee_id', $ids)->where('updated_at', '>=', now()->subMonths(max($months, 12)))
                ->whereRaw('coalesce(final_rating, overall_rating) is not null')
                ->when($ctx->isEmployee(), fn ($q) => $q->whereNotNull('published_at'))
                ->pluck(DB::raw('coalesce(final_rating, overall_rating) as r'));
            $buckets = ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0];
            foreach ($ratings as $r) {
                $buckets[(string) max(1, min(5, (int) round((float) $r)))]++;
            }
            $out['ratings'] = ['labels' => array_keys($buckets), 'data' => array_values($buckets), 'reviews' => count($ratings)];
        }

        // ---------------------------------------------------------------- assets by status (company-wide)
        if ($hr && $this->can($ctx, 'assets')) {
            $rows = $this->engine($ctx, 'assets')->baseQuery()->groupBy('t.status')->selectRaw('t.status, count(*) as c, coalesce(sum(t.purchase_cost),0) as v')->get();
            $out['assets'] = ['labels' => $rows->map(fn ($r) => ucwords(str_replace('_', ' ', (string) ($r->status ?: 'unknown'))))->all(),
                'data' => $rows->pluck('c')->map(fn ($v) => (int) $v)->all(), 'value' => round((float) $rows->sum('v'), 2)];
        }

        // ---------------------------------------------------------------- pending approvals (for people who approve)
        if ($hr) {
            $pending = [];
            $add = function (string $module, string $label, string $path, callable $count) use ($ctx, &$pending) {
                if ($this->can($ctx, $module)) {
                    $n = (int) $count();
                    $pending[] = ['key' => $module, 'label' => $label, 'count' => $n, 'path' => $path];
                }
            };
            $add('leave', 'Leave requests', '/leave', fn () => DB::table('leave_applications')->whereIn('employee_id', $ids)->where('status', 'pending')->count());
            $add('attendanceRegularizations', 'Attendance corrections', '/attendance-regularizations',
                fn () => DB::table('attendance_regularizations')->whereIn('employee_id', $ids)->where('status', 'pending')->count());
            $add('expenseClaims', 'Expense claims', '/expense-claims', fn () => DB::table('expense_claims')->whereIn('employee_id', $ids)->whereIn('status', ['submitted', 'verification'])->count());
            $add('travel', 'Trip requests', '/trips', fn () => DB::table('trips')->whereIn('employee_id', $ids)->whereIn('status', ['submitted', 'pending', 'pending_approval'])->count());
            if (SchemaCache::hasTable('asset_requests')) {
                $add('assetRequests', 'Asset requests', '/asset-requests', fn () => DB::table('asset_requests')->whereIn('employee_id', $ids)->where('status', 'pending')->count());
            }
            $out['pending'] = $pending;
        }

        return response()->json($out);
    }

    /** People in the caller's scope, narrowed by the department / branch filter. */
    private function people(ApiContext $ctx, Request $request): array
    {
        $users = Attendance::scopeUsers($ctx);
        if (! $request->filled('department') && ! $request->filled('branch')) {
            return $users;
        }

        return DB::table('employees')->whereIn('user_id', $users ?: [0])
            ->when($request->filled('department'), fn ($q) => $q->where('department_id', (int) $request->query('department')))
            ->when($request->filled('branch'), fn ($q) => $q->where('branch_id', (int) $request->query('branch')))
            ->pluck('user_id')->map(fn ($v) => (int) $v)->all();
    }

    private function filterOptions(ApiContext $ctx): array
    {
        if ($ctx->isEmployee()) {
            return ['departments' => [], 'branches' => []];
        }
        $opts = fn (string $table) => DB::table($table)->whereIn('created_by', $ctx->companyUserIds)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name])->all();

        return ['departments' => $opts('departments'), 'branches' => $opts('branches')];
    }

    private function engine(ApiContext $ctx, string $key): ModuleEngine
    {
        return new ModuleEngine($ctx, $key, ModuleRegistry::get($key));
    }

    /** True when the module exists for this company (plan) and the caller may read it. */
    private function can(ApiContext $ctx, string $key): bool
    {
        try {
            return $this->engine($ctx, $key)->allows('read');
        } catch (\Throwable) {
            return false;
        }
    }
}
