<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\EmployeeMaster;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Api\SchemaCache;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * GET /employees/{id}/timeline — one employee's history, newest first: joining, confirmation and
 * probation, job changes (applied and scheduled), transfers, promotions, salary revisions,
 * contracts, awards, warnings, trainings, reviews, assets, certifications and exit.
 *
 * The employee row is read through the employees module, so tenant isolation, access scope and
 * the employee's "own record only" rule apply. Each source is included only when the caller may
 * read that module (salary needs employeeSalaries, warnings needs warnings, …).
 */
class EmployeeProfileController extends Controller
{
    public function timeline(Request $request, int $id): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if (! EmployeeMaster::ready()) {
            throw new HttpException(503, 'The employee master is not installed yet. Run the database migrations.');
        }
        $employees = new ModuleEngine($ctx, 'employees', ModuleRegistry::get('employees'));
        $employees->authorize('read');
        $row = $employees->find($id);              // 404 / 403 outside the caller's tenant or scope
        $emp = DB::table('employees')->find($id);
        $uid = (int) $emp->user_id;

        // due scheduled changes of this employee are applied before showing the history
        foreach (DB::table('employee_job_changes')->where('employee_id', $uid)->where('status', 'scheduled')
            ->where('effective_date', '<=', now()->toDateString())->pluck('id') as $changeId) {
            EmployeeMaster::applyChange((int) $changeId);
        }

        $can = fn (string $module) => ModuleRegistry::get($module) !== null
            && (new ModuleEngine($ctx, $module, ModuleRegistry::get($module)))->allows('read');
        $events = [];
        $add = function (?string $date, string $type, string $title, ?string $detail = null, bool $upcoming = false) use (&$events) {
            if ($date) {
                $events[] = ['date' => substr($date, 0, 10), 'type' => $type, 'title' => $title, 'detail' => $detail, 'upcoming' => $upcoming];
            }
        };
        $table = fn (string $name) => SchemaCache::hasTable($name);

        $add($emp->date_of_joining, 'joining', 'Joined', trim(($row['designation'] ?? '') . ($row['department'] ? ' · ' . $row['department'] : ''), ' ·'));
        if ($emp->probation_end_date && in_array($emp->confirmation_status, ['on_probation', 'extended'], true)) {
            $add($emp->probation_end_date, 'probation', 'Probation ends', $emp->confirmation_status === 'extended' ? 'Extended' : null, $emp->probation_end_date > now()->toDateString());
        }

