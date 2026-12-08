<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payroll & Compliance modules (applied after LeaveEngine; skipped until the payroll migration has run).
 *
 *   salaryComponents   + code, formula, PF / ESIC / PT flags, part of CTC, proration, reimbursement group
 *   salaryStructures   ordered components; preview a CTC; version bumps when components change
 *   salaryRevisions    effective-dated CTC with maker-checker approval; drives payroll, arrears and history
 *   payrollRuns        regular / off-cycle / F&F runs with the full control lifecycle (PayrollControl)
 *   payrollEntries     per-employee results of a run (read-only, ?parentId=run)
 *   payrollAdjustments bonus, incentive, arrears, overtime, reimbursement, deductions (approved, then paid by payroll)
 *   employeeLoans      loans / salary advances recovered as EMIs
 *   taxDeclarations    regime choice and investment declaration (employee self-service, HR review, proofs)
 *   statutoryRules     company-editable PF / ESIC / PT / LWF / income-tax / payroll settings
 *   complianceItems    compliance calendar (challans, returns, Form 16) with status and challan details
 */
class Payroll
{
    private const RESERVED = ['CTC', 'ANNUAL_CTC', 'GROSS', 'REMAINDER', 'ARREARS', 'OT', 'AND', 'OR'];

    public static function ready(): bool
    {
        return SchemaCache::hasTable('salary_revisions') && SchemaCache::hasColumn('payroll_entries', 'engine');
    }

    private static function companyOf(ModuleEngine $e): int
    {
        return (int) $e->ctx->companyId;
    }

    private static function period(?string $value, string $key = 'period'): string
    {
        $value = trim((string) $value);
        if (! preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $value)) {
            throw ValidationException::withMessages([$key => 'Use the month as YYYY-MM (for example 2026-12).']);
        }

