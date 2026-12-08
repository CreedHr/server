<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payroll calculation (India).
 *
 *   breakdown()   CTC → monthly components from a salary structure (formula engine, dependency order,
 *                 REMAINDER balancing component, employer PF / ESIC inside or outside CTC)
 *   salaryFor()   effective-dated approved revision for a date; legacy employee_salaries as fallback
 *   process()     one run: paid days (LOP from attendance + unpaid leave, joiners / leavers), proration,
 *                 retro arrears, one-time adjustments, overtime, loans, PF, ESIC, PT, LWF, TDS projection,
 *                 exceptions and variance against the previous month
 *   projection()  annual income-tax projection used for monthly TDS (and the employee's tax sheet)
 */
class PayrollEngine
{
    public const EARNING_KINDS = ['bonus', 'incentive', 'arrear', 'overtime', 'reimbursement', 'other_earning'];

    public const DEDUCTION_KINDS = ['deduction', 'recovery'];

    /** Adjustment kinds that are ESI wages (bonus and reimbursements are not). */
    private const ESI_KINDS = ['incentive', 'arrear', 'overtime', 'other_earning'];

    public const FINAL = ['locked', 'released', 'completed'];

    // ================================================================== helpers

    /** Users of a company (owner + users it created) — tenant scope outside a request. */
    public static function companyUsers(int $companyId): array
    {
        return DB::table('users')->where('id', $companyId)->orWhere('created_by', $companyId)->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** Salary components of the company (by id), tenant-scoped. */
    public static function components(int $companyId, ?array $ids = null): array
    {
        $users = self::companyUsers($companyId);
        $q = DB::table('salary_components')->where(fn ($w) => $w->where('company_id', $companyId)
            ->orWhere(fn ($x) => $x->whereNull('company_id')->whereIn('created_by', $users)));
        if ($ids !== null) {
            $q->whereIn('id', $ids ?: [0]);
        }

        return $q->get()->keyBy('id')->all();
    }

    /** PF / ESIC / PT / LWF / TDS are calculated by the statutory engine, never as plain components. */
    public static function isStatutory(object $component): bool
    {
        return $component->type === 'deduction'
            && (bool) preg_match('/provident|\bp\.?f\b|\besic?\b|state insurance|professional tax|\bp\.?t\b|labour welfare|\blwf\b|income tax|\btds\b/i',
                $component->name . ' ' . ($component->code ?? ''));
    }

    public static function code(object $component): string
    {
        $code = strtoupper(trim((string) ($component->code ?? '')));

        return $code !== '' ? $code : (strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', trim((string) $component->name)), '_')) ?: 'C' . $component->id);
    }

    // ================================================================== CTC breakdown

    /**
     * Monthly breakdown of an annual CTC on a structure.
     *
     * @return array{lines:array,monthlyCtc:float,gross:float,deductions:float,employerPf:float,employerEsi:float}
     */
    public static function breakdown(int $companyId, object $structure, float $annualCtc): array
    {
        $ids = array_map('intval', json_decode((string) $structure->components, true) ?: []);
        $comps = self::components($companyId, $ids);
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($comps[$id]) && $comps[$id]->status === 'active') {
                if (self::isStatutory($comps[$id])) {
                    throw ValidationException::withMessages(['components' => "\"{$comps[$id]->name}\" is calculated automatically from Statutory Settings — remove it from the structure."]);
                }
                $ordered[] = $comps[$id];
            }
        }
        if (! $ordered) {
            throw ValidationException::withMessages(['structure' => 'The salary structure has no active components.']);
        }
        $monthly = round($annualCtc / 12, 2);
        $pfRule = Statutory::rule($companyId, 'pf');
        $esiRule = Statutory::rule($companyId, 'esic');

        // dependency order (formulas may refer to codes defined later in the list)
        $byCode = [];
        foreach ($ordered as $c) {
            $byCode[self::code($c)] = $c;
        }
        $remainder = array_values(array_filter($ordered, fn ($c) => Formula::isRemainder($c->formula)));
        if (count($remainder) > 1) {
            throw ValidationException::withMessages(['structure' => 'Only one component can use REMAINDER.']);
        }
        $deps = [];
        foreach ($ordered as $c) {
            $code = self::code($c);
            if (Formula::isRemainder($c->formula)) {
                continue;
            }
            $refs = $c->formula ? Formula::references($c->formula) : (($c->calculation_type ?? 'fixed') === 'percentage' ? ['BASIC'] : []);
            $deps[$code] = array_values(array_filter($refs, fn ($r) => isset($byCode[$r]) && $r !== $code));
            foreach ($refs as $r) {
                if (! isset($byCode[$r]) && ! in_array($r, ['CTC', 'ANNUAL_CTC', 'GROSS'], true)) {
                    throw ValidationException::withMessages(['structure' => "Component {$code} refers to \"{$r}\", which is not in this structure."]);
                }
            }
            if ($remainder && in_array(self::code($remainder[0]), $refs, true)) {
                throw ValidationException::withMessages(['structure' => "Component {$code} cannot depend on the REMAINDER component."]);
            }
        }
        $sorted = [];
        $state = [];
        $visit = function (string $code) use (&$visit, &$sorted, &$state, $deps) {
            if (($state[$code] ?? 0) === 2) {
                return;
            }
            if (($state[$code] ?? 0) === 1) {
                throw ValidationException::withMessages(['structure' => "Circular formula involving {$code}."]);
            }
            $state[$code] = 1;
            foreach ($deps[$code] ?? [] as $d) {
                $visit($d);
            }
            $state[$code] = 2;
            $sorted[] = $code;
        };
        foreach (array_keys($deps) as $code) {
            $visit($code);
        }

        $vars = ['CTC' => $monthly, 'ANNUAL_CTC' => $annualCtc, 'GROSS' => 0.0];
        $amounts = [];
        foreach ($sorted as $code) {
            $c = $byCode[$code];
            if ($c->formula) {
                $value = Formula::evaluate($c->formula, $vars, 'formula');
            } elseif (($c->calculation_type ?? 'fixed') === 'percentage') {
                $value = ($vars['BASIC'] ?? 0) * (float) $c->percentage_of_basic / 100;
            } else {
                $value = (float) $c->default_amount;
            }
            $value = max(0.0, round($value));
            $amounts[$code] = $value;
            $vars[$code] = $value;
            if ($c->type === 'earning') {
                $vars['GROSS'] += $value;
            }
        }

        // employer contributions (for CTC) and the balancing component
        $employer = function (array $amounts) use ($byCode, $pfRule, $esiRule) {
            $pfWage = 0.0;
            $esiWage = 0.0;
            foreach ($amounts as $code => $v) {
                $c = $byCode[$code];
                if ($c->type !== 'earning') {
                    continue;
                }
                if ($c->pf_applicable) {
                    $pfWage += $v;
                }
                if ($c->esi_applicable) {
                    $esiWage += $v;
                }
            }
            $pf = ! empty($pfRule['enabled']) && $pfWage > 0
                ? round((! empty($pfRule['restrict_to_ceiling']) ? min($pfWage, (float) $pfRule['wage_ceiling']) : $pfWage) * (float) $pfRule['employer_rate'] / 100) : 0.0;
            $esi = ! empty($esiRule['enabled']) && $esiWage > 0 && $esiWage <= (float) $esiRule['wage_limit']
                ? ceil($esiWage * (float) $esiRule['employer_rate'] / 100) : 0.0;

            return [$pf, $esi];
        };
        $inCtc = function (array $amounts) use ($byCode) {
            $sum = 0.0;
            foreach ($amounts as $code => $v) {
                if ($byCode[$code]->type === 'earning' && $byCode[$code]->part_of_ctc) {
                    $sum += $v;
                }
            }

            return $sum;
        };
        if ($remainder) {
            $rCode = self::code($remainder[0]);
            $r = max(0.0, $monthly - $inCtc($amounts));
            for ($i = 0; $i < 40; $i++) {
                [$pf, $esi] = $employer($amounts + [$rCode => $r]);
                $next = $monthly - $inCtc($amounts) - ($structure->employer_pf_in_ctc ? $pf : 0) - ($structure->employer_esi_in_ctc ? $esi : 0);
                if (abs($next - $r) < 0.5) {
                    $r = $next;
                    break;
                }
                $r = $next;
            }
            $r = round($r);
            if ($r < 0) {
                throw ValidationException::withMessages(['annualCtc' => 'The CTC is too low for this salary structure (the balancing component would be negative).']);
            }
            $amounts[$rCode] = $r;
        }
        [$pf, $esi] = $employer($amounts);

        $lines = [];
        foreach ($ordered as $c) {
            $code = self::code($c);
            $lines[] = [
                'id' => (int) $c->id, 'code' => $code, 'name' => $c->name, 'kind' => $c->type, 'monthly' => (float) ($amounts[$code] ?? 0),
                'annual' => round((float) ($amounts[$code] ?? 0) * 12, 2), 'taxable' => (bool) $c->is_taxable, 'pf' => (bool) $c->pf_applicable,
                'esi' => (bool) $c->esi_applicable, 'pt' => (bool) $c->pt_applicable, 'prorate' => (bool) $c->prorate, 'ctc' => (bool) $c->part_of_ctc,
                'group' => $c->component_group ?? 'regular',
            ];
        }
        $gross = array_sum(array_map(fn ($l) => $l['kind'] === 'earning' ? $l['monthly'] : 0, $lines));
        $deductions = array_sum(array_map(fn ($l) => $l['kind'] === 'deduction' ? $l['monthly'] : 0, $lines));

        return ['lines' => $lines, 'monthlyCtc' => $monthly, 'gross' => round($gross, 2), 'deductions' => round($deductions, 2),
            'employerPf' => $pf, 'employerEsi' => $esi,
            'computedCtc' => round(($inCtc($amounts) + ($structure->employer_pf_in_ctc ? $pf : 0) + ($structure->employer_esi_in_ctc ? $esi : 0)) * 12, 2)];
    }

    // ================================================================== effective salary

    /** Approved revision effective on $date. */
    public static function revisionFor(int $userId, string $date): ?object
    {
        return DB::table('salary_revisions')->where('employee_id', $userId)->where('status', 'approved')->where('effective_from', '<=', $date)
            ->orderByDesc('effective_from')->orderByDesc('id')->first();
    }

    /**
     * Salary lines on $date: ['revisionId' => ?int, 'lines' => [...]] or null when there is none.
     * Falls back to the old employee_salaries row (basic + selected components) for backward compatibility.
     */
    public static function salaryFor(int $companyId, int $userId, string $date): ?array
    {
        if ($rev = self::revisionFor($userId, $date)) {
            return ['revisionId' => (int) $rev->id, 'lines' => json_decode((string) $rev->breakdown, true) ?: [], 'annualCtc' => (float) $rev->annual_ctc];
        }
        $legacy = DB::table('employee_salaries')->where('employee_id', $userId)->where('is_active', true)->orderByDesc('id')->first();
        if (! $legacy || (float) $legacy->basic_salary <= 0) {
            return null;
        }
        $basic = (float) $legacy->basic_salary;
        $lines = [['id' => 0, 'code' => 'BASIC', 'name' => 'Basic Salary', 'kind' => 'earning', 'monthly' => $basic, 'annual' => $basic * 12,
            'taxable' => true, 'pf' => true, 'esi' => true, 'pt' => true, 'prorate' => true, 'ctc' => true, 'group' => 'regular']];
        $ids = array_map('intval', json_decode((string) $legacy->components, true) ?: []);
        foreach (self::components($companyId, $ids) as $c) {
            if ($c->status !== 'active' || self::isStatutory($c)) {
                continue; // statutory deductions of the old setup are now calculated by law
            }
            $amount = ($c->calculation_type ?? 'fixed') === 'percentage' ? $basic * (float) $c->percentage_of_basic / 100 : (float) $c->default_amount;
            if ($c->formula && ! Formula::isRemainder($c->formula)) {
                try {
                    $amount = Formula::evaluate($c->formula, ['BASIC' => $basic, 'CTC' => $basic, 'ANNUAL_CTC' => $basic * 12, 'GROSS' => $basic]);
                } catch (\Throwable) {
                    // keep the fixed / percentage amount
                }
            }
            $lines[] = ['id' => (int) $c->id, 'code' => self::code($c), 'name' => $c->name, 'kind' => $c->type, 'monthly' => round($amount, 2),
                'annual' => round($amount * 12, 2), 'taxable' => (bool) $c->is_taxable, 'pf' => (bool) $c->pf_applicable, 'esi' => (bool) $c->esi_applicable,
                'pt' => (bool) $c->pt_applicable, 'prorate' => (bool) $c->prorate, 'ctc' => (bool) $c->part_of_ctc, 'group' => $c->component_group ?? 'regular'];
        }

        return ['revisionId' => null, 'lines' => $lines, 'annualCtc' => array_sum(array_column(array_filter($lines, fn ($l) => $l['kind'] === 'earning'), 'annual'))];
    }

    // ================================================================== employee facts

    public static function employee(int $userId): ?object
    {
        return DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('employment_types as et', function ($j) {
                $j->on('et.name', '=', 'e.employment_type');
            })
            ->where('e.user_id', $userId)
            ->select('e.*', 'u.name as user_name', 'u.email as user_email', 'u.status as user_status',
                DB::raw('et.pf_applicable as type_pf'), DB::raw('et.esic_applicable as type_esic'))
            ->first();
    }

    /** State whose PT / LWF applies: branch state, else the employee's state, else the legal entity's. */
    public static function stateOf(?object $emp): ?string
    {
        if (! $emp) {
            return null;
        }
        $state = $emp->branch_id ? DB::table('branches')->where('id', $emp->branch_id)->value('state') : null;
        if (! $state && ! empty($emp->state)) {
            $state = $emp->state;
        }
        if (! $state && $emp->branch_id) {
            $le = DB::table('branches')->where('id', $emp->branch_id)->value('legal_entity_id');
            $state = $le ? DB::table('legal_entities')->where('id', $le)->value('state') : null;
        }

        return $state ? trim((string) $state) : null;
    }

    private static function pfApplies(object $emp): bool
    {
        return $emp->pf_applicable !== null ? (bool) $emp->pf_applicable : ($emp->type_pf !== null ? (bool) $emp->type_pf : true);
    }

    private static function esicApplies(object $emp): bool
    {
        return $emp->esic_applicable !== null ? (bool) $emp->esic_applicable : ($emp->type_esic !== null ? (bool) $emp->type_esic : true);
    }

    private static function lastWorkingDay(int $userId): ?string
    {
        if (! SchemaCache::hasTable('separation_cases')) {
            return null;
        }

        return DB::table('separation_cases')->where('employee_id', $userId)->whereNotIn('status', ['withdrawn', 'retained'])
            ->orderByDesc('id')->value('last_working_day');
    }

    // ================================================================== days

    /**
     * Payable-day facts for the period.
     *
     * @return array{periodDays:float,notEmployed:float,lop:float,unmarked:int,paidDays:float,ratio:float,overtimeHours:float,lopDetail:array}
     */
    public static function days(int $companyId, int $userId, object $emp, string $start, string $end, array $settings): array
    {
        $policy = Attendance::ready() ? Attendance::policyFor($userId) : null;
        $isOff = fn (string $d) => $policy ? Attendance::isWeeklyOff($policy, $d) : in_array((int) date('N', strtotime($d)), [6, 7], true);
        $calendar = [];
        for ($t = strtotime($start); $t <= strtotime($end); $t += 86400) {
            $calendar[] = date('Y-m-d', $t);
        }
        $basis = $settings['period_basis'] ?? 'calendar';
        $counted = $basis === 'working' ? array_values(array_filter($calendar, fn ($d) => ! $isOff($d))) : $calendar;
        $periodDays = $basis === 'fixed30' ? 30.0 : (float) count($counted);
        $scale = $basis === 'fixed30' && count($calendar) > 0 ? 30 / count($calendar) : 1.0;

        $join = $emp->date_of_joining ? substr((string) $emp->date_of_joining, 0, 10) : null;
        $lwd = self::lastWorkingDay($userId);
        $notEmployed = 0.0;
        foreach ($counted as $d) {
            if (($join && $d < $join) || ($lwd && $d > $lwd)) {
                $notEmployed += $scale;
            }
        }
        $employed = array_values(array_filter($counted, fn ($d) => ! (($join && $d < $join) || ($lwd && $d > $lwd))));

        $records = DB::table('attendance_records')->where('employee_id', $userId)->whereBetween('date', [$start, $end])->get()
            ->keyBy(fn ($r) => substr((string) $r->date, 0, 10));
        $unpaid = [];
        $paidLeave = [];
        $leaves = DB::table('leave_applications as l')->join('leave_types as lt', 'lt.id', '=', 'l.leave_type_id')
            ->where('l.employee_id', $userId)->where('l.status', 'approved')->where('l.start_date', '<=', $end)->where('l.end_date', '>=', $start)
            ->get(['l.start_date', 'l.end_date', 'l.day_type', 'lt.is_paid']);
        foreach ($leaves as $l) {
            for ($t = strtotime(max($start, substr((string) $l->start_date, 0, 10))); $t <= strtotime(min($end, substr((string) $l->end_date, 0, 10))); $t += 86400) {
                $d = date('Y-m-d', $t);
                $weight = ($l->day_type && strtolower((string) $l->day_type) !== 'full') ? 0.5 : 1.0;
                if ($l->is_paid) {
                    $paidLeave[$d] = $weight;
                } else {
                    $unpaid[$d] = $weight;
                }
            }
        }
        $today = now()->toDateString();
        $lop = 0.0;
        $unmarked = 0;
        $detail = ['absent' => 0.0, 'halfDay' => 0.0, 'unpaidLeave' => 0.0, 'unmarked' => 0];
        foreach ($employed as $d) {
            if (isset($unpaid[$d])) {
                $lop += $unpaid[$d];
                $detail['unpaidLeave'] += $unpaid[$d];

                continue;
            }
            $r = $records[$d] ?? null;
            if ($r) {
                if ($r->status === 'absent') {
                    $lop += 1;
                    $detail['absent'] += 1;
                } elseif ($r->status === 'half_day' && ! isset($paidLeave[$d])) {
                    $lop += 0.5;
                    $detail['halfDay'] += 0.5;
                }

                continue;
            }
            if ($d >= $today || $isOff($d) || isset($paidLeave[$d]) || (Attendance::ready() && Attendance::isHoliday($userId, $d))) {
                continue;
            }
            $unmarked++;
            if (! empty($settings['unmarked_as_lop'])) {
                $lop += 1;
            }
        }
        $detail['unmarked'] = $unmarked;
        $lop *= $scale;
        $paid = max(0.0, round($periodDays - $notEmployed - $lop, 2));

        return ['periodDays' => $periodDays, 'notEmployed' => round($notEmployed, 2), 'lop' => round($lop, 2), 'unmarked' => $unmarked,
            'paidDays' => $paid, 'ratio' => $periodDays > 0 ? $paid / $periodDays : 0.0,
            'overtimeHours' => (float) $records->sum(fn ($r) => (float) ($r->overtime_hours ?? 0)), 'lopDetail' => $detail];
    }

    // ================================================================== tax projection

    /**
     * Annual tax projection for $userId in the FY of $period.
     *
     * @param  float  $currentTaxable   taxable earnings of this run (regular + arrears + taxable adjustments)
     * @param  float  $futureMonthly    expected taxable salary per remaining month after this one
     * @param  array  $current          ['basic' => …, 'hra' => …, 'pt' => …] of this run
     * @param  array  $futureBasics     ['basic' => monthly, 'hra' => monthly, 'pt' => monthly] for remaining months
     */
    public static function projection(int $companyId, int $userId, string $period, ?int $excludeRunId, float $currentTaxable, float $futureMonthly,
        array $current = [], array $futureBasics = [], ?string $dob = null): array
    {
        $fy = Statutory::fy($period . '-01');
        $months = Statutory::fyMonths($fy);
        $idx = array_search($period, $months, true);
        $remaining = 12 - ($idx === false ? 11 : $idx);
        $prior = DB::table('payroll_entries as pe')->join('payroll_runs as r', 'r.id', '=', 'pe.payroll_run_id')
            ->where('pe.employee_id', $userId)->whereIn('r.period', $months)->whereNotIn('r.status', ['draft', 'cancelled'])
            ->when($excludeRunId, fn ($q) => $q->where('r.id', '!=', $excludeRunId))
            ->where('pe.engine', 2)->get(['pe.taxable_income', 'pe.tds', 'pe.pt', 'pe.lines', 'pe.arrears']);
        $ytdTaxable = (float) $prior->sum('taxable_income');
        $ytdTds = (float) $prior->sum('tds');
        $ytd = ['basic' => 0.0, 'hra' => 0.0, 'pt' => (float) $prior->sum('pt')];
        foreach ($prior as $p) {
            foreach (json_decode((string) $p->lines, true) ?: [] as $l) {
                if (in_array($l['code'] ?? '', ['BASIC', 'DA'], true)) {
                    $ytd['basic'] += (float) $l['amount'];
                } elseif (($l['code'] ?? '') === 'HRA') {
                    $ytd['hra'] += (float) $l['amount'];
                }
            }
        }
        $decl = DB::table('tax_declarations')->where('employee_id', $userId)->where('fy', $fy)->whereIn('status', ['submitted', 'approved'])->first();
        $regime = $decl->regime ?? 'new';
        $future = max(0, $remaining - 1);
        $gross = $ytdTaxable + $currentTaxable + $futureMonthly * $future + (float) ($decl->prev_employer_income ?? 0);
        $annual = [
            'basic' => $ytd['basic'] + ($current['basic'] ?? 0) + ($futureBasics['basic'] ?? 0) * $future,
            'hra' => $ytd['hra'] + ($current['hra'] ?? 0) + ($futureBasics['hra'] ?? 0) * $future,
            'pt' => $ytd['pt'] + ($current['pt'] ?? 0) + ($futureBasics['pt'] ?? 0) * $future,
        ];
        $rule = Statutory::rule($companyId, $regime === 'old' ? 'tax_old' : 'tax_new');
        $age = Statutory::ageAt($dob, ((int) substr($fy, 0, 4) + 1) . '-03-31');
        $income = Statutory::taxableIncome($regime, $rule, $gross, $annual, $decl);
        $tax = Statutory::annualTax($rule, $income['taxable'], $regime === 'old' ? $age : null);
        $already = $ytdTds + (float) ($decl->prev_employer_tds ?? 0);
        $monthly = max(0.0, round(($tax['total'] - $already) / max(1, $remaining)));

        return ['fy' => $fy, 'regime' => $regime, 'remainingMonths' => $remaining, 'ytdTaxable' => round($ytdTaxable, 2), 'ytdTds' => round($ytdTds, 2),
            'projectedGross' => round($gross, 2), 'income' => $income, 'tax' => $tax, 'alreadyDeducted' => round($already, 2), 'monthly' => $monthly,
            'declaration' => $decl ? $decl->status : null];
    }

    // ================================================================== run processing

    public static function event(int $runId, string $event, ?string $note, ?int $userId): void
    {
        DB::table('payroll_run_events')->insert(['payroll_run_id' => $runId, 'event' => $event, 'note' => $note, 'user_id' => $userId, 'created_at' => now()]);
    }

    /** Employees a run covers. */
    private static function employeesFor(object $run, array $users): array
    {
        $start = substr((string) $run->pay_period_start, 0, 10);
        $end = substr((string) $run->pay_period_end, 0, 10);
        $period = substr($start, 0, 7);
        if ($run->run_type === 'fnf') {
            return DB::table('separation_cases')->whereIn('employee_id', DB::table('employees')->whereIn('created_by', $users)->pluck('user_id'))
                ->where('fnf_status', 'approved')->where(fn ($q) => $q->whereNull('fnf_run_id')->orWhere('fnf_run_id', $run->id))
                ->pluck('employee_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        }
        if ($run->run_type === 'off_cycle') {
            return DB::table('payroll_adjustments')->whereIn('employee_id', DB::table('employees')->whereIn('created_by', $users)->pluck('user_id'))
                ->where('period', $period)->where('status', 'approved')->where(fn ($q) => $q->whereNull('payroll_run_id')->orWhere('payroll_run_id', $run->id))
                ->pluck('employee_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        }
        $q = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.created_by', $users)->whereNotIn('u.type', ['company', 'superadmin'])
            ->where(fn ($w) => $w->whereNull('e.date_of_joining')->orWhere('e.date_of_joining', '<=', $end))
            ->where(fn ($w) => $w->where('u.status', 'active')->orWhereExists(fn ($x) => $x->from('separation_cases as s')
                ->whereColumn('s.employee_id', 'e.user_id')->where('s.last_working_day', '>=', $start)->whereNotIn('s.status', ['withdrawn', 'retained'])));
        if (SchemaCache::hasTable('separation_cases')) {
            $q->whereNotExists(fn ($x) => $x->from('separation_cases as s')->whereColumn('s.employee_id', 'e.user_id')
                ->where('s.last_working_day', '<', $start)->whereNotIn('s.status', ['withdrawn', 'retained']));
        }

        return $q->orderBy('e.user_id')->pluck('e.user_id')->map(fn ($v) => (int) $v)->all();
    }

    /** Calculate (or recalculate) a run. Returns a short summary. */
    public static function process(int $runId, ApiContext $ctx): array
    {
        $run = DB::table('payroll_runs')->find($runId);
        if (! in_array($run->status, ['draft', 'processed'], true)) {
            throw ValidationException::withMessages(['_' => 'Only a draft or processed payroll can be (re)calculated. Reopen it first.']);
        }
        $companyId = (int) $ctx->companyId;
        $users = $ctx->companyUserIds;
        $start = substr((string) $run->pay_period_start, 0, 10);
        $end = substr((string) $run->pay_period_end, 0, 10);
        $period = substr($start, 0, 7);
        if ($run->run_type === 'regular' && DB::table('payroll_runs')->where('id', '!=', $runId)->where('period', $period)->where('run_type', 'regular')
            ->whereIn('created_by', $users)->whereNotIn('status', ['cancelled'])->exists()) {
            throw ValidationException::withMessages(['_' => 'There is already a regular payroll for ' . date('F Y', strtotime($start)) . '. Use an off-cycle run for extra payments.']);
        }
        Statutory::flush($companyId);
        $settings = Statutory::rule($companyId, 'payroll');

        $runExceptions = [];
        $totals = array_fill_keys(['gross', 'deductions', 'net', 'pf_employee', 'pf_employer', 'pf_edli', 'pf_admin', 'esic_employee', 'esic_employer', 'pt',
            'lwf_employee', 'lwf_employer', 'tds', 'loans', 'arrears', 'adjustments', 'employer_cost'], 0.0);
        $made = 0;
        $errors = 0;
        $warnings = 0;

        DB::transaction(function () use ($run, $runId, $companyId, $users, $start, $end, $period, $settings, $ctx, &$runExceptions, &$totals, &$made, &$errors, &$warnings) {
            DB::table('payroll_entries')->where('payroll_run_id', $runId)->delete();
            foreach (self::employeesFor($run, $users) as $userId) {
                $emp = self::employee($userId);
                if (! $emp) {
                    continue;
                }
                $entry = self::calculate($run, $companyId, $userId, $emp, $start, $end, $period, $settings);
                if ($entry === null) {
                    $runExceptions[] = ['employee' => $emp->user_name, 'severity' => 'error', 'message' => 'No active salary (add a salary revision)'];
                    $errors++;

                    continue;
                }
                $id = DB::table('payroll_entries')->insertGetId($entry['row'] + ['payroll_run_id' => $runId, 'employee_id' => $userId,
                    'created_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($entry['arrears'] as $a) {
                    DB::table('payroll_arrears')->insert($a + ['employee_id' => $userId, 'paid_entry_id' => $id, 'created_at' => now()]);
                }
                $made++;
                foreach (json_decode($entry['row']['exceptions'], true) as $x) {
                    $x['severity'] === 'error' ? $errors++ : $warnings++;
                }
                $r = $entry['row'];
                $totals['gross'] += $r['gross_pay'];
                $totals['deductions'] += $r['total_deductions'];
                $totals['net'] += $r['net_pay'];
                $totals['pf_employee'] += $r['pf_employee'];
                $totals['pf_employer'] += $r['pf_employer_epf'] + $r['pf_employer_eps'];
                $totals['pf_edli'] += $r['pf_edli'];
                $totals['pf_admin'] += $r['pf_admin'];
                $totals['esic_employee'] += $r['esic_employee'];
                $totals['esic_employer'] += $r['esic_employer'];
                $totals['pt'] += $r['pt'];
                $totals['lwf_employee'] += $r['lwf_employee'];
                $totals['lwf_employer'] += $r['lwf_employer'];
                $totals['tds'] += $r['tds'];
                $totals['loans'] += $r['loan_recovery'];
                $totals['arrears'] += $r['arrears'];
                $totals['adjustments'] += $r['adjustments'];
                $totals['employer_cost'] += $r['employer_cost'];
            }
            $totals = array_map(fn ($v) => round($v, 2), $totals);
            DB::table('payroll_runs')->where('id', $runId)->update([
                'period' => $period, 'status' => 'processed', 'processed_at' => now(), 'processed_by' => $ctx->user->id,
                'total_gross_pay' => $totals['gross'], 'total_deductions' => $totals['deductions'], 'total_net_pay' => $totals['net'],
                'employee_count' => $made, 'exceptions' => json_encode($runExceptions),
                'totals' => json_encode($totals + ['errors' => $errors, 'warnings' => $warnings]), 'company_id' => $run->company_id ?? $companyId,
                'submitted_by' => null, 'submitted_at' => null, 'approved_by' => null, 'approved_at' => null, 'updated_at' => now(),
            ]);
            self::event($runId, 'processed', "{$made} employee(s), {$errors} error(s), {$warnings} warning(s)", $ctx->user->id);
        });

        return ['employees' => $made, 'errors' => $errors, 'warnings' => $warnings, 'net' => $totals['net']];
    }

    /** One employee's entry (row for payroll_entries + arrears rows), or null without a salary. */
    public static function calculate(object $run, int $companyId, int $userId, object $emp, string $start, string $end, string $period, array $settings): ?array
    {
        $type = $run->run_type ?? 'regular';
        $month = (int) substr($period, 5, 2);
        $exceptions = [];
        $lines = [];
        $salary = $type === 'regular' ? self::salaryFor($companyId, $userId, $end) : null;
        if ($type === 'regular' && ! $salary) {
            return null;
        }
        $days = $type === 'regular' ? self::days($companyId, $userId, $emp, $start, $end, $settings)
            : ['periodDays' => 0.0, 'notEmployed' => 0.0, 'lop' => 0.0, 'unmarked' => 0, 'paidDays' => 0.0, 'ratio' => 0.0, 'overtimeHours' => 0.0, 'lopDetail' => []];
        if ($days['unmarked'] > 0) {
            $exceptions[] = ['severity' => 'warning', 'message' => "{$days['unmarked']} working day(s) without attendance" . (! empty($settings['unmarked_as_lop']) ? ' counted as loss of pay' : '')];
        }

        // salary components
        $fullByCode = [];
        foreach ($salary['lines'] ?? [] as $l) {
            $fullByCode[$l['code']] = (float) $l['monthly'];
            $amount = ($l['prorate'] ?? true) ? round((float) $l['monthly'] * $days['ratio'], 2) : ($days['paidDays'] > 0 ? (float) $l['monthly'] : 0.0);
            $lines[] = ['code' => $l['code'], 'name' => $l['name'], 'kind' => $l['kind'], 'source' => 'salary', 'full' => (float) $l['monthly'], 'amount' => $amount,
                'taxable' => (bool) ($l['taxable'] ?? true), 'pf' => (bool) ($l['pf'] ?? false), 'esi' => (bool) ($l['esi'] ?? false), 'pt' => (bool) ($l['pt'] ?? true),
                'group' => $l['group'] ?? 'regular'];
        }

        // retro arrears for earlier finalised months paid on an older revision
        $arrearsRows = [];
        $arrears = 0.0;
        $arrearsPf = 0.0;
        if ($type === 'regular') {
            foreach (self::retro($companyId, $userId, $period, (int) $run->id) as $a) {
                $arrears += $a['amount'];
                $arrearsPf += $a['pf_amount'];
                $arrearsRows[] = $a;
                $lines[] = ['code' => 'ARREARS', 'name' => 'Arrears — ' . date('M Y', strtotime($a['period'] . '-01')), 'kind' => 'earning', 'source' => 'arrears',
                    'full' => 0, 'amount' => $a['amount'], 'taxable' => true, 'pf' => $a['pf_amount'] != 0, 'esi' => true, 'pt' => true, 'group' => 'regular'];
            }
        }

        // overtime from attendance
        if ($type === 'regular' && ! empty($settings['ot_enabled']) && $days['overtimeHours'] > 0) {
            $base = 0.0;
            foreach (array_filter(array_map('trim', explode(',', strtoupper((string) $settings['ot_base_codes'])))) as $code) {
                $base += $fullByCode[$code] ?? 0;
            }
            $rate = $base / max(1, (float) $settings['ot_divisor_days'] * (float) $settings['ot_hours_per_day']) * (float) $settings['ot_multiplier'];
            $ot = round($rate * $days['overtimeHours'], 2);
            if ($ot > 0) {
                $lines[] = ['code' => 'OT', 'name' => "Overtime ({$days['overtimeHours']} h)", 'kind' => 'earning', 'source' => 'overtime', 'full' => 0, 'amount' => $ot,
                    'taxable' => true, 'pf' => false, 'esi' => true, 'pt' => true, 'group' => 'regular'];
            }
        }

        // one-time adjustments
        $adjTotal = 0.0;
        $adjDeductions = 0.0;
        foreach (DB::table('payroll_adjustments')->where('employee_id', $userId)->where('period', $period)->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull('payroll_run_id')->orWhere('payroll_run_id', $run->id))->orderBy('id')->get() as $a) {
            $amount = round((float) $a->amount, 2);
            if (in_array($a->kind, self::DEDUCTION_KINDS, true)) {
                $adjDeductions += $amount;
                $lines[] = ['code' => 'ADJ' . $a->id, 'name' => ucfirst($a->kind) . ($a->note ? ': ' . mb_substr($a->note, 0, 40) : ''), 'kind' => 'deduction',
                    'source' => 'adjustment', 'full' => 0, 'amount' => $amount, 'taxable' => false, 'pf' => false, 'esi' => false, 'pt' => false, 'group' => 'regular', 'adjustmentId' => $a->id];
            } else {
                $adjTotal += $amount;
                $lines[] = ['code' => 'ADJ' . $a->id, 'name' => ucfirst(str_replace('_', ' ', $a->kind)) . ($a->note ? ': ' . mb_substr($a->note, 0, 40) : ''),
                    'kind' => 'earning', 'source' => 'adjustment', 'full' => 0, 'amount' => $amount, 'taxable' => (bool) $a->taxable,
                    'pf' => (bool) $a->pf_applicable, 'esi' => in_array($a->kind, self::ESI_KINDS, true), 'pt' => $a->kind !== 'reimbursement',
                    'group' => $a->kind === 'reimbursement' ? 'reimbursement' : 'regular', 'adjustmentId' => $a->id];
            }
        }

        // full & final settlement items
        if ($type === 'fnf') {
            $case = DB::table('separation_cases')->where('employee_id', $userId)->where('fnf_status', 'approved')
                ->where(fn ($q) => $q->whereNull('fnf_run_id')->orWhere('fnf_run_id', $run->id))->orderByDesc('id')->first();
            foreach (json_decode((string) ($case->fnf ?? '[]'), true) ?: [] as $i => $item) {
                $amount = round((float) $item['amount'], 2);
                $lines[] = ['code' => 'FNF' . $i, 'name' => $item['label'], 'kind' => $amount >= 0 ? 'earning' : 'deduction', 'source' => 'fnf', 'full' => 0,
                    'amount' => abs($amount), 'taxable' => $amount >= 0, 'pf' => false, 'esi' => false, 'pt' => false, 'group' => 'regular'];
            }
            $exceptions[] = ['severity' => 'warning', 'message' => 'Full & final: check TDS and gratuity / leave-encashment exemptions manually'];
        }

        $earn = fn (callable $f) => round(array_sum(array_map(fn ($l) => $l['kind'] === 'earning' && $f($l) ? $l['amount'] : 0, $lines)), 2);
        $gross = $earn(fn () => true);
        $pfWage = $earn(fn ($l) => $l['pf'] && $l['source'] !== 'arrears') + $arrearsPf;
        $esiEarned = $earn(fn ($l) => $l['esi']);
        $esiFull = round(array_sum(array_map(fn ($l) => $l['kind'] === 'earning' && $l['esi'] ? $l['full'] : 0, $lines)), 2);
        $ptGross = $earn(fn ($l) => $l['pt']);
        $taxable = $earn(fn ($l) => $l['taxable']);

        $age = Statutory::ageAt($emp->date_of_birth ? substr((string) $emp->date_of_birth, 0, 10) : null, $end);
        $pfApplies = self::pfApplies($emp);
        $pf = Statutory::pf(Statutory::rule($companyId, 'pf'), $pfWage, $pfApplies && $type !== 'fnf', $age);
        $covered = DB::table('payroll_entries as pe')->join('payroll_runs as r', 'r.id', '=', 'pe.payroll_run_id')->where('pe.employee_id', $userId)
            ->whereIn('r.period', Statutory::esicPeriodMonths($period))->where('r.id', '!=', $run->id)->whereNotIn('r.status', ['draft', 'cancelled'])
            ->where('pe.esic_employee', '>', 0)->exists();
        $esi = Statutory::esic(Statutory::rule($companyId, 'esic'), $type === 'regular' ? $esiFull : $esiEarned, $esiEarned,
            self::esicApplies($emp) && $type !== 'fnf', $covered, (bool) ($emp->disability ?? false));
        $state = self::stateOf($emp);
        $pt = $type === 'regular' && $state ? Statutory::pt(Statutory::rule($companyId, 'pt', $state), $ptGross, $month, $emp->gender) : 0.0;
        $lwf = $type === 'regular' && $state ? Statutory::lwf(Statutory::rule($companyId, 'lwf', $state), $month) : ['employee' => 0.0, 'employer' => 0.0];
        if ($type === 'regular' && ! $state) {
            $exceptions[] = ['severity' => 'warning', 'message' => 'No state on the branch or employee: professional tax and LWF skipped'];
        }

        // loans and advances
        $loanRecovery = 0.0;
        $loanLines = [];
        if ($type !== 'off_cycle') {
            foreach (DB::table('employee_loans')->where('employee_id', $userId)->where('status', 'active')->where('start_period', '<=', $period)
                ->where('balance', '>', 0)->orderBy('id')->get() as $loan) {
                $paid = (float) DB::table('loan_repayments')->where('loan_id', $loan->id)->where('payroll_run_id', $run->id)->sum('amount');
                $amount = round($type === 'fnf' ? (float) $loan->balance + $paid : min((float) $loan->emi, (float) $loan->balance + $paid), 2);
                if ($amount > 0) {
                    $loanRecovery += $amount;
                    $loanLines[] = ['loanId' => (int) $loan->id, 'amount' => $amount];
                    $lines[] = ['code' => 'LOAN' . $loan->id, 'name' => ucfirst($loan->kind) . ' recovery', 'kind' => 'deduction', 'source' => 'loan', 'full' => 0,
                        'amount' => $amount, 'taxable' => false, 'pf' => false, 'esi' => false, 'pt' => false, 'group' => 'regular', 'loanId' => (int) $loan->id];
                }
            }
        }

        // income tax
        $ptAnnualFuture = $pt;
        $tax = null;
        $tds = 0.0;
        $current = ['basic' => 0.0, 'hra' => 0.0, 'pt' => $pt];
        foreach ($lines as $l) {
            if ($l['source'] === 'salary' && in_array($l['code'], ['BASIC', 'DA'], true)) {
                $current['basic'] += $l['amount'];
            } elseif ($l['source'] === 'salary' && $l['code'] === 'HRA') {
                $current['hra'] += $l['amount'];
            }
        }
        $dob = $emp->date_of_birth ? substr((string) $emp->date_of_birth, 0, 10) : null;
        $lwd = self::lastWorkingDay($userId);
        if ($type === 'regular') {
            $futureMonthly = ($lwd && $lwd <= $end) ? 0.0 : round(array_sum(array_map(fn ($l) => $l['kind'] === 'earning' && $l['taxable'] ? (float) $l['monthly'] : 0, $salary['lines'])), 2);
            $future = ['basic' => ($fullByCode['BASIC'] ?? 0) + ($fullByCode['DA'] ?? 0), 'hra' => $fullByCode['HRA'] ?? 0, 'pt' => $ptAnnualFuture];
            $tax = self::projection($companyId, $userId, $period, (int) $run->id, $taxable, $futureMonthly, $current, $future, $dob);
            $tds = $tax['monthly'];
        } elseif ($type === 'off_cycle' && $taxable > 0) {
            // tax on the extra payment = annual tax with it − annual tax without it (paid now in full)
            $sal = self::salaryFor($companyId, $userId, $end);
            $monthly = $sal ? round(array_sum(array_map(fn ($l) => $l['kind'] === 'earning' && $l['taxable'] ? (float) $l['monthly'] : 0, $sal['lines'])), 2) : 0.0;
            $without = self::projection($companyId, $userId, $period, (int) $run->id, 0, $monthly, [], [], $dob);
            $tax = self::projection($companyId, $userId, $period, (int) $run->id, $taxable, $monthly, [], [], $dob);
            $tds = max(0.0, $tax['tax']['total'] - $without['tax']['total']);
            $tax['monthly'] = $tds;
        }

        $structureDeductions = round(array_sum(array_map(fn ($l) => $l['kind'] === 'deduction' && $l['source'] === 'salary' ? $l['amount'] : 0, $lines)), 2);
        $fnfDeductions = round(array_sum(array_map(fn ($l) => $l['kind'] === 'deduction' && $l['source'] === 'fnf' ? $l['amount'] : 0, $lines)), 2);
        $other = round($structureDeductions + $adjDeductions + $fnfDeductions, 2);
        $deductions = round($pf['employee'] + $esi['employee'] + $pt + $lwf['employee'] + $tds + $loanRecovery + $other, 2);
        $net = round($gross - $deductions);
        $employerCost = round($gross + $pf['epf'] + $pf['eps'] + $pf['edli'] + $pf['admin'] + $esi['employer'] + $lwf['employer'], 2);

        // exceptions
        if ($net < 0) {
            $exceptions[] = ['severity' => 'error', 'message' => 'Net pay is negative (₹' . number_format($net, 2) . ')'];
        }
        if (! $emp->account_number || ! $emp->bank_identifier_code) {
            $exceptions[] = ['severity' => 'warning', 'message' => 'Bank account or IFSC missing'];
        }
        if ($tds > 0 && ! $emp->tax_payer_id) {
            $exceptions[] = ['severity' => 'warning', 'message' => 'PAN missing — TDS may apply at 20% (section 206AA)'];
        }
        if ($pf['employee'] > 0 && ! $emp->uan) {
            $exceptions[] = ['severity' => 'warning', 'message' => 'UAN missing for a PF member'];
        }
        if ($esi['employee'] > 0 && ! $emp->esic_ip_number) {
            $exceptions[] = ['severity' => 'warning', 'message' => 'ESIC IP number missing'];
        }
        $variance = null;
        if ($type === 'regular') {
            $prev = DB::table('payroll_entries as pe')->join('payroll_runs as r', 'r.id', '=', 'pe.payroll_run_id')->where('pe.employee_id', $userId)
                ->where('r.run_type', 'regular')->where('r.period', '<', $period)->whereNotIn('r.status', ['draft', 'cancelled'])
                ->orderByDesc('r.period')->value('pe.net_pay');
            if ($prev !== null && (float) $prev > 0) {
                $variance = round(($net - (float) $prev) / (float) $prev * 100, 2);
                if (abs($variance) > (float) $settings['variance_threshold']) {
                    $exceptions[] = ['severity' => 'warning', 'message' => "Net pay changed {$variance}% from last month"];
                }
            }
        }

        $earningsBreakdown = [];
        $deductionsBreakdown = [];
        foreach ($lines as $l) {
            if ($l['kind'] === 'earning') {
                $earningsBreakdown[$l['name']] = ($earningsBreakdown[$l['name']] ?? 0) + $l['amount'];
            } else {
                $deductionsBreakdown[$l['name']] = ($deductionsBreakdown[$l['name']] ?? 0) + $l['amount'];
            }
        }
        foreach (['Provident Fund' => $pf['employee'], 'ESIC' => $esi['employee'], 'Professional Tax' => $pt, 'Labour Welfare Fund' => $lwf['employee'], 'Income Tax (TDS)' => $tds] as $k => $v) {
            if ($v > 0) {
                $deductionsBreakdown[$k] = $v;
            }
        }

        $basicFull = ($fullByCode['BASIC'] ?? 0);

        return ['arrears' => $arrearsRows, 'row' => [
            'engine' => 2, 'revision_id' => $salary['revisionId'] ?? null,
            'basic_salary' => $basicFull, 'component_earnings' => round($gross - ($current['basic'] ?? 0), 2), 'total_earnings' => $gross,
            'total_deductions' => $deductions, 'gross_pay' => $gross, 'net_pay' => $net, 'overtime_amount' => 0, 'overtime_hours' => $days['overtimeHours'],
            'per_day_salary' => $days['periodDays'] > 0 ? round(array_sum($fullByCode) / $days['periodDays'], 2) : 0, 'unpaid_leave_deduction' => 0,
            'working_days' => (int) round($days['periodDays']), 'present_days' => $days['paidDays'], 'full_present_days' => (int) floor($days['paidDays']),
            'half_days' => $days['lopDetail']['halfDay'] ?? 0, 'holiday_days' => 0, 'paid_leave_days' => 0,
            'unpaid_leave_days' => $days['lopDetail']['unpaidLeave'] ?? 0, 'absent_days' => (int) round(($days['lopDetail']['absent'] ?? 0) + ($days['lopDetail']['unmarked'] ?? 0)),
            'earnings_breakdown' => json_encode($earningsBreakdown), 'deductions_breakdown' => json_encode($deductionsBreakdown),
            'period_days' => $days['periodDays'], 'paid_days' => $days['paidDays'], 'lop_days' => $days['lop'], 'not_employed_days' => $days['notEmployed'],
            'lines' => json_encode($lines), 'arrears' => round($arrears, 2), 'adjustments' => round($adjTotal - $adjDeductions, 2),
            'pf_wage' => $pf['wage'], 'pf_employee' => $pf['employee'], 'pf_employer_epf' => $pf['epf'], 'pf_employer_eps' => $pf['eps'],
            'pf_edli' => $pf['edli'], 'pf_admin' => $pf['admin'], 'esi_wage' => $esi['wage'], 'esic_employee' => $esi['employee'], 'esic_employer' => $esi['employer'],
            'pt' => $pt, 'lwf_employee' => $lwf['employee'], 'lwf_employer' => $lwf['employer'], 'tds' => $tds, 'loan_recovery' => round($loanRecovery, 2),
            'other_deductions' => $other, 'employer_cost' => $employerCost, 'taxable_income' => $taxable, 'tax' => $tax ? json_encode($tax) : null,
            'state' => $state, 'branch_id' => $emp->branch_id, 'department_id' => $emp->department_id, 'cost_center_id' => $emp->cost_center_id ?? null,
            'variance_pct' => $variance, 'exceptions' => json_encode($exceptions),
            'notes' => $loanLines ? json_encode(['loans' => $loanLines]) : null,
        ]];
    }

    /** Arrear rows: difference between today's effective revision and what finalised months paid. */
    private static function retro(int $companyId, int $userId, string $period, int $runId): array
    {
        $out = [];
        $sources = DB::table('payroll_entries as pe')->join('payroll_runs as r', 'r.id', '=', 'pe.payroll_run_id')->where('pe.employee_id', $userId)
            ->where('pe.engine', 2)->where('r.run_type', 'regular')->where('r.period', '<', $period)->whereIn('r.status', self::FINAL)
            ->where('r.id', '!=', $runId)->orderBy('r.period')->get(['pe.*', 'r.period as run_period', 'r.pay_period_end']);
        foreach ($sources as $s) {
            $rev = self::revisionFor($userId, substr((string) $s->pay_period_end, 0, 10));
            if (! $rev || (int) $rev->id === (int) $s->revision_id) {
                continue;
            }
            if (DB::table('payroll_arrears')->where('source_entry_id', $s->id)->where('revision_id', $rev->id)->exists()) {
                continue;
            }
            $ratio = (float) $s->period_days > 0 ? (float) $s->paid_days / (float) $s->period_days : 0.0;
            $paid = [];
            foreach (json_decode((string) $s->lines, true) ?: [] as $l) {
                if (($l['source'] ?? '') === 'salary' && $l['kind'] === 'earning') {
                    $paid[$l['code']] = ['amount' => (float) $l['amount'], 'pf' => (bool) $l['pf']];
                }
            }
            $diff = 0.0;
            $pfDiff = 0.0;
            $new = [];
            foreach (json_decode((string) $rev->breakdown, true) ?: [] as $l) {
                if ($l['kind'] !== 'earning') {
                    continue;
                }
                $amount = ($l['prorate'] ?? true) ? round((float) $l['monthly'] * $ratio, 2) : ($s->paid_days > 0 ? (float) $l['monthly'] : 0.0);
                $new[$l['code']] = ['amount' => $amount, 'pf' => (bool) ($l['pf'] ?? false)];
            }
            foreach (array_unique(array_merge(array_keys($paid), array_keys($new))) as $code) {
                $d = ($new[$code]['amount'] ?? 0) - ($paid[$code]['amount'] ?? 0);
                $diff += $d;
                if ($new[$code]['pf'] ?? $paid[$code]['pf'] ?? false) {
                    $pfDiff += $d;
                }
            }
            $already = (float) DB::table('payroll_arrears')->where('source_entry_id', $s->id)->sum('amount');
            $alreadyPf = (float) DB::table('payroll_arrears')->where('source_entry_id', $s->id)->sum('pf_amount');
            $diff = round($diff - $already, 2);
            if (abs($diff) >= 1) {
                $out[] = ['source_entry_id' => (int) $s->id, 'revision_id' => (int) $rev->id, 'period' => $s->run_period, 'amount' => $diff, 'pf_amount' => round($pfDiff - $alreadyPf, 2)];
            }
        }

        return $out;
    }
}