        if ($can('jobChanges')) {
            foreach (DB::table('employee_job_changes')->where('employee_id', $uid)->whereIn('status', ['applied', 'scheduled'])->get() as $c) {
                $changes = json_decode($c->changes, true) ?: [];
                $previous = json_decode((string) $c->previous, true) ?: [];
                $parts = [];
                foreach ($changes as $label => $value) {
                    $parts[] = $label . ': ' . (isset($previous[$label]) && $previous[$label] !== null && $previous[$label] !== '' ? $previous[$label] . ' → ' : '') . $value;
                }
                $add($c->effective_date, 'job', $c->status === 'scheduled' ? 'Scheduled job change' : 'Job change',
                    implode('; ', $parts) . ($c->reason ? " ({$c->reason})" : ''), $c->status === 'scheduled');
            }
        }
        if ($can('transfers') && $table('employee_transfers')) {
            foreach (DB::table('employee_transfers as t')->leftJoin('branches as b', 'b.id', '=', 't.to_branch_id')
                ->leftJoin('departments as d', 'd.id', '=', 't.to_department_id')->where('t.employee_id', $uid)
                ->get(['t.effective_date', 't.transfer_date', 't.status', 'b.name as branch', 'd.name as department']) as $t) {
                $add($t->effective_date ?? $t->transfer_date, 'transfer', 'Transfer (' . ucfirst((string) $t->status) . ')', implode(' · ', array_filter([$t->branch, $t->department])));
            }
        }
        if ($can('promotions') && $table('promotions')) {
            foreach (DB::table('promotions as p')->leftJoin('designations as d', 'd.id', '=', 'p.designation_id')->where('p.employee_id', $uid)
                ->get(['p.effective_date', 'p.promotion_date', 'p.status', 'p.previous_designation', 'd.name as designation']) as $p) {
                $add($p->effective_date ?? $p->promotion_date, 'promotion', 'Promotion (' . ucfirst((string) $p->status) . ')', trim(($p->previous_designation ? $p->previous_designation . ' → ' : '') . ($p->designation ?? '')));
            }
        }
        if ($can('employeeSalaries') && $table('employee_salaries')) {
            foreach (DB::table('employee_salaries')->where('employee_id', $uid)->get(['created_at', 'basic_salary']) as $s) {
                $add((string) $s->created_at, 'salary', 'Salary revision', 'Basic ₹' . number_format((float) $s->basic_salary, 2));
            }
        }
        if ($can('employeeContracts') && $table('employee_contracts')) {
            foreach (DB::table('employee_contracts')->where('employee_id', $uid)->get(['start_date', 'end_date', 'contract_number', 'status']) as $c) {
                $add($c->start_date, 'contract', 'Contract ' . ($c->contract_number ?? ''), 'Until ' . ($c->end_date ?? 'open-ended') . ' · ' . ucfirst((string) $c->status));
            }
        }
        if ($can('awards') && $table('awards')) {
            foreach (DB::table('awards as a')->leftJoin('award_types as t', 't.id', '=', 'a.award_type_id')->where('a.employee_id', $uid)->get(['a.award_date', 't.name']) as $a) {
                $add($a->award_date, 'award', 'Award', $a->name);
            }
        }
        if ($can('warnings') && $table('warnings')) {
            foreach (DB::table('warnings')->where('employee_id', $uid)->get(['warning_date', 'subject', 'severity']) as $w) {
                $add($w->warning_date, 'disciplinary', 'Warning', trim($w->subject . ($w->severity ? " · {$w->severity}" : '')));
            }
        }
        if ($can('employeeTrainings') && $table('employee_trainings')) {
            foreach (DB::table('employee_trainings as et')->leftJoin('training_programs as p', 'p.id', '=', 'et.training_program_id')->where('et.employee_id', $uid)
                ->get(['et.assigned_date', 'et.completion_date', 'et.status', 'p.name']) as $t) {
                $add($t->completion_date ?? $t->assigned_date, 'training', 'Training (' . ucfirst(str_replace('_', ' ', (string) $t->status)) . ')', $t->name);
            }
        }
        if ($can('performance') && $table('employee_reviews')) {
            foreach (DB::table('employee_reviews')->where('employee_id', $uid)->get(['review_date', 'overall_rating', 'status']) as $r) {
                $add($r->review_date, 'performance', 'Performance review', trim(($r->overall_rating !== null ? "Rating {$r->overall_rating}" : '') . ' · ' . ucfirst((string) $r->status), ' ·'));
            }
        }
        if ($can('assets') && $table('asset_assignments')) {
            foreach (DB::table('asset_assignments as aa')->leftJoin('assets as a', 'a.id', '=', 'aa.asset_id')->where('aa.employee_id', $uid)
                ->get(['aa.checkout_date', 'aa.checkin_date', 'a.name']) as $a) {
                $add($a->checkout_date, 'asset', 'Asset issued', $a->name);
                $add($a->checkin_date, 'asset', 'Asset returned', $a->name);
            }
        }
        if ($can('employeeCertifications')) {
            foreach (DB::table('employee_certifications')->where('employee_id', $uid)->get(['issue_date', 'expiry_date', 'name']) as $c) {
                $add($c->issue_date, 'certification', 'Certification', $c->name);
                if ($c->expiry_date) {
                    $add($c->expiry_date, 'certification', 'Certification expires', $c->name, $c->expiry_date > now()->toDateString());
                }
            }
        }
        if ($can('resignations') && $table('resignations')) {
            foreach (DB::table('resignations')->where('employee_id', $uid)->get(['resignation_date', 'last_working_day', 'status']) as $r) {
                $add($r->resignation_date, 'exit', 'Resignation (' . ucfirst((string) $r->status) . ')', $r->last_working_day ? "Last working day {$r->last_working_day}" : null);
            }
        }
        if ($can('terminations') && $table('terminations')) {
            foreach (DB::table('terminations')->where('employee_id', $uid)->get(['termination_date', 'termination_type', 'status']) as $t) {
                $add($t->termination_date, 'exit', 'Termination (' . ucfirst((string) $t->status) . ')', $t->termination_type);
            }
        }

        usort($events, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return response()->json(['employee' => ['id' => $row['id'], 'name' => $row['name'] ?? null, 'userId' => $uid], 'events' => $events]);
    }
}
