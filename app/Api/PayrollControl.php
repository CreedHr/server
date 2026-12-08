<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Payroll controls and outputs.
 *
 *   lifecycle   draft → processed → submitted (maker) → approved (checker) → locked → released (payslips)
 *               reject, reopen (approved / locked → processed, with reason), rollback (request + second-person approval)
 *   lock        marks adjustments paid, posts loan EMIs, closes F&F, locks the attendance month, fills the compliance calendar
 *   compliance  PF / ESIC / TDS / PT / LWF challans per month, 24Q quarters and Form 16; due dates, penalties, alerts
 *   reports     salary register, bank transfer, PF ECR, ESIC, PT, LWF, TDS, variance, journal, cost centre, arrears, CTC master
 */
class PayrollControl
{
    // ================================================================== lifecycle

    private static function run(int $id): object
    {
        return DB::table('payroll_runs')->find($id);
    }

    private static function setStatus(int $id, string $status, array $extra = []): void
    {
        DB::table('payroll_runs')->where('id', $id)->update(['status' => $status, 'updated_at' => now()] + $extra);
    }

    private static function makerChecker(object $run, ModuleEngine $e, ?int $makerId, string $what): void
    {
        $settings = Statutory::rule((int) $e->ctx->companyId, 'payroll');
        if (! empty($settings['maker_checker']) && $e->ctx->tier !== 'company' && $makerId && $makerId === (int) $e->ctx->user->id) {
            throw ValidationException::withMessages(['_' => "Maker-checker: someone other than the person who {$what} must approve."]);
        }
    }

    public static function submit(int $id, array $input, ModuleEngine $e): string
    {
        $errors = DB::table('payroll_entries')->where('payroll_run_id', $id)->whereRaw("exceptions::text like '%\"severity\":\"error\"%'")->count();
        if ($errors > 0) {
            throw ValidationException::withMessages(['_' => "{$errors} employee(s) have blocking exceptions (e.g. negative net pay). Fix them and process again."]);
        }
        self::setStatus($id, 'submitted', ['submitted_by' => $e->ctx->user->id, 'submitted_at' => now()]);
        PayrollEngine::event($id, 'submitted', $input['note'] ?? null, $e->ctx->user->id);

        return 'Payroll submitted for approval';
    }

    public static function approve(int $id, array $input, ModuleEngine $e): string
    {
        $run = self::run($id);
        self::makerChecker($run, $e, $run->submitted_by ? (int) $run->submitted_by : null, 'submitted it');
        self::setStatus($id, 'approved', ['approved_by' => $e->ctx->user->id, 'approved_at' => now()]);
        PayrollEngine::event($id, 'approved', $input['note'] ?? null, $e->ctx->user->id);

        return 'Payroll approved';
    }

    public static function reject(int $id, array $input, ModuleEngine $e): string
    {
        self::setStatus($id, 'processed', ['submitted_by' => null, 'submitted_at' => null]);
        PayrollEngine::event($id, 'rejected', $input['reason'], $e->ctx->user->id);

        return 'Payroll sent back to the maker';
    }