        return $value;
    }

    /** A month whose regular payroll is final cannot take new inputs. */
    private static function assertPeriodOpen(ModuleEngine $e, string $period, string $key = 'period'): void
    {
        $q = DB::table('payroll_runs')->where('period', $period)->where('run_type', 'regular')->whereIn('status', ['approved', 'locked', 'released']);
        $e->applyTenantScope($q, 'payroll_runs', 'payroll_runs');
        if ($q->exists()) {
            throw ValidationException::withMessages([$key => 'Payroll for ' . date('F Y', strtotime($period . '-01')) . ' is already approved. Use the next month or an off-cycle run.']);
        }
    }

    private static function notOwn(string $table, int $id, ModuleEngine $e, string $what = 'approve'): void
    {
        if ((int) DB::table($table)->where('id', $id)->value('employee_id') === (int) $e->ctx->user->id) {
            throw ValidationException::withMessages(['_' => "You cannot {$what} your own record."]);
        }
    }

    private static function makerChecker(string $table, int $id, ModuleEngine $e): void
    {
        $settings = Statutory::rule(self::companyOf($e), 'payroll');
        if (! empty($settings['maker_checker']) && $e->ctx->tier !== 'company'
            && (int) DB::table($table)->where('id', $id)->value('created_by') === (int) $e->ctx->user->id) {
            throw ValidationException::withMessages(['_' => 'Maker-checker: someone other than the person who entered it must approve.']);
        }
    }

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $defs['salaryComponents'] = self::components($defs['salaryComponents']);
        $defs['salaryStructures'] = self::structuresDef();
        $defs['salaryRevisions'] = self::revisionsDef();
        $defs['payrollRuns'] = self::runs($defs['payrollRuns']);
        $defs['payrollEntries'] = self::entriesDef();
        $defs['payrollAdjustments'] = self::adjustmentsDef();
        $defs['employeeLoans'] = self::loansDef();
        $defs['taxDeclarations'] = self::declarationsDef();
        $defs['statutoryRules'] = self::rulesDef();
        $defs['complianceItems'] = self::complianceDef();
        $defs['payroll']['fields']['paidDays'] = F::expr('(select p.paid_days from payroll_entries p where p.id = t.payroll_entry_id)', 'number');
        $defs['payroll']['fields']['tds'] = F::expr('(select p.tds from payroll_entries p where p.id = t.payroll_entry_id)', 'number');

        return $defs;
    }

    // ================================================================== components & structures

    private static function components(array $def): array
    {
        $def['fields'] += [
            'code' => F::col('code'),
            'formula' => F::col('formula'),
            'taxable' => F::bool('is_taxable'),
            'pfApplicable' => F::bool('pf_applicable'),
            'esiApplicable' => F::bool('esi_applicable'),
            'ptApplicable' => F::bool('pt_applicable'),
            'partOfCtc' => F::bool('part_of_ctc'),
            'prorate' => F::bool('prorate'),
            'group' => F::col('component_group', null, ['values' => ['regular', 'reimbursement']]),
            'sequence' => F::col('sequence', 'int'),
        ];
        $base = $def['derive'] ?? null;
        $def['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($base) {
            $row = $base ? $base($row, $input, $creating, $e, $id) : $row;
            $cur = $id ? DB::table('salary_components')->find($id) : null;
            $name = $row['name'] ?? $cur->name ?? '';
            $code = strtoupper(trim((string) ($row['code'] ?? $cur->code ?? '')));
            if ($code === '') {
                $code = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string) $name), '_'));
            }
            if (! preg_match('/^[A-Z][A-Z0-9_]{0,29}$/', $code)) {
                throw ValidationException::withMessages(['code' => 'Code must start with a letter and use only A–Z, 0–9 and _ (max 30).']);
            }
            if (in_array($code, self::RESERVED, true)) {
                throw ValidationException::withMessages(['code' => "{$code} is reserved. Pick another code."]);
            }
            $q = DB::table('salary_components as c')->whereRaw('upper(c.code) = ?', [$code])->when($id, fn ($w) => $w->where('c.id', '!=', $id));
            $e->applyTenantScope($q, 'salary_components', 'c');
            if ($q->exists()) {
                throw ValidationException::withMessages(['code' => "Another component already uses the code {$code}."]);
            }
            $row['code'] = $code;
            $formula = array_key_exists('formula', $row) ? trim((string) $row['formula']) : (string) ($cur->formula ?? '');
            if ($formula !== '') {
                $codes = DB::table('salary_components as c');
                $e->applyTenantScope($codes, 'salary_components', 'c');
                $known = array_merge(['CTC', 'ANNUAL_CTC', 'GROSS', 'BASIC'], $codes->pluck('code')->filter()->map(fn ($v) => strtoupper($v))->all());
                Formula::validate($formula, array_diff($known, [$code]), 'formula');
                $row['formula'] = Formula::isRemainder($formula) ? 'REMAINDER' : $formula;
            } elseif (array_key_exists('formula', $row)) {
                $row['formula'] = null;
            }
            if ($creating) {
                $row['company_id'] = $e->ctx->companyId;
            }

            return $row;
        };
        $def['unique'] = [];

        return $def;
    }

    private static function componentIds(ModuleEngine $e, string $names): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $names))) as $name) {
            $q = DB::table('salary_components as c')->where(fn ($w) => $w->whereRaw('lower(c.name) = ?', [strtolower($name)])->orWhereRaw('upper(c.code) = ?', [strtoupper($name)]));
            $e->applyTenantScope($q, 'salary_components', 'c');
            $id = $q->value('c.id');
            if (! $id) {
                throw ValidationException::withMessages(['components' => "Unknown salary component \"{$name}\"."]);
            }
            $out[] = (int) $id;
        }

        return array_values(array_unique($out));
    }

    private static function structuresDef(): array
    {
        return [
            'title' => 'Salary Structures', 'table' => 'salary_structures', 'employee' => 'hidden',
            'formConfig' => ['labels' => ['name' => 'Name', 'code' => 'Code', 'components' => 'Components', 'description' => 'Description'], 'locked' => ['name', 'components']],
            'fields' => [
                'name' => F::col('name'),
                'code' => F::col('code'),
                'components' => F::expr("(select string_agg(c.name, ', ' order by x.ord) from jsonb_array_elements_text(coalesce(t.components::jsonb, '[]'::jsonb)) with ordinality as x(id, ord) join salary_components c on c.id::text = x.id)", null, true) + ['options' => function (ModuleEngine $e) {
                    $q = DB::table('salary_components as c')->where('c.status', 'active')->orderBy('c.sequence')->orderBy('c.name');
                    $e->applyTenantScope($q, 'salary_components', 'c');

                    return $q->get(['c.name', 'c.type'])->reject(fn ($c) => PayrollEngine::isStatutory((object) ['type' => $c->type, 'name' => $c->name]))->pluck('name')->all();
                }],
                'employerPfInCtc' => F::bool('employer_pf_in_ctc'),
                'employerEsiInCtc' => F::bool('employer_esi_in_ctc'),
                'version' => F::expr('t.version', 'int'),
                'employees' => F::expr("(select count(distinct r.employee_id) from salary_revisions r where r.structure_id = t.id and r.status = 'approved')", 'int'),
                'description' => F::col('description'),
            ],
            'status' => F::statusCol('status', ['active', 'inactive']),
            'unique' => ['name'],
            'protect' => ['salary_revisions' => 'structure_id'],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                if (array_key_exists('components', $input)) {
                    $ids = self::componentIds($e, (string) $input['components']);
                    if (! $ids) {
                        throw ValidationException::withMessages(['components' => 'Pick at least one component.']);
                    }
                    $row['components'] = json_encode($ids);
                    if ($id && json_encode(array_map('intval', json_decode((string) DB::table('salary_structures')->where('id', $id)->value('components'), true) ?: [])) !== $row['components']) {
                        $row['version'] = (int) DB::table('salary_structures')->where('id', $id)->value('version') + 1;
                    }
                } elseif ($creating) {
                    throw ValidationException::withMessages(['components' => 'Pick at least one component.']);
                }
                unset($row['components_expr']);
                // dry run: formulas, references and cycles must work
                $probe = (object) ['components' => $row['components'] ?? DB::table('salary_structures')->where('id', $id)->value('components'),
                    'employer_pf_in_ctc' => $row['employer_pf_in_ctc'] ?? true, 'employer_esi_in_ctc' => $row['employer_esi_in_ctc'] ?? true];
                PayrollEngine::breakdown(self::companyOf($e), $probe, 1200000);
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
            'rowActions' => [
                'preview' => ['label' => 'Preview a CTC', 'icon' => 'eye', 'ability' => 'read',
                    'fields' => [F::field('annualCtc', 'Annual CTC (₹)', 'money', ['required' => true])],
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $ctc = (float) str_replace([',', '₹', ' '], '', (string) $input['annualCtc']);
                        if ($ctc <= 0) {
                            throw ValidationException::withMessages(['annualCtc' => 'Enter the annual CTC.']);
                        }
                        $b = PayrollEngine::breakdown(self::companyOf($e), DB::table('salary_structures')->find($id), $ctc);
                        $parts = array_map(fn ($l) => "{$l['name']} ₹" . number_format($l['monthly']), $b['lines']);

                        return ['message' => 'Monthly: ' . implode(' · ', $parts) . ' · Employer PF ₹' . number_format($b['employerPf']) . ' · Employer ESIC ₹' . number_format($b['employerEsi']),
                            'data' => ['breakdown' => $b]];
                    }],
            ],
        ];
    }

    // ================================================================== revisions

    private static function revisionsDef(): array
    {
        return [
            'title' => 'Salary Revisions', 'table' => 'salary_revisions', 'lockAfterDecision' => true,
            'formConfig' => ['labels' => ['employee' => 'Employee', 'structure' => 'Structure', 'annualCtc' => 'Annual CTC', 'effectiveFrom' => 'Effective from',
                'reason' => 'Reason', 'note' => 'Note'], 'locked' => ['employee', 'structure', 'annualCtc', 'effectiveFrom']],
            'fields' => [
                'employee' => F::user('employee_id'),
                'structure' => F::ref('salary_structures', 'structure_id', 'r.name', false),
                'annualCtc' => F::num('annual_ctc'),
                'effectiveFrom' => F::date('effective_from'),
                'reason' => F::col('reason', null, ['values' => ['joining', 'annual', 'promotion', 'correction', 'other']]),
                'monthlyGross' => F::expr('t.monthly_gross', 'number'),
                'previousCtc' => F::expr('t.previous_ctc', 'number'),
                'change' => F::expr("case when coalesce(t.previous_ctc, 0) > 0 then round((t.annual_ctc - t.previous_ctc) / t.previous_ctc * 100, 1) end", 'number'),
                'breakup' => F::expr("(select string_agg((j->>'name') || ' ' || (j->>'monthly'), ' · ') from json_array_elements(coalesce(t.breakdown::json, '[]'::json)) j where j->>'kind' = 'earning')"),
                'note' => F::col('note'),
                'approvedBy' => F::expr('(select u.name from users u where u.id = t.approved_by)'),
                'rejectionReason' => F::expr('t.rejection_reason'),
            ],
            'status' => F::statusCol('status', ['pending', 'approved', 'rejected']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('salary_revisions')->find($id) : null;
                $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? 0);
                $structureId = $row['structure_id'] ?? $cur->structure_id ?? null;
                $ctc = (float) ($row['annual_ctc'] ?? $cur->annual_ctc ?? 0);
                $from = $row['effective_from'] ?? $cur->effective_from ?? null;
                if (! $emp) {
                    throw ValidationException::withMessages(['employee' => 'Pick the employee.']);
                }
                if (! $structureId) {
                    throw ValidationException::withMessages(['structure' => 'Pick a salary structure.']);
                }
                if ($ctc <= 0 || $ctc > 1000000000) {
                    throw ValidationException::withMessages(['annualCtc' => 'Enter a valid annual CTC.']);
                }
                if (! $from) {
                    throw ValidationException::withMessages(['effectiveFrom' => 'Pick the date the salary applies from.']);
                }
                if ($from > now()->addYear()->toDateString()) {
                    throw ValidationException::withMessages(['effectiveFrom' => 'The effective date can be at most one year ahead.']);
                }
                if (DB::table('salary_revisions')->where('employee_id', $emp)->where('effective_from', $from)->whereIn('status', ['pending', 'approved'])
                    ->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                    throw ValidationException::withMessages(['effectiveFrom' => 'This employee already has a revision effective on that date.']);
                }
                $structure = DB::table('salary_structures')->find($structureId);
                $b = PayrollEngine::breakdown(self::companyOf($e), $structure, $ctc);
                $row['breakdown'] = json_encode($b['lines']);
                $row['monthly_gross'] = $b['gross'];
                $row['structure_version'] = (int) $structure->version;
                $prev = DB::table('salary_revisions')->where('employee_id', $emp)->where('status', 'approved')->where('effective_from', '<', $from)
                    ->when($id, fn ($q) => $q->where('id', '!=', $id))->orderByDesc('effective_from')->value('annual_ctc');
                $row['previous_ctc'] = $prev;
                if ($creating) {
                    $row['status'] = 'pending';
                    $row['company_id'] = $e->ctx->companyId;
                    $row['reason'] ??= $prev ? 'annual' : 'joining';
                }

                return $row;
            },
            'rowActions' => [
                'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-employee-salaries'],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        self::notOwn('salary_revisions', $id, $e);
                        self::makerChecker('salary_revisions', $id, $e);
                        $rev = DB::table('salary_revisions')->find($id);
                        DB::table('salary_revisions')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $e->ctx->user->id,
                            'approved_at' => now(), 'updated_at' => now()]);
                        self::syncLegacySalary((int) $rev->employee_id, $e);
                        $back = $rev->effective_from < now()->startOfMonth()->toDateString();

                        return 'Salary revision approved' . ($back ? ' — arrears for earlier finalised months are paid in the next payroll' : '');
                    }],
                'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => ['edit-employee-salaries'],
                    'fields' => [F::field('reason', 'Reason', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        self::notOwn('salary_revisions', $id, $e, 'reject');
                        DB::table('salary_revisions')->where('id', $id)->update(['status' => 'rejected', 'rejection_reason' => $input['reason'],
                            'approved_by' => $e->ctx->user->id, 'approved_at' => now(), 'updated_at' => now()]);

                        return 'Salary revision rejected';
                    }],
            ],
        ];
    }

    /** Keep the old employee_salaries row (used by older screens and F&F) in step with today's revision. */
    private static function syncLegacySalary(int $userId, ModuleEngine $e): void
    {
        $rev = PayrollEngine::revisionFor($userId, now()->toDateString());
        if (! $rev) {
            return;
        }
        $basic = 0.0;
        foreach (json_decode((string) $rev->breakdown, true) ?: [] as $l) {
            if (($l['code'] ?? '') === 'BASIC') {
                $basic = (float) $l['monthly'];
            }
        }
        $basic = $basic > 0 ? $basic : (float) $rev->monthly_gross;
        $existing = DB::table('employee_salaries')->where('employee_id', $userId)->first();
        $values = ['basic_salary' => $basic, 'is_active' => true, 'notes' => 'From salary revision effective ' . $rev->effective_from, 'updated_at' => now()];
        if ($existing) {
            DB::table('employee_salaries')->where('id', $existing->id)->update($values);
        } else {
            DB::table('employee_salaries')->insert($values + ['employee_id' => $userId, 'components' => '[]', 'calculation_status' => 'calculated',
                'created_by' => $e->ctx->user->id, 'created_at' => now()]);
        }
    }

    // ================================================================== runs

    private static function runs(array $def): array
    {
        $def['fields'] += [
            'runType' => F::col('run_type', null, ['values' => ['regular', 'off_cycle', 'fnf']]),
            'deductions' => F::num('total_deductions'),
            'tds' => F::expr("coalesce((t.totals::json->>'tds')::numeric, 0)", 'number'),
            'employerCost' => F::expr("coalesce((t.totals::json->>'employer_cost')::numeric, 0)", 'number'),
            'errors' => F::expr("coalesce((t.totals::json->>'errors')::int, 0)", 'int'),
            'warnings' => F::expr("coalesce((t.totals::json->>'warnings')::int, 0)", 'int'),
            'submittedBy' => F::expr('(select u.name from users u where u.id = t.submitted_by)'),
            'approvedBy' => F::expr('(select u.name from users u where u.id = t.approved_by)'),
            'rollbackRequested' => F::expr("case when t.rollback_requested_by is null then null else (select u.name from users u where u.id = t.rollback_requested_by) || ': ' || coalesce(t.rollback_reason, '') end"),
        ];
        $def['form'][] = F::field('runType', 'Run type', 'select', ['options' => ['Regular', 'Off Cycle', 'Fnf'], 'default' => 'Regular',
            'help' => 'Regular = monthly salary. Off-cycle = approved one-time payments only. F&F = approved full & final settlements.']);
        $base = $def['derive'] ?? null;
        $def['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($base) {
            $row = $base ? $base($row, $input, $creating, $e, $id) : $row;
            if (! $creating) {
                $status = DB::table('payroll_runs')->where('id', $id)->value('status');
                if ($status !== 'draft') {
                    throw ValidationException::withMessages(['_' => 'Only a draft payroll can be edited. Reopen or roll it back first.']);
                }
            }
            $start = $row['pay_period_start'] ?? null;
            $end = $row['pay_period_end'] ?? null;
            if ($start && $end && $end < $start) {
                throw ValidationException::withMessages(['periodEnd' => 'The period ends before it starts.']);
            }
            if ($start && $end && substr($start, 0, 7) !== substr($end, 0, 7)) {
                throw ValidationException::withMessages(['periodEnd' => 'A payroll period must be within one calendar month.']);
            }
            if ($start) {
                $row['period'] = substr($start, 0, 7);
            }
            if ($creating) {
                $row['company_id'] = $e->ctx->companyId;
                $row['run_type'] ??= 'regular';
            }

            return $row;
        };
        $def['delete'] = function (int $id) {
            $status = DB::table('payroll_runs')->where('id', $id)->value('status');
            if (! in_array($status, ['draft', 'cancelled'], true)) {
                throw ValidationException::withMessages(['_' => 'Only a draft payroll can be deleted. Roll it back first.']);
            }
            DB::table('payroll_runs')->where('id', $id)->delete();
        };
        $process = ['process-payroll-runs'];
        $approve = ['approve-payroll-runs'];
        $is = fn (string ...$s) => fn (array $r) => in_array($r['status'], $s, true);
        $def['rowActions'] = [
            'process' => ['label' => 'Process payroll', 'icon' => 'arrow-up-circle', 'tone' => 'primary', 'admin' => true, 'permission' => $process,
                'confirm' => 'Calculate salaries, statutory deductions and TDS for this period?', 'visible' => $is('Draft', 'Processed'),
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $r = PayrollEngine::process($id, $e->ctx);

                    return "Processed {$r['employees']} employee(s): {$r['errors']} error(s), {$r['warnings']} warning(s). Net pay ₹" . number_format($r['net'], 2);
                }],
            'submit' => ['label' => 'Submit for approval', 'icon' => 'arrow-up-circle', 'admin' => true, 'permission' => $process,
                'fields' => [F::field('note', 'Note for the approver', 'textarea')], 'visible' => $is('Processed'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => PayrollControl::submit($id, $input, $e)],
            'approve' => ['label' => 'Approve payroll', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => $approve,
                'fields' => [F::field('note', 'Comments', 'textarea')], 'visible' => $is('Submitted'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => PayrollControl::approve($id, $input, $e)],
            'reject' => ['label' => 'Send back', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => $approve,
                'fields' => [F::field('reason', 'Reason', 'textarea', ['required' => true])], 'visible' => $is('Submitted'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => PayrollControl::reject($id, $input, $e)],
            'lock' => ['label' => 'Lock payroll', 'icon' => 'lock', 'admin' => true, 'permission' => $approve,
                'confirm' => 'Lock this payroll? Attendance for the month is locked, loans and adjustments are posted and challans are added to the compliance calendar.',
                'visible' => $is('Approved'), 'handle' => fn (int $id, array $input, ModuleEngine $e) => PayrollControl::lock($id, $input, $e)],
            'release' => ['label' => 'Release & publish payslips', 'icon' => 'send', 'tone' => 'primary', 'admin' => true, 'permission' => $approve,
                'visible' => $is('Locked'), 'handle' => fn (int $id, array $input, ModuleEngine $e) => PayrollControl::release($id, $input, $e)],
            'reopen' => ['label' => 'Reopen', 'icon' => 'rotate-ccw', 'admin' => true, 'permission' => ['reopen-payroll-runs'],
                'fields' => [F::field('reason', 'Reason for reopening', 'textarea', ['required' => true])], 'visible' => $is('Approved', 'Locked'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => PayrollControl::reopen($id, $input, $e)],
            'requestRollback' => ['label' => 'Request rollback', 'icon' => 'rotate-ccw', 'tone' => 'danger', 'admin' => true, 'permission' => ['rollback-payroll-runs'],
                'fields' => [F::field('reason', 'Reason', 'textarea', ['required' => true])],
                'visible' => fn (array $r) => in_array($r['status'], ['Processed', 'Submitted', 'Approved', 'Locked', 'Released'], true) && empty($r['rollbackRequested']),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => PayrollControl::requestRollback($id, $input, $e)],
            'approveRollback' => ['label' => 'Approve rollback', 'icon' => 'check', 'tone' => 'danger', 'admin' => true, 'permission' => ['rollback-payroll-runs'],
                'confirm' => 'Roll this payroll back to draft? Entries and payslips are deleted and posted loans, adjustments and locks are reversed.',
                'visible' => fn (array $r) => ! empty($r['rollbackRequested']),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => PayrollControl::approveRollback($id, $input, $e)],
            'cancelRollback' => ['label' => 'Withdraw rollback request', 'icon' => 'x', 'admin' => true, 'permission' => ['rollback-payroll-runs'],
                'visible' => fn (array $r) => ! empty($r['rollbackRequested']),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => PayrollControl::cancelRollback($id, $input, $e)],
            // runs finished by the old engine keep their payslip button
            'generatePayslips' => $def['rowActions']['generatePayslips'] + ['visible' => $is('Completed')],
        ];
        $def['rowActions']['generatePayslips']['visible'] = $is('Completed');

        return $def;
    }

    private static function entriesDef(): array
    {
        return [
            'title' => 'Payroll Entries', 'table' => 'payroll_entries', 'employee' => 'hidden', 'actions' => ['read'],
            'parent' => 'payroll_run_id',
            'scope' => function ($q, ModuleEngine $e) {
                $q->whereIn('t.payroll_run_id', function ($s) use ($e) {
                    $s->from('payroll_runs as pr')->select('pr.id');
                    $e->applyTenantScope($s, 'payroll_runs', 'pr');
                });
            },
            'fields' => [
                'employee' => F::user('employee_id'),
                'paidDays' => F::expr('t.paid_days', 'number'),
                'lopDays' => F::expr('t.lop_days', 'number'),
                'gross' => F::expr('t.gross_pay', 'number'),
                'pf' => F::expr('t.pf_employee', 'number'),
                'esic' => F::expr('t.esic_employee', 'number'),
                'pt' => F::expr('t.pt', 'number'),
                'tds' => F::expr('t.tds', 'number'),
                'otherDeductions' => F::expr('t.lwf_employee + t.loan_recovery + t.other_deductions', 'number'),
                'net' => F::expr('t.net_pay', 'number'),
                'employerCost' => F::expr('t.employer_cost', 'number'),
                'arrears' => F::expr('t.arrears', 'number'),
                'variance' => F::expr('t.variance_pct', 'number'),
                'state' => F::expr('t.state'),
                'exceptions' => F::expr("(select string_agg(x->>'message', '; ') from json_array_elements(coalesce(t.exceptions::json, '[]'::json)) x)"),
                'breakup' => F::expr("(select string_agg((x->>'name') || ' ' || (x->>'amount'), ' · ') from json_array_elements(coalesce(t.lines::json, '[]'::json)) x)"),
            ],
            'status' => F::statusExpr("case when t.exceptions::text like '%\"severity\":\"error\"%' then 'Error' when coalesce(json_array_length(t.exceptions::json), 0) > 0 then 'Warning' else 'Ok' end",
                ['Ok', 'Warning', 'Error']),
        ];
    }

    // ================================================================== inputs

    private static function adjustmentsDef(): array
    {
        return [
            'title' => 'Payroll Adjustments', 'table' => 'payroll_adjustments', 'employee' => 'read', 'lockAfterDecision' => true,
            'formConfig' => ['labels' => ['employee' => 'Employee', 'period' => 'Month', 'kind' => 'Kind', 'amount' => 'Amount', 'note' => 'Note'],
                'locked' => ['employee', 'period', 'kind', 'amount']],
            'fields' => [
                'employee' => F::user('employee_id'),
                'period' => F::col('period'),
                'kind' => F::col('kind', null, ['values' => array_merge(PayrollEngine::EARNING_KINDS, PayrollEngine::DEDUCTION_KINDS)]),
                'amount' => F::num('amount'),
                'taxable' => F::bool('taxable'),
                'pfApplicable' => F::bool('pf_applicable'),
                'note' => F::col('note'),
                'payrollRun' => F::expr('(select r.title from payroll_runs r where r.id = t.payroll_run_id)'),
            ],
            'status' => F::statusCol('status', ['pending', 'approved', 'rejected', 'paid']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('payroll_adjustments')->find($id) : null;
                if ($cur && $cur->status !== 'pending') {
                    throw ValidationException::withMessages(['_' => 'Only a pending adjustment can be changed.']);
                }
                $period = self::period($row['period'] ?? $cur->period ?? null);
                self::assertPeriodOpen($e, $period);
                $row['period'] = $period;
                $amount = (float) ($row['amount'] ?? $cur->amount ?? 0);
                if ($amount <= 0 || $amount > 100000000) {
                    throw ValidationException::withMessages(['amount' => 'Enter a positive amount.']);
                }
                $kind = $row['kind'] ?? $cur->kind ?? null;
                if (! $kind) {
                    throw ValidationException::withMessages(['kind' => 'Pick the kind of adjustment.']);
                }
                if ($creating && ! array_key_exists('taxable', $row)) {
                    $row['taxable'] = ! in_array($kind, ['reimbursement', 'deduction', 'recovery'], true);
                }
                if (in_array($kind, PayrollEngine::DEDUCTION_KINDS, true)) {
                    $row['taxable'] = false;
                    $row['pf_applicable'] = false;
                }
                if ($creating) {
                    $row['status'] = 'pending';
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
            'rowActions' => [
                'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-payroll-runs'],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        self::notOwn('payroll_adjustments', $id, $e);
                        self::makerChecker('payroll_adjustments', $id, $e);
                        DB::table('payroll_adjustments')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $e->ctx->user->id, 'approved_at' => now(), 'updated_at' => now()]);

                        return 'Adjustment approved — it is paid in the payroll of its month';
                    }],
                'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => ['edit-payroll-runs'],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        self::notOwn('payroll_adjustments', $id, $e, 'reject');
                        DB::table('payroll_adjustments')->where('id', $id)->update(['status' => 'rejected', 'approved_by' => $e->ctx->user->id, 'approved_at' => now(), 'updated_at' => now()]);

                        return 'Adjustment rejected';
                    }],
            ],
        ];
    }

    private static function loansDef(): array
    {
        return [
            'title' => 'Loans & Advances', 'table' => 'employee_loans', 'employee' => 'read', 'lockAfterDecision' => true,
            'formConfig' => ['labels' => ['employee' => 'Employee', 'kind' => 'Kind', 'principal' => 'Amount', 'emi' => 'Monthly instalment',
                'startPeriod' => 'First month', 'note' => 'Note'], 'locked' => ['employee', 'principal', 'emi', 'startPeriod']],
            'fields' => [
                'employee' => F::user('employee_id'),
                'kind' => F::col('kind', null, ['values' => ['loan', 'advance']]),
                'principal' => F::num('principal'),
                'emi' => F::num('emi'),
                'interestRate' => F::num('interest_rate'),
                'startPeriod' => F::col('start_period'),
                'balance' => F::expr('t.balance', 'number'),
                'repaid' => F::expr('(select coalesce(sum(r.amount), 0) from loan_repayments r where r.loan_id = t.id)', 'number'),
                'instalmentsLeft' => F::expr('case when t.emi > 0 then ceil(t.balance / t.emi) end', 'int'),
                'note' => F::col('note'),
            ],
            'status' => F::statusCol('status', ['pending', 'active', 'closed', 'rejected']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('employee_loans')->find($id) : null;
                if ($cur && $cur->status !== 'pending') {
                    throw ValidationException::withMessages(['_' => 'Only a pending loan can be changed.']);
                }
                $principal = (float) ($row['principal'] ?? $cur->principal ?? 0);
                $emi = (float) ($row['emi'] ?? $cur->emi ?? 0);
                if ($principal <= 0) {
                    throw ValidationException::withMessages(['principal' => 'Enter the amount.']);
                }
                if ($emi <= 0 || $emi > $principal) {
                    throw ValidationException::withMessages(['emi' => 'The monthly instalment must be more than 0 and not more than the amount.']);
                }
                $row['start_period'] = self::period($row['start_period'] ?? $cur->start_period ?? null, 'startPeriod');
                $row['balance'] = $principal;
                if ($creating) {
                    $row['status'] = 'pending';
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
            'rowActions' => [
                'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-payroll-runs'],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        self::notOwn('employee_loans', $id, $e);
                        self::makerChecker('employee_loans', $id, $e);
                        DB::table('employee_loans')->where('id', $id)->update(['status' => 'active', 'approved_by' => $e->ctx->user->id, 'approved_at' => now(), 'updated_at' => now()]);

                        return 'Approved — EMIs are recovered from payroll from the start month';
                    }],
                'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => ['edit-payroll-runs'],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        DB::table('employee_loans')->where('id', $id)->update(['status' => 'rejected', 'updated_at' => now()]);

                        return 'Loan rejected';
                    }],
                'close' => ['label' => 'Close (settled outside payroll)', 'icon' => 'check', 'admin' => true, 'permission' => ['edit-payroll-runs'],
                    'fields' => [F::field('note', 'How was it settled?', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => $r['status'] === 'Active',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $loan = DB::table('employee_loans')->find($id);
                        DB::table('employee_loans')->where('id', $id)->update(['status' => 'closed', 'balance' => 0, 'closed_at' => now(),
                            'note' => trim(($loan->note ? $loan->note . "\n" : '') . 'Closed: ' . $input['note']), 'updated_at' => now()]);

                        return 'Loan closed';
                    }],
            ],
        ];
    }

    // ================================================================== income tax

    private static function declarationsDef(): array
    {
        $fields = [
            'employee' => F::user('employee_id'),
            'fy' => F::col('fy'),
            'regime' => F::col('regime', null, ['values' => ['new', 'old']]),
            'rentMonthly' => F::num('rent_monthly'),
            'metro' => F::bool('metro'),
            'landlordPan' => F::col('landlord_pan'),
            'prevEmployerIncome' => F::num('prev_employer_income'),
            'prevEmployerTds' => F::num('prev_employer_tds'),
        ];
        foreach (Statutory::SECTIONS as $section => $label) {
            $fields['sec' . $section] = F::expr("coalesce((t.items::json->>'{$section}')::numeric, 0)", 'number', true);
        }
        $fields += [
            'totalDeclared' => F::expr("(select coalesce(sum(value::numeric), 0) from json_each_text(coalesce(t.items::json, '{}'::json)))", 'number'),
            'proofStatus' => F::expr('initcap(replace(t.proof_status, \'_\', \' \'))'),
            'reviewNote' => F::expr('t.review_note'),
        ];

        return [
            'title' => 'Tax Declarations', 'table' => 'tax_declarations', 'selfService' => true,
            'formConfig' => ['labels' => ['fy' => 'Financial year', 'regime' => 'Regime', 'rentMonthly' => 'Monthly rent', 'landlordPan' => 'Landlord PAN'],
                'locked' => ['fy', 'regime']],
            'fields' => $fields,
            'status' => F::statusCol('status', ['draft', 'submitted', 'approved', 'rejected']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('tax_declarations')->find($id) : null;
                if ($cur && $e->ctx->isEmployee() && ! in_array($cur->status, ['draft', 'rejected'], true)) {
                    throw ValidationException::withMessages(['_' => 'A submitted declaration can only be changed by HR (or after it is sent back).']);
                }
                if ($cur && $cur->status === 'approved') {
                    throw ValidationException::withMessages(['_' => 'An approved declaration is final. Ask HR to reject it first if it must change.']);
                }
                $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? ($e->ctx->isEmployee() ? $e->ctx->user->id : 0));
                if (! $emp) {
                    throw ValidationException::withMessages(['employee' => 'Pick the employee.']);
                }
                $row['employee_id'] = $emp;
                $fy = trim((string) ($row['fy'] ?? $cur->fy ?? Statutory::fy(now()->toDateString())));
                if (! preg_match('/^20\d\d-\d\d$/', $fy) || (int) substr($fy, 5, 2) !== ((int) substr($fy, 2, 2) + 1) % 100) {
                    throw ValidationException::withMessages(['fy' => 'Financial year looks like 2026-27.']);
                }
                $row['fy'] = $fy;
                $items = json_decode((string) ($cur->items ?? '{}'), true) ?: [];
                foreach (array_keys(Statutory::SECTIONS) as $section) {
                    if (array_key_exists('sec' . $section, $input)) {
                        $v = str_replace([',', '₹', ' '], '', (string) $input['sec' . $section]);
                        if ($v !== '' && (! is_numeric($v) || (float) $v < 0)) {
                            throw ValidationException::withMessages(['sec' . $section => 'Enter an amount in rupees.']);
                        }
                        $items[$section] = $v === '' ? 0 : round((float) $v, 2);
                    }
                }
                $row['items'] = json_encode(array_filter($items, fn ($v) => $v > 0));
                $rent = (float) ($row['rent_monthly'] ?? $cur->rent_monthly ?? 0);
                $pan = strtoupper(trim((string) ($row['landlord_pan'] ?? $cur->landlord_pan ?? '')));
                if ($rent * 12 > 100000 && $pan === '') {
                    throw ValidationException::withMessages(['landlordPan' => 'Landlord PAN is required when rent is more than ₹1,00,000 a year.']);
                }
                if ($pan !== '' && ! preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $pan)) {
                    throw ValidationException::withMessages(['landlordPan' => 'Enter a valid PAN (ABCDE1234F).']);
                }
                $row['landlord_pan'] = $pan ?: null;
                if ($creating) {
                    $row['status'] = 'draft';
                    $row['company_id'] = $e->ctx->companyId;
                    $row['regime'] ??= 'new';
                }
                if ($cur && $cur->status === 'rejected' && $e->ctx->isEmployee()) {
                    $row['status'] = 'draft';
                }

                return $row;
            },
            'unique' => [['employee_id', 'fy']],
            'rowActions' => [
                'submit' => ['label' => 'Submit to HR', 'icon' => 'send', 'tone' => 'primary', 'ability' => 'read',
                    'visible' => fn (array $r) => in_array($r['status'], ['Draft', 'Rejected'], true),
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        DB::table('tax_declarations')->where('id', $id)->update(['status' => 'submitted', 'updated_at' => now()]);

                        return 'Declaration submitted — payroll uses it for TDS from now on';
                    }],
                'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-employee-salaries'],
                    'fields' => [F::field('note', 'Note', 'textarea')], 'visible' => fn (array $r) => $r['status'] === 'Submitted',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        self::notOwn('tax_declarations', $id, $e);
                        DB::table('tax_declarations')->where('id', $id)->update(['status' => 'approved', 'approved_items' => DB::raw('items'),
                            'reviewed_by' => $e->ctx->user->id, 'reviewed_at' => now(), 'review_note' => $input['note'] ?? null, 'updated_at' => now()]);

                        return 'Declaration approved';
                    }],
                'reject' => ['label' => 'Send back', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => ['edit-employee-salaries'],
                    'fields' => [F::field('note', 'What needs to change?', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => in_array($r['status'], ['Submitted', 'Approved'], true),
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        self::notOwn('tax_declarations', $id, $e, 'reject');
                        DB::table('tax_declarations')->where('id', $id)->update(['status' => 'rejected', 'reviewed_by' => $e->ctx->user->id,
                            'reviewed_at' => now(), 'review_note' => $input['note'], 'updated_at' => now()]);

                        return 'Declaration sent back to the employee';
                    }],
                'submitProofs' => ['label' => 'Proofs submitted', 'icon' => 'upload', 'ability' => 'read',
                    'visible' => fn (array $r) => in_array($r['status'], ['Submitted', 'Approved'], true) && in_array($r['proofStatus'], ['Not Submitted', 'Rejected'], true),
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        DB::table('tax_declarations')->where('id', $id)->update(['proof_status' => 'submitted', 'updated_at' => now()]);

                        return 'Marked as submitted — upload the proofs under Documents (type: Investment proof)';
                    }],
                'verifyProofs' => ['label' => 'Verify proofs', 'icon' => 'check', 'admin' => true, 'permission' => ['edit-employee-salaries'],
                    'fields' => [F::field('outcome', 'Outcome', 'select', ['options' => ['Verified', 'Rejected'], 'required' => true]), F::field('note', 'Note', 'textarea')],
                    'visible' => fn (array $r) => $r['proofStatus'] === 'Submitted',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        self::notOwn('tax_declarations', $id, $e, 'verify');
                        $ok = strtolower((string) $input['outcome']) === 'verified';
                        DB::table('tax_declarations')->where('id', $id)->update(['proof_status' => $ok ? 'verified' : 'rejected',
                            'review_note' => $input['note'] ?? null, 'reviewed_by' => $e->ctx->user->id, 'reviewed_at' => now(), 'updated_at' => now()]
                            + ($ok ? ['approved_items' => DB::raw('items'), 'status' => 'approved'] : []));

                        return $ok ? 'Proofs verified' : 'Proofs rejected — the employee can correct the declaration';
                    }],
            ],
        ];
    }

    // ================================================================== statutory rules

    /** "key = value" lines (+ slab lines) ⇄ config. */
    public static function configText(array $config): array
    {
        $lines = [];
        foreach ($config as $k => $v) {
            if ($k === 'slabs') {
                continue;
            }
            $lines[] = $k . ' = ' . (is_bool($v) ? ($v ? 'yes' : 'no') : (is_array($v) ? implode(',', $v) : (string) $v));
        }
        $slabs = [];
        foreach ($config['slabs'] ?? [] as $s) {
            $value = $s['amount'] ?? $s['rate'] ?? 0;
            $slabs[] = ($s['upto'] === null ? 'above' : 'upto ' . $s['upto']) . ' = ' . $value;
        }

        return [implode("\n", $lines), implode("\n", $slabs)];
    }

    private static function parseConfig(string $kind, string $settings, ?string $slabs): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $settings) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (! str_contains($line, '=')) {
                throw ValidationException::withMessages(['settings' => "Write each setting as key = value (\"{$line}\")."]);
            }
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            if (! preg_match('/^[a-z0-9_A-Z]+$/', $k)) {
                throw ValidationException::withMessages(['settings' => "\"{$k}\" is not a valid setting name."]);
            }
            $lower = strtolower($v);
            $out[$k] = match (true) {
                in_array($lower, ['yes', 'true', 'on'], true) => true,
                in_array($lower, ['no', 'false', 'off'], true) => false,
                in_array($k, ['months', 'deduct_months'], true) => array_values(array_map('intval', array_filter(array_map('trim', explode(',', $v)), 'is_numeric'))),
                is_numeric($v) => $v + 0,
                default => $v,
            };
        }
        if (in_array($kind, ['pt', 'tax_new', 'tax_old'], true)) {
            $rows = [];
            foreach (preg_split('/\r?\n/', (string) $slabs) as $line) {
                if (trim($line) === '') {
                    continue;
                }
                if (! preg_match('/^\s*(upto\s+([\d.,]+)|above)\s*=\s*([\d.]+)\s*$/i', $line, $m)) {
                    throw ValidationException::withMessages(['slabs' => "Write slabs as \"upto 10000 = 175\" and finish with \"above = 200\" (\"{$line}\")."]);
                }
                $upto = strtolower($m[1]) === 'above' ? null : (float) str_replace(',', '', $m[2]);
                $rows[] = ['upto' => $upto, $kind === 'pt' ? 'amount' : 'rate' => (float) $m[3]];
            }
            if (! $rows || end($rows)['upto'] !== null) {
                throw ValidationException::withMessages(['slabs' => 'Finish the slabs with an "above = …" line.']);
            }
            $prev = -1;
            foreach ($rows as $r) {
                if ($r['upto'] !== null && $r['upto'] <= $prev) {
                    throw ValidationException::withMessages(['slabs' => 'Slab limits must increase from top to bottom.']);
                }
                $prev = $r['upto'] ?? $prev;
            }
            $out['slabs'] = $rows;
        }
        foreach (['employee_rate', 'employer_rate', 'eps_rate', 'edli_rate', 'admin_rate', 'cess'] as $rate) {
            if (isset($out[$rate]) && (! is_numeric($out[$rate]) || $out[$rate] < 0 || $out[$rate] > 100)) {
                throw ValidationException::withMessages(['settings' => "{$rate} must be a percentage between 0 and 100."]);
            }
        }

        return $out;
    }

    private static function rulesDef(): array
    {
        return [
            'title' => 'Statutory Settings', 'table' => 'statutory_rules', 'employee' => 'hidden',
            'scope' => function ($q, ModuleEngine $e) {
                if ($e->ctx->companyId) {
                    Statutory::seed((int) $e->ctx->companyId);
                }
                $e->applyTenantScope($q, 'statutory_rules', 't');
            },
            'fields' => [
                'label' => F::col('label'),
                'kind' => F::col('kind', null, ['values' => ['payroll', 'pf', 'esic', 'pt', 'lwf', 'tax_new', 'tax_old']]),
                'state' => F::col('state'),
                'settings' => F::expr("(select string_agg(key || ' = ' || case when json_typeof(value) = 'array' then (select string_agg(a, ',') from json_array_elements_text(value) a) else trim(both '\"' from value::text) end, E'\\n') from json_each(t.config::json) where key <> 'slabs')", null, true),
                'slabs' => F::expr("(select string_agg(case when s->>'upto' is null then 'above' else 'upto ' || (s->>'upto') end || ' = ' || coalesce(s->>'amount', s->>'rate'), E'\\n') from json_array_elements(coalesce(t.config::json->'slabs', '[]'::json)) s)", null, true),
                'effectiveFrom' => F::date('effective_from'),
            ],
            'status' => F::statusCol('status', ['active', 'inactive']),
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('statutory_rules')->find($id) : null;
                $kind = $row['kind'] ?? $cur->kind ?? null;
                if (! $kind) {
                    throw ValidationException::withMessages(['kind' => 'Pick the kind of rule.']);
                }
                if ($cur && $kind !== $cur->kind) {
                    throw ValidationException::withMessages(['kind' => 'The kind of an existing rule cannot change.']);
                }
                $state = trim((string) ($row['state'] ?? $cur->state ?? ''));
                if (in_array($kind, ['pt', 'lwf'], true) && $state === '') {
                    throw ValidationException::withMessages(['state' => 'Professional tax and LWF rules are per state.']);
                }
                if (! in_array($kind, ['pt', 'lwf'], true)) {
                    $state = '';
                    if ($creating) {
                        throw ValidationException::withMessages(['kind' => 'Each company has one rule of this kind already — edit it instead.']);
                    }
                }
                $row['state'] = $state ?: null;
                if (array_key_exists('settings', $input) || array_key_exists('slabs', $input) || $creating) {
                    $current = json_decode((string) ($cur->config ?? '{}'), true) ?: [];
                    [$settingsText, $slabsText] = self::configText($current);
                    $row['config'] = json_encode(self::parseConfig($kind, (string) ($input['settings'] ?? $settingsText), $input['slabs'] ?? $slabsText));
                }
                $row['label'] ??= $cur->label ?? (strtoupper($kind) . ($state ? " — {$state}" : ''));
                $dup = DB::table('statutory_rules')->where('company_id', $e->ctx->companyId)->where('kind', $kind)
                    ->whereRaw("coalesce(state, '') = ?", [$state])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
                if ($dup) {
                    throw ValidationException::withMessages(['state' => 'A rule for this state already exists.']);
                }
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                }
                Statutory::flush((int) $e->ctx->companyId);

                return $row;
            },
            'delete' => function (int $id, ModuleEngine $e) {
                $kind = DB::table('statutory_rules')->where('id', $id)->value('kind');
                if (! in_array($kind, ['pt', 'lwf'], true)) {
                    throw ValidationException::withMessages(['_' => 'This rule is required. Switch it off with its settings (enabled = no) instead.']);
                }
                DB::table('statutory_rules')->where('id', $id)->delete();
                Statutory::flush((int) $e->ctx->companyId);
            },
        ];
    }

    private static function complianceDef(): array
    {
        return [
            'title' => 'Compliance Calendar', 'table' => 'compliance_items', 'employee' => 'hidden',
            'fields' => [
                'title' => F::col('title'),
                'kind' => F::col('kind', null, ['values' => ['pf', 'esic', 'pt', 'lwf', 'tds', 'tds_return', 'form16', 'other']]),
                'state' => F::col('state'),
                'period' => F::col('period'),
                'dueDate' => F::date('due_date'),
                'amount' => F::num('amount'),
                'challanNumber' => F::col('challan_number'),
                'paidOn' => F::date('paid_on'),
                'note' => F::col('note'),
                'overdue' => F::expr("case when t.status = 'pending' and t.due_date < current_date then 'Overdue' when t.status = 'pending' and t.due_date <= current_date + 7 then 'Due soon' end"),
            ],
            'status' => F::statusCol('status', ['pending', 'filed', 'paid', 'not_applicable']),
            'dateFilter' => ['column' => 'due_date', 'label' => 'Due date'],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                    $row['kind'] ??= 'other';
                    $row['period'] ??= substr((string) ($row['due_date'] ?? now()->toDateString()), 0, 7) . '-' . substr(md5((string) microtime(true)), 0, 3);
                    if (empty($row['title']) || empty($row['due_date'])) {
                        throw ValidationException::withMessages(['title' => 'Give the item a title and a due date.']);
                    }
                }
                if (in_array($row['status'] ?? null, ['paid', 'filed'], true)) {
                    $row['filed_by'] = $e->ctx->user->id;
                    $row['paid_on'] ??= now()->toDateString();
                }

                return $row;
            },
            'rowActions' => [
                'markPaid' => ['label' => 'Mark paid / filed', 'icon' => 'check', 'tone' => 'primary',
                    'fields' => [F::field('challanNumber', 'Challan / acknowledgement number', 'text', ['required' => true]),
                        F::field('paidOn', 'Paid / filed on', 'date', ['required' => true]), F::field('note', 'Note', 'textarea')],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        if (($input['paidOn'] ?? '') > now()->toDateString()) {
                            throw ValidationException::withMessages(['paidOn' => 'The date cannot be in the future.']);
                        }
                        $kind = DB::table('compliance_items')->where('id', $id)->value('kind');
                        DB::table('compliance_items')->where('id', $id)->update(['status' => in_array($kind, ['tds_return', 'form16'], true) ? 'filed' : 'paid',
                            'challan_number' => mb_substr((string) $input['challanNumber'], 0, 60), 'paid_on' => $input['paidOn'], 'note' => $input['note'] ?? null,
                            'filed_by' => $e->ctx->user->id, 'updated_at' => now()]);

                        return 'Marked as done';
                    }],
            ],
        ];
    }
}
