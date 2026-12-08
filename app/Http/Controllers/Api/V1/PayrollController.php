<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Api\Payroll;
use App\Api\PayrollControl;
use App\Api\PayrollEngine;
use App\Api\Statutory;
use App\Api\SupportAccess;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Payroll operations:
 *   GET  /payroll/runs/{id}/summary             totals, exceptions, comparison with the previous run, audit trail
 *   GET  /payroll/runs/{id}/reports/{type}      register, bank, pf_ecr, esic, pt, lwf, tds, variance, journal, cost_centre, arrears
 *   GET  /payroll/reports/ctc-master            current CTC of everyone in scope
 *   POST /payroll/simulate                      {structure, annualCtc, state?, gender?, age?, regime?} → breakdown, statutory, tax
 *   GET  /payroll/tax-sheet?employeeUserId=&fy= projected tax under both regimes (employees: their own)
 *   GET  /payroll/compliance                    compliance dashboard (overdue, due soon, penalties)
 */
class PayrollController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        if (! Payroll::ready()) {
            throw new HttpException(503, 'Payroll is not installed yet. Run the database migrations.');
        }
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || ! $ctx->companyId) {
            throw new HttpException(403, 'Payroll belongs to the client. The platform cannot open it.');
        }

        return $ctx;
    }

    private function engine(ApiContext $ctx, string $key): ModuleEngine
    {
        return new ModuleEngine($ctx, $key, ModuleRegistry::get($key));
    }

    /** The run, if the caller may read payroll runs (tenant-scoped). */
    private function run(ApiContext $ctx, int $id): object
    {
        $engine = $this->engine($ctx, 'payrollRuns');
        $engine->authorize('read');
        $engine->find($id);   // 404 outside the tenant

        return DB::table('payroll_runs')->find($id);
    }

    public function summary(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $run = $this->run($ctx, $id);
        $prev = DB::table('payroll_runs')->where('run_type', 'regular')->where('period', '<', (string) $run->period)
            ->whereNotIn('status', ['draft', 'cancelled'])->where(fn ($q) => $q->where('company_id', $ctx->companyId)
                ->orWhere(fn ($x) => $x->whereNull('company_id')->whereIn('created_by', $ctx->companyUserIds)))
            ->orderByDesc('period')->first();
        $flagged = DB::table('payroll_entries as pe')->join('users as u', 'u.id', '=', 'pe.employee_id')->where('pe.payroll_run_id', $id)
            ->whereRaw("coalesce(json_array_length(pe.exceptions::json), 0) > 0")->orderBy('u.name')->limit(200)->get(['u.name', 'pe.exceptions']);
        $exceptions = json_decode((string) $run->exceptions, true) ?: [];
        foreach ($flagged as $f) {
            foreach (json_decode((string) $f->exceptions, true) ?: [] as $x) {
                $exceptions[] = ['employee' => $f->name] + $x;
            }
        }
        usort($exceptions, fn ($a, $b) => ($a['severity'] === 'error' ? 0 : 1) <=> ($b['severity'] === 'error' ? 0 : 1));
        $events = DB::table('payroll_run_events as ev')->leftJoin('users as u', 'u.id', '=', 'ev.user_id')->where('ev.payroll_run_id', $id)
            ->orderBy('ev.id')->get(['ev.event', 'ev.note', 'ev.created_at', 'u.name as user']);

        return response()->json([
            'id' => $id, 'status' => $run->status, 'period' => $run->period, 'runType' => $run->run_type,
            'totals' => json_decode((string) $run->totals, true) ?: null,
            'previous' => $prev ? ['period' => $prev->period, 'gross' => (float) $prev->total_gross_pay, 'net' => (float) $prev->total_net_pay,
                'employees' => (int) $prev->employee_count] : null,
            'exceptions' => array_slice($exceptions, 0, 300),
            'events' => $events,
            'reports' => in_array($run->status, ['draft'], true) ? [] : PayrollControl::REPORTS,
        ]);
    }

    public function report(Request $request, int $id, string $type)
    {
        $ctx = $this->ctx($request);
        SupportAccess::deny($ctx, 'download payroll reports');
        if ($ctx->isEmployee()) {
            throw new HttpException(403, 'Payroll reports are for HR and payroll admins.');
        }
        $run = $this->run($ctx, $id);
        if ($run->status === 'draft') {
            throw ValidationException::withMessages(['_' => 'Process the payroll first.']);
        }
        if (! in_array($type, PayrollControl::REPORTS, true)) {
            throw new HttpException(404, 'Unknown report.');
        }
        [$name, $mime, $body] = PayrollControl::report($id, $type);
        AuditLog::record('export', 'payrollRuns', $id, "Payroll report {$type}: {$run->title}", [], $ctx->user, $ctx->companyId);

        return response($body, 200, ['Content-Type' => $mime . '; charset=utf-8', 'Content-Disposition' => 'attachment; filename="' . $name . '"']);
    }

    public function ctcMaster(Request $request)
    {
        $ctx = $this->ctx($request);
        SupportAccess::deny($ctx, 'download payroll reports');
        $this->engine($ctx, 'salaryRevisions')->authorize('read');
        if ($ctx->isEmployee()) {
            throw new HttpException(403, 'The CTC master is for HR and payroll admins.');
        }
        [$name, $mime, $body] = PayrollControl::ctcMaster($ctx);
        AuditLog::record('export', 'salaryRevisions', null, 'CTC master exported', [], $ctx->user, $ctx->companyId);

        return response($body, 200, ['Content-Type' => $mime . '; charset=utf-8', 'Content-Disposition' => 'attachment; filename="' . $name . '"']);
    }

    public function simulate(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->engine($ctx, 'salaryStructures')->authorize('read');
        $ctc = (float) str_replace([',', '₹', ' '], '', (string) $request->input('annualCtc'));
        if ($ctc <= 0 || $ctc > 1000000000) {
            throw ValidationException::withMessages(['annualCtc' => 'Enter the annual CTC.']);
        }
        $q = DB::table('salary_structures as s')->where(fn ($w) => $w->where('s.name', (string) $request->input('structure'))
            ->orWhere('s.id', is_numeric($request->input('structure')) ? (int) $request->input('structure') : 0));
        $this->engine($ctx, 'salaryStructures')->applyTenantScope($q, 'salary_structures', 's');
        $structure = $q->first();
        if (! $structure) {
            throw ValidationException::withMessages(['structure' => 'Pick a salary structure.']);
        }
        $companyId = (int) $ctx->companyId;
        $b = PayrollEngine::breakdown($companyId, $structure, $ctc);
        $month = (int) ($request->input('month') ?: now()->format('n'));
        $state = trim((string) $request->input('state', ''));
        $age = $request->filled('age') ? (int) $request->input('age') : null;
        $pfWage = $esiWage = $ptGross = $taxable = $basic = $hra = 0.0;
        foreach ($b['lines'] as $l) {
            if ($l['kind'] !== 'earning') {
                continue;
            }
            $pfWage += $l['pf'] ? $l['monthly'] : 0;
            $esiWage += $l['esi'] ? $l['monthly'] : 0;
            $ptGross += $l['pt'] ? $l['monthly'] : 0;
            $taxable += $l['taxable'] ? $l['monthly'] : 0;
            $basic += in_array($l['code'], ['BASIC', 'DA'], true) ? $l['monthly'] : 0;
            $hra += $l['code'] === 'HRA' ? $l['monthly'] : 0;
        }
        $pf = Statutory::pf(Statutory::rule($companyId, 'pf'), $pfWage, $request->input('pf', 'yes') !== 'no', $age);
        $esi = Statutory::esic(Statutory::rule($companyId, 'esic'), $esiWage, $esiWage, true, false);
        $pt = $state ? Statutory::pt(Statutory::rule($companyId, 'pt', $state), $ptGross, $month, $request->input('gender')) : 0.0;
        $annualPt = 0.0;
        if ($state) {
            for ($m = 1; $m <= 12; $m++) {
                $annualPt += Statutory::pt(Statutory::rule($companyId, 'pt', $state), $ptGross, $m, $request->input('gender'));
            }
        }
        $regimes = [];
        foreach (['new', 'old'] as $regime) {
            $rule = Statutory::rule($companyId, $regime === 'old' ? 'tax_old' : 'tax_new');
            $declaration = $regime === 'old' && $request->filled('deductions') ? (object) ['status' => 'approved', 'approved_items' => json_encode((array) $request->input('deductions')),
                'items' => '{}', 'rent_monthly' => (float) $request->input('rentMonthly', 0), 'metro' => (bool) $request->input('metro', false)] : null;
            $income = Statutory::taxableIncome($regime, $rule, $taxable * 12, ['basic' => $basic * 12, 'hra' => $hra * 12, 'pt' => $annualPt], $declaration);
            $regimes[$regime] = ['income' => $income, 'tax' => Statutory::annualTax($rule, $income['taxable'], $regime === 'old' ? $age : null)];
        }
        $monthlyTax = round($regimes[$request->input('regime') === 'old' ? 'old' : 'new']['tax']['total'] / 12);
        $deductions = $pf['employee'] + $esi['employee'] + $pt + $monthlyTax + $b['deductions'];

        return response()->json([
            'breakdown' => $b,
            'monthly' => ['gross' => $b['gross'], 'pfEmployee' => $pf['employee'], 'esicEmployee' => $esi['employee'], 'pt' => $pt, 'tds' => $monthlyTax,
                'otherDeductions' => $b['deductions'], 'net' => round($b['gross'] - $deductions), 'pfEmployer' => $pf['epf'] + $pf['eps'], 'esicEmployer' => $esi['employer']],
            'regimes' => $regimes,
            'better' => $regimes['old']['tax']['total'] < $regimes['new']['tax']['total'] ? 'old' : 'new',
        ]);
    }

    public function taxSheet(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $userId = $ctx->isEmployee() ? (int) $ctx->user->id : (int) $request->query('employeeUserId', 0);
        if (! $ctx->isEmployee()) {
            $this->engine($ctx, 'taxDeclarations')->authorize('read');
            if (! in_array($userId, \App\Api\Attendance::scopeUsers($ctx), true)) {
                throw new HttpException(404, 'Employee not found.');
            }
        }
        $emp = PayrollEngine::employee($userId);
        if (! $emp) {
            throw new HttpException(404, 'Employee not found.');
        }
        $companyId = (int) $ctx->companyId;
        $fy = (string) $request->query('fy', Statutory::fy(now()->toDateString()));
        if (! preg_match('/^20\d\d-\d\d$/', $fy)) {
            throw ValidationException::withMessages(['fy' => 'Financial year looks like 2026-27.']);
        }
        $months = Statutory::fyMonths($fy);
        $period = in_array(now()->format('Y-m'), $months, true) ? now()->format('Y-m') : end($months);
        $salary = PayrollEngine::salaryFor($companyId, $userId, $period . '-01');
        $monthly = $salary ? round(array_sum(array_map(fn ($l) => $l['kind'] === 'earning' && $l['taxable'] ? (float) $l['monthly'] : 0, $salary['lines'])), 2) : 0.0;
        $by = [];
        foreach ($salary['lines'] ?? [] as $l) {
            $by[$l['code']] = (float) $l['monthly'];
        }
        $state = PayrollEngine::stateOf($emp);
        $pt = $state ? Statutory::pt(Statutory::rule($companyId, 'pt', $state), $monthly, (int) substr($period, 5, 2), $emp->gender) : 0.0;
        $future = ['basic' => ($by['BASIC'] ?? 0) + ($by['DA'] ?? 0), 'hra' => $by['HRA'] ?? 0, 'pt' => $pt];
        $dob = $emp->date_of_birth ? substr((string) $emp->date_of_birth, 0, 10) : null;
        // the current month is projected like the rest when it has not been paid yet
        $paid = DB::table('payroll_entries as pe')->join('payroll_runs as r', 'r.id', '=', 'pe.payroll_run_id')->where('pe.employee_id', $userId)
            ->where('r.period', $period)->whereNotIn('r.status', ['draft', 'cancelled'])->exists();
        $sheet = PayrollEngine::projection($companyId, $userId, $period, null, $paid ? 0 : $monthly, $monthly, $paid ? [] : $future, $future, $dob);
        $compare = [];
        $decl = DB::table('tax_declarations')->where('employee_id', $userId)->where('fy', $fy)->first();
        foreach (['new', 'old'] as $regime) {
            $rule = Statutory::rule($companyId, $regime === 'old' ? 'tax_old' : 'tax_new');
            $annual = ['basic' => $future['basic'] * 12, 'hra' => $future['hra'] * 12, 'pt' => $pt * 12];
            $income = Statutory::taxableIncome($regime, $rule, $sheet['projectedGross'], $annual, $decl);
            $compare[$regime] = Statutory::annualTax($rule, $income['taxable'], $regime === 'old' ? Statutory::ageAt($dob, ((int) substr($fy, 0, 4) + 1) . '-03-31') : null)
                + ['taxableIncome' => $income['taxable'], 'deductions' => $income['deductions'], 'hra' => $income['hra']];
        }

        return response()->json(['employee' => $emp->user_name, 'fy' => $fy, 'sheet' => $sheet, 'compare' => $compare,
            'better' => $compare['old']['total'] < $compare['new']['total'] ? 'old' : 'new', 'monthlyTaxable' => $monthly]);
    }

    public function compliance(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->engine($ctx, 'complianceItems')->authorize('read');

        return response()->json(PayrollControl::dashboard($ctx));
    }
}