    public static function lock(int $id, array $input, ModuleEngine $e): string
    {
        $run = self::run($id);
        DB::transaction(function () use ($run, $id, $e) {
            $entries = DB::table('payroll_entries')->where('payroll_run_id', $id)->get(['employee_id', 'lines', 'notes']);
            $adjustments = [];
            foreach ($entries as $en) {
                foreach (json_decode((string) $en->lines, true) ?: [] as $l) {
                    if (! empty($l['adjustmentId'])) {
                        $adjustments[] = (int) $l['adjustmentId'];
                    }
                }
                foreach ((json_decode((string) $en->notes, true) ?: [])['loans'] ?? [] as $loan) {
                    DB::table('loan_repayments')->insertOrIgnore(['loan_id' => $loan['loanId'], 'payroll_run_id' => $id, 'period' => $run->period,
                        'amount' => $loan['amount'], 'created_at' => now()]);
                    DB::table('employee_loans')->where('id', $loan['loanId'])->decrement('balance', $loan['amount']);
                    DB::table('employee_loans')->where('id', $loan['loanId'])->where('balance', '<=', 0)
                        ->update(['status' => 'closed', 'balance' => 0, 'closed_at' => now(), 'updated_at' => now()]);
                }
            }
            if ($adjustments) {
                DB::table('payroll_adjustments')->whereIn('id', $adjustments)->update(['status' => 'paid', 'payroll_run_id' => $id, 'updated_at' => now()]);
            }
            if ($run->run_type === 'fnf') {
                DB::table('separation_cases')->whereIn('employee_id', $entries->pluck('employee_id'))->where('fnf_status', 'approved')
                    ->whereNull('fnf_run_id')->update(['fnf_run_id' => $id, 'updated_at' => now()]);
            }
            if ($run->run_type === 'regular' && Attendance::ready()) {
                DB::table('attendance_locks')->insertOrIgnore(['company_id' => $e->ctx->companyId, 'period' => $run->period,
                    'note' => "Locked by payroll run #{$id}", 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            self::setStatus($id, 'locked', ['locked_by' => $e->ctx->user->id, 'locked_at' => now()]);
            self::syncCompliance((int) $e->ctx->companyId, $run->period, $id);
            PayrollEngine::event($id, 'locked', null, $e->ctx->user->id);
        });

        return 'Payroll locked — attendance for ' . date('F Y', strtotime($run->period . '-01')) . ' is now locked and challans are on the compliance calendar';
    }

    /** Undo what lock() did (reopen / rollback). */
    private static function unlock(object $run, int $companyId): void
    {
        $id = (int) $run->id;
        DB::table('payroll_adjustments')->where('payroll_run_id', $id)->where('status', 'paid')
            ->update(['status' => 'approved', 'payroll_run_id' => null, 'updated_at' => now()]);
        foreach (DB::table('loan_repayments')->where('payroll_run_id', $id)->get() as $rp) {
            DB::table('employee_loans')->where('id', $rp->loan_id)->increment('balance', (float) $rp->amount);
            DB::table('employee_loans')->where('id', $rp->loan_id)->where('status', 'closed')->update(['status' => 'active', 'closed_at' => null]);
        }
        DB::table('loan_repayments')->where('payroll_run_id', $id)->delete();
        if (SchemaCache::hasColumn('separation_cases', 'fnf_run_id')) {
            DB::table('separation_cases')->where('fnf_run_id', $id)->update(['fnf_run_id' => null]);
        }
        if (Attendance::ready()) {
            DB::table('attendance_locks')->where('company_id', $companyId)->where('period', $run->period)->where('note', "Locked by payroll run #{$id}")->delete();
        }
    }

    public static function release(int $id, array $input, ModuleEngine $e): string
    {
        $made = self::generatePayslips($id, (int) $e->ctx->user->id);
        self::setStatus($id, 'released', ['released_at' => now()]);
        PayrollEngine::event($id, 'released', "{$made} payslip(s)", $e->ctx->user->id);

        return "Payroll released — {$made} payslip(s) published to employees";
    }

    public static function reopen(int $id, array $input, ModuleEngine $e): string
    {
        $run = self::run($id);
        DB::transaction(function () use ($run, $id, $input, $e) {
            if ($run->status === 'locked') {
                self::unlock($run, (int) $e->ctx->companyId);
            }
            self::setStatus($id, 'processed', ['submitted_by' => null, 'submitted_at' => null, 'approved_by' => null, 'approved_at' => null,
                'locked_by' => null, 'locked_at' => null]);
            if ($run->status === 'locked') {
                self::syncCompliance((int) $e->ctx->companyId, $run->period, null);
            }
            PayrollEngine::event($id, 'reopened', $input['reason'], $e->ctx->user->id);
        });

        return 'Payroll reopened — process it again, then submit for approval';
    }

    public static function requestRollback(int $id, array $input, ModuleEngine $e): string
    {
        DB::table('payroll_runs')->where('id', $id)->update(['rollback_requested_by' => $e->ctx->user->id, 'rollback_reason' => $input['reason'], 'updated_at' => now()]);
        PayrollEngine::event($id, 'rollback_requested', $input['reason'], $e->ctx->user->id);

        return 'Rollback requested — another authorised person must approve it';
    }

    public static function cancelRollback(int $id, array $input, ModuleEngine $e): string
    {
        DB::table('payroll_runs')->where('id', $id)->update(['rollback_requested_by' => null, 'rollback_reason' => null, 'updated_at' => now()]);
        PayrollEngine::event($id, 'rollback_cancelled', null, $e->ctx->user->id);

        return 'Rollback request withdrawn';
    }

    public static function approveRollback(int $id, array $input, ModuleEngine $e): string
    {
        $run = self::run($id);
        self::makerChecker($run, $e, $run->rollback_requested_by ? (int) $run->rollback_requested_by : null, 'requested the rollback');
        DB::transaction(function () use ($run, $id, $e) {
            if (in_array($run->status, ['locked', 'released'], true)) {
                self::unlock($run, (int) $e->ctx->companyId);
            }
            $entryIds = DB::table('payroll_entries')->where('payroll_run_id', $id)->pluck('id');
            foreach (DB::table('payslips')->whereIn('payroll_entry_id', $entryIds)->get(['file_path']) as $p) {
                if ($p->file_path) {
                    Storage::disk('local')->delete($p->file_path);
                    Storage::disk('public')->delete($p->file_path);
                }
            }
            DB::table('payslips')->whereIn('payroll_entry_id', $entryIds)->delete();
            DB::table('payroll_entries')->where('payroll_run_id', $id)->delete();
            self::setStatus($id, 'draft', ['processed_at' => null, 'processed_by' => null, 'submitted_by' => null, 'submitted_at' => null,
                'approved_by' => null, 'approved_at' => null, 'locked_by' => null, 'locked_at' => null, 'released_at' => null,
                'rollback_requested_by' => null, 'rollback_reason' => null, 'total_gross_pay' => 0, 'total_deductions' => 0, 'total_net_pay' => 0,
                'employee_count' => 0, 'totals' => null, 'exceptions' => null]);
            if ($run->period) {
                self::syncCompliance((int) $e->ctx->companyId, $run->period, null);
            }
            PayrollEngine::event($id, 'rolled_back', $run->rollback_reason, $e->ctx->user->id);
        });

        return 'Payroll rolled back to draft — entries and payslips removed';
    }

    // ================================================================== payslips

    public static function generatePayslips(int $runId, int $userId): int
    {
        $made = 0;
        foreach (\App\Models\PayrollEntry::where('payroll_run_id', $runId)->with('payrollRun')->get() as $entry) {
            if (\App\Models\Payslip::where('payroll_entry_id', $entry->id)->exists()) {
                continue;
            }
            $payslip = \App\Models\Payslip::create([
                'payroll_entry_id' => $entry->id, 'employee_id' => $entry->employee_id,
                'payslip_number' => \App\Models\Payslip::generatePayslipNumber($entry->employee_id, $entry->payrollRun->pay_date),
                'pay_period_start' => $entry->payrollRun->pay_period_start, 'pay_period_end' => $entry->payrollRun->pay_period_end,
                'pay_date' => $entry->payrollRun->pay_date, 'status' => 'generated', 'created_by' => $userId,
            ]);
            try {
                $payslip->generatePDF();
            } catch (\Throwable $pdfError) {
                report($pdfError);   // created again on download
            }
            try {
                app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser((int) $entry->employee_id, 'payroll.payslip_ready', [
                    'from' => \Illuminate\Support\Carbon::parse($entry->payrollRun->pay_period_start)->format('F Y'),
                    'to' => \Illuminate\Support\Carbon::parse($entry->payrollRun->pay_period_end)->format('d M Y'), 'url' => url('/pay'),
                ], ['email', 'sms']);
            } catch (\Throwable $notifyError) {
                report($notifyError);
            }
            $made++;
        }

        return $made;
    }

    // ================================================================== compliance calendar

    private static function nextMonthDay(string $period, int $day): string
    {
        $t = strtotime($period . '-01 +1 month');

        return date('Y-m-', $t) . sprintf('%02d', min($day, (int) date('t', $t)));
    }

    /** Challans of a month from its finalised runs (amounts refresh while still pending). */
    public static function syncCompliance(int $companyId, string $period, ?int $runId): void
    {
        $users = PayrollEngine::companyUsers($companyId);
        $runs = DB::table('payroll_runs')->where('period', $period)->whereIn('status', ['locked', 'released'])
            ->where(fn ($q) => $q->where('company_id', $companyId)->orWhere(fn ($x) => $x->whereNull('company_id')->whereIn('created_by', $users)))->pluck('id');
        $e = DB::table('payroll_entries')->whereIn('payroll_run_id', $runs->all() ?: [0]);
        $label = date('F Y', strtotime($period . '-01'));
        $items = [];
        $pf = (float) (clone $e)->sum(DB::raw('pf_employee + pf_employer_epf + pf_employer_eps + pf_edli + pf_admin'));
        $items[] = ['pf', null, "PF challan (ECR) — {$label}", self::nextMonthDay($period, 15), $pf];
        $esi = (float) (clone $e)->sum(DB::raw('esic_employee + esic_employer'));
        $items[] = ['esic', null, "ESIC challan — {$label}", self::nextMonthDay($period, 15), $esi];
        $tds = (float) (clone $e)->sum('tds');
        $items[] = ['tds', null, "TDS deposit (salary) — {$label}", substr($period, 5, 2) === '03' ? substr($period, 0, 4) . '-04-30' : self::nextMonthDay($period, 7), $tds];
        foreach ((clone $e)->whereNotNull('state')->groupBy('state')->selectRaw('state, sum(pt) as pt, sum(lwf_employee + lwf_employer) as lwf')->get() as $s) {
            $ptRule = Statutory::rule($companyId, 'pt', $s->state);
            $items[] = ['pt', $s->state, "Professional tax — {$s->state} — {$label}", self::nextMonthDay($period, (int) ($ptRule['due_day'] ?? 31)), (float) $s->pt];
            $lwfRule = Statutory::rule($companyId, 'lwf', $s->state);
            $items[] = ['lwf', $s->state, "Labour welfare fund — {$s->state} — {$label}", self::nextMonthDay($period, (int) ($lwfRule['due_day'] ?? 15)), (float) $s->lwf];
        }
        $keep = [];
        foreach ($items as [$kind, $state, $title, $due, $amount]) {
            $existing = DB::table('compliance_items')->where('company_id', $companyId)->where('kind', $kind)->where('period', $period)
                ->whereRaw("coalesce(state, '') = ?", [(string) $state])->first();
            if ($amount <= 0) {
                if ($existing && $existing->status === 'pending') {
                    DB::table('compliance_items')->where('id', $existing->id)->delete();
                }

                continue;
            }
            if ($existing) {
                if ($existing->status === 'pending') {
                    DB::table('compliance_items')->where('id', $existing->id)->update(['amount' => round($amount, 2), 'payroll_run_id' => $runId ?? $existing->payroll_run_id, 'updated_at' => now()]);
                }
            } else {
                DB::table('compliance_items')->insert(['company_id' => $companyId, 'kind' => $kind, 'state' => $state, 'period' => $period, 'title' => $title,
                    'due_date' => $due, 'amount' => round($amount, 2), 'status' => 'pending', 'payroll_run_id' => $runId, 'created_by' => $companyId,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }
        self::ensureCalendar($companyId, Statutory::fy($period . '-01'));
    }

    /** Quarterly TDS returns (24Q) and Form 16 of a financial year (idempotent). */
    public static function ensureCalendar(int $companyId, string $fy): void
    {
        $y = (int) substr($fy, 0, 4);
        $rows = [
            ["{$fy}-Q1", "Form 24Q — Q1 (Apr–Jun) {$fy}", "{$y}-07-31"],
            ["{$fy}-Q2", "Form 24Q — Q2 (Jul–Sep) {$fy}", "{$y}-10-31"],
            ["{$fy}-Q3", "Form 24Q — Q3 (Oct–Dec) {$fy}", ($y + 1) . '-01-31'],
            ["{$fy}-Q4", "Form 24Q — Q4 (Jan–Mar) {$fy}", ($y + 1) . '-05-31'],
        ];
        foreach ($rows as [$period, $title, $due]) {
            DB::table('compliance_items')->insertOrIgnore(['company_id' => $companyId, 'kind' => 'tds_return', 'state' => null, 'period' => $period,
                'title' => $title, 'due_date' => $due, 'status' => 'pending', 'created_by' => $companyId, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('compliance_items')->insertOrIgnore(['company_id' => $companyId, 'kind' => 'form16', 'state' => null, 'period' => $fy,
            'title' => "Form 16 to employees — {$fy}", 'due_date' => ($y + 1) . '-06-15', 'status' => 'pending', 'created_by' => $companyId,
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** Interest / penalty exposure of an overdue item (indicative). */
    public static function penalty(object $item, string $today): ?string
    {
        if ($item->status !== 'pending' || $item->due_date >= $today) {
            return null;
        }
        $days = (int) floor((strtotime($today) - strtotime($item->due_date)) / 86400);
        $amount = (float) ($item->amount ?? 0);

        return match ($item->kind) {
            'pf' => 'Interest about ₹' . number_format($amount * 0.12 * $days / 365, 0) . ' (12% p.a., section 7Q) plus damages under section 14B may apply',
            'esic' => 'Interest about ₹' . number_format($amount * 0.12 * $days / 365, 0) . ' (12% p.a.) plus damages may apply',
            'tds' => 'Interest about ₹' . number_format($amount * 0.015 * (int) ceil($days / 30), 0) . ' (1.5% per month, section 201(1A))',
            'tds_return' => 'Late fee ₹' . number_format(200 * $days, 0) . ' (₹200 per day, section 234E; capped at the TDS amount)',
            default => "Overdue by {$days} day(s) — interest or penalty as per the state act may apply",
        };
    }

    public static function dashboard(ApiContext $ctx): array
    {
        $companyId = (int) $ctx->companyId;
        self::ensureCalendar($companyId, Statutory::fy(now()->toDateString()));
        $today = now()->toDateString();
        $items = DB::table('compliance_items')->where('company_id', $companyId)->where('status', 'pending')->orderBy('due_date')->limit(50)->get();
        $out = [];
        foreach ($items as $i) {
            $out[] = ['id' => $i->id, 'title' => $i->title, 'kind' => $i->kind, 'state' => $i->state, 'dueDate' => $i->due_date,
                'amount' => $i->amount !== null ? (float) $i->amount : null, 'overdue' => $i->due_date < $today,
                'daysLeft' => (int) floor((strtotime($i->due_date) - strtotime($today)) / 86400), 'penalty' => self::penalty($i, $today)];
        }

        return [
            'overdue' => count(array_filter($out, fn ($i) => $i['overdue'])),
            'dueSoon' => count(array_filter($out, fn ($i) => ! $i['overdue'] && $i['daysLeft'] <= 7)),
            'pending' => count($out),
            'items' => array_slice($out, 0, 12),
        ];
    }

    /** Daily: tell the company owner about challans due within 3 days or overdue (once a day). */
    public static function alerts(): int
    {
        $today = now()->toDateString();
        $sent = 0;
        $items = DB::table('compliance_items')->where('status', 'pending')->where('due_date', '<=', now()->addDays(3)->toDateString())
            ->where(fn ($q) => $q->whereNull('alerted_at')->orWhere('alerted_at', '<', $today))->get();
        foreach ($items as $i) {
            try {
                app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser((int) $i->company_id, 'compliance.due', [
                    'title' => $i->title, 'due' => date('d M Y', strtotime($i->due_date)), 'amount' => $i->amount !== null ? number_format((float) $i->amount, 2) : '',
                    'penalty' => (string) self::penalty($i, $today), 'url' => url('/compliance'),
                ], ['email']);
            } catch (\Throwable $err) {
                report($err);
            }
            DB::table('compliance_items')->where('id', $i->id)->update(['alerted_at' => now()]);
            $sent++;
        }

        return $sent;
    }

    // ================================================================== reports

    private static function csv(array $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        foreach ($rows as $r) {
            fputcsv($fh, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $r));
        }
        rewind($fh);

        return stream_get_contents($fh);
    }

    private static function entries(int $runId)
    {
        return DB::table('payroll_entries as pe')->join('users as u', 'u.id', '=', 'pe.employee_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'pe.employee_id')
            ->leftJoin('departments as d', 'd.id', '=', 'pe.department_id')
            ->leftJoin('cost_centers as cc', 'cc.id', '=', 'pe.cost_center_id')
            ->where('pe.payroll_run_id', $runId)->orderBy('u.name')
            ->get(['pe.*', 'u.name as emp_name', 'e.employee_id as emp_code', 'e.uan', 'e.esic_ip_number', 'e.tax_payer_id as pan',
                'e.account_number', 'e.bank_identifier_code as ifsc', 'e.bank_name', 'e.account_holder_name', 'd.name as department', 'cc.name as cost_center']);
    }

    public const REPORTS = ['register', 'bank', 'pf_ecr', 'esic', 'pt', 'lwf', 'tds', 'variance', 'journal', 'cost_centre', 'arrears'];

    /** @return array{0:string,1:string,2:string} filename, content type, body */
    public static function report(int $runId, string $type): array
    {
        $run = self::run($runId);
        $tag = $run->period ?: substr((string) $run->pay_period_start, 0, 7);
        $rows = self::entries($runId);
        switch ($type) {
            case 'register':
                $codes = [];
                foreach ($rows as $r) {
                    foreach (json_decode((string) $r->lines, true) ?: [] as $l) {
                        if ($l['source'] === 'salary') {
                            $codes[$l['code']] = $l['name'];
                        }
                    }
                }
                $out = [array_merge(['Employee ID', 'Name', 'Department', 'Days in period', 'Paid days', 'LOP days'], array_values($codes),
                    ['Arrears', 'Adjustments', 'Gross', 'PF (employee)', 'ESIC (employee)', 'Professional tax', 'LWF', 'TDS', 'Loan recovery', 'Other deductions',
                        'Net pay', 'PF (employer)', 'ESIC (employer)', 'LWF (employer)', 'Employer cost'])];
                foreach ($rows as $r) {
                    $by = [];
                    foreach (json_decode((string) $r->lines, true) ?: [] as $l) {
                        if ($l['source'] === 'salary') {
                            $by[$l['code']] = $l['amount'];
                        }
                    }
                    $out[] = array_merge([$r->emp_code, $r->emp_name, $r->department, $r->period_days, $r->paid_days, $r->lop_days],
                        array_map(fn ($c) => $by[$c] ?? 0, array_keys($codes)),
                        [$r->arrears, $r->adjustments, $r->gross_pay, $r->pf_employee, $r->esic_employee, $r->pt, $r->lwf_employee, $r->tds, $r->loan_recovery,
                            $r->other_deductions, $r->net_pay, $r->pf_employer_epf + $r->pf_employer_eps, $r->esic_employer, $r->lwf_employer, $r->employer_cost]);
                }

                return ["salary-register-{$tag}.csv", 'text/csv', self::csv($out)];
            case 'bank':
                $out = [['Beneficiary name', 'Account number', 'IFSC', 'Bank', 'Amount', 'Narration']];
                foreach ($rows as $r) {
                    if ((float) $r->net_pay > 0) {
                        $out[] = [$r->account_holder_name ?: $r->emp_name, (string) $r->account_number, (string) $r->ifsc, (string) $r->bank_name,
                            number_format((float) $r->net_pay, 2, '.', ''), 'Salary ' . date('M Y', strtotime($tag . '-01'))];
                    }
                }

                return ["bank-transfer-{$tag}.csv", 'text/csv', self::csv($out)];
            case 'pf_ecr':
                $lines = [];
                foreach ($rows as $r) {
                    if ((float) $r->pf_employee <= 0) {
                        continue;
                    }
                    $edli = min((float) $r->pf_wage, 15000);
                    $eps = (float) $r->pf_employer_eps > 0 ? $edli : 0;
                    $lines[] = implode('#~#', [(string) $r->uan, strtoupper((string) $r->emp_name), round((float) $r->gross_pay), round((float) $r->pf_wage),
                        round($eps), round($edli), round((float) $r->pf_employee), round((float) $r->pf_employer_eps), round((float) $r->pf_employer_epf),
                        (int) round((float) $r->lop_days + (float) $r->not_employed_days), 0]);
                }

                return ["pf-ecr-{$tag}.txt", 'text/plain', implode("\n", $lines) . ($lines ? "\n" : '')];
            case 'esic':
                $out = [['IP Number', 'IP Name', 'No. of days', 'Total monthly wages', 'Reason code', 'Last working day']];
                foreach ($rows as $r) {
                    if ((float) $r->esic_employee > 0 || (float) $r->esic_employer > 0) {
                        $out[] = [(string) $r->esic_ip_number, $r->emp_name, (int) floor((float) $r->paid_days), round((float) $r->esi_wage, 2), 0, ''];
                    }
                }

                return ["esic-{$tag}.csv", 'text/csv', self::csv($out)];
            case 'pt':
                $out = [['State', 'Employee ID', 'Name', 'Gross', 'Professional tax']];
                foreach ($rows as $r) {
                    if ((float) $r->pt > 0) {
                        $out[] = [$r->state, $r->emp_code, $r->emp_name, $r->gross_pay, $r->pt];
                    }
                }

                return ["professional-tax-{$tag}.csv", 'text/csv', self::csv($out)];
            case 'lwf':
                $out = [['State', 'Employee ID', 'Name', 'Employee share', 'Employer share']];
                foreach ($rows as $r) {
                    if ((float) $r->lwf_employee + (float) $r->lwf_employer > 0) {
                        $out[] = [$r->state, $r->emp_code, $r->emp_name, $r->lwf_employee, $r->lwf_employer];
                    }
                }

                return ["lwf-{$tag}.csv", 'text/csv', self::csv($out)];
            case 'tds':
                $out = [['Employee ID', 'Name', 'PAN', 'Regime', 'Taxable this month', 'Projected annual taxable income', 'Annual tax', 'TDS this month']];
                foreach ($rows as $r) {
                    $t = json_decode((string) $r->tax, true) ?: [];
                    $out[] = [$r->emp_code, $r->emp_name, (string) $r->pan, strtoupper($t['regime'] ?? ''), $r->taxable_income,
                        $t['income']['taxable'] ?? '', $t['tax']['total'] ?? '', $r->tds];
                }

                return ["tds-{$tag}.csv", 'text/csv', self::csv($out)];
            case 'variance':
                $out = [['Employee ID', 'Name', 'Net pay', 'Variance % vs last month', 'Exceptions']];
                foreach ($rows as $r) {
                    $out[] = [$r->emp_code, $r->emp_name, $r->net_pay, $r->variance_pct ?? '',
                        implode('; ', array_column(json_decode((string) $r->exceptions, true) ?: [], 'message'))];
                }

                return ["payroll-variance-{$tag}.csv", 'text/csv', self::csv($out)];
            case 'journal':
                $sum = fn (string $col) => round((float) $rows->sum($col), 2);
                $pfPayable = round($sum('pf_employee') + $sum('pf_employer_epf') + $sum('pf_employer_eps') + $sum('pf_edli') + $sum('pf_admin'), 2);
                $out = [['Account', 'Debit', 'Credit'],
                    ['Salaries and wages', $sum('gross_pay'), ''],
                    ['Employer PF, EDLI and admin charges', round($sum('pf_employer_epf') + $sum('pf_employer_eps') + $sum('pf_edli') + $sum('pf_admin'), 2), ''],
                    ['Employer ESIC', $sum('esic_employer'), ''],
                    ['Employer LWF', $sum('lwf_employer'), ''],
                    ['Net salary payable', '', $sum('net_pay')],
                    ['PF payable', '', $pfPayable],
                    ['ESIC payable', '', round($sum('esic_employee') + $sum('esic_employer'), 2)],
                    ['Professional tax payable', '', $sum('pt')],
                    ['LWF payable', '', round($sum('lwf_employee') + $sum('lwf_employer'), 2)],
                    ['TDS payable (salary)', '', $sum('tds')],
                    ['Loans and advances to employees', '', $sum('loan_recovery')],
                    ['Other recoveries', '', $sum('other_deductions')],
                ];

                return ["payroll-journal-{$tag}.csv", 'text/csv', self::csv($out)];
            case 'cost_centre':
                $groups = [];
                foreach ($rows as $r) {
                    $k = ($r->cost_center ?: 'Unassigned') . '|' . ($r->department ?: 'Unassigned');
                    $groups[$k] ??= ['n' => 0, 'gross' => 0.0, 'cost' => 0.0];
                    $groups[$k]['n']++;
                    $groups[$k]['gross'] += (float) $r->gross_pay;
                    $groups[$k]['cost'] += (float) $r->employer_cost;
                }
                $out = [['Cost centre', 'Department', 'Employees', 'Gross', 'Employer cost']];
                foreach ($groups as $k => $g) {
                    [$cc, $dept] = explode('|', $k);
                    $out[] = [$cc, $dept, $g['n'], round($g['gross'], 2), round($g['cost'], 2)];
                }

                return ["cost-centre-{$tag}.csv", 'text/csv', self::csv($out)];
            case 'arrears':
                $out = [['Employee', 'Month', 'Revision effective from', 'Arrear amount']];
                foreach (DB::table('payroll_arrears as a')->join('payroll_entries as pe', 'pe.id', '=', 'a.paid_entry_id')
                    ->join('users as u', 'u.id', '=', 'a.employee_id')->join('salary_revisions as sr', 'sr.id', '=', 'a.revision_id')
                    ->where('pe.payroll_run_id', $runId)->orderBy('u.name')->orderBy('a.period')
                    ->get(['u.name', 'a.period', 'sr.effective_from', 'a.amount']) as $a) {
                    $out[] = [$a->name, $a->period, $a->effective_from, $a->amount];
                }

                return ["retro-difference-{$tag}.csv", 'text/csv', self::csv($out)];
        }
        throw ValidationException::withMessages(['type' => 'Unknown report.']);
    }

    /** Current approved CTC of every employee in scope. */
    public static function ctcMaster(ApiContext $ctx): array
    {
        $users = Attendance::scopeUsers($ctx);
        $out = [['Employee ID', 'Name', 'Department', 'Structure', 'Annual CTC', 'Monthly gross', 'Effective from']];
        foreach (DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->leftJoin('departments as d', 'd.id', '=', 'e.department_id')
            ->whereIn('e.user_id', $users ?: [0])->orderBy('u.name')->get(['e.user_id', 'e.employee_id', 'u.name', 'd.name as department']) as $emp) {
            $rev = PayrollEngine::revisionFor((int) $emp->user_id, now()->toDateString());
            $structure = $rev && $rev->structure_id ? DB::table('salary_structures')->where('id', $rev->structure_id)->value('name') : null;
            $out[] = [$emp->employee_id, $emp->name, $emp->department, $structure, $rev->annual_ctc ?? '', $rev->monthly_gross ?? '', $rev->effective_from ?? ''];
        }

        return ['ctc-master-' . now()->toDateString() . '.csv', 'text/csv', self::csv($out)];
    }
}
