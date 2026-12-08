<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Travel & Expenses (applied after Payroll; skipped until its migration has run).
 *
 *   travelPolicies     most specific policy (grade + department + travel type) decides the approval chain, notice,
 *                      max days, advance %, hotel / per-diem limits and allowed modes
 *   travel (trips)     draft → submit (policy + budget checks) → approval matrix (manager / HOD / finance) → book →
 *                      advance (payroll or bank) → complete → settled by the expense claim
 *   travelBudgets      yearly budget per department / cost centre with committed and spent amounts (warn or block)
 *   expenseCategories  per-line and per-period limits (flag or block), receipt rules, mileage / per-diem rates, GL code
 *   expenseClaims      lines with receipts → submit → manager approval (partial per line) → finance verification →
 *                      reimbursement through payroll or bank, net of the trip advance (recovery when the advance was higher)
 *   expenses           claim lines (and the older trip expenses): currency conversion, mileage / per diem, duplicate checks
 */
class TravelExpense
{
    public const ROLES = ['manager', 'hod', 'finance'];

    private const TRIP_STATUSES = ['draft', 'pending', 'approved', 'rejected', 'booked', 'planned', 'ongoing', 'completed', 'settled', 'cancelled'];

    public static function ready(): bool
    {
        return SchemaCache::hasTable('expense_claims') && SchemaCache::hasColumn('trips', 'approval_chain');
    }

    // ================================================================== defaults

    public static function seed(int $companyId): void
    {
        if (DB::table('expense_categories')->where('company_id', $companyId)->exists()) {
            return;
        }
        $now = now();
        $rows = [
            ['Travel fare', 'FARE', 'expense', null, null, 'none', true, 0, null, null, '6401'],
            ['Hotel', 'HOTEL', 'expense', null, null, 'none', true, 0, null, null, '6402'],
            ['Meals', 'MEALS', 'expense', 2000, null, 'none', true, 500, null, null, '6403'],
            ['Local conveyance', 'CONVEYANCE', 'expense', null, 10000, 'month', true, 300, null, null, '6404'],
            ['Mileage (own vehicle)', 'MILEAGE', 'mileage', null, null, 'none', false, 0, 10, null, '6405'],
            ['Per diem', 'PERDIEM', 'per_diem', null, null, 'none', false, 0, 1500, 5000, '6406'],
            ['Phone & internet', 'PHONE', 'expense', null, 2000, 'month', true, 0, null, null, '6407'],
            ['Other', 'OTHER', 'expense', null, null, 'none', true, 0, null, null, '6499'],
        ];
        foreach ($rows as [$name, $code, $kind, $limit, $period, $periodType, $receipt, $above, $rate, $rateIntl, $gl]) {
            DB::table('expense_categories')->insert(['name' => $name, 'code' => $code, 'kind' => $kind, 'limit_amount' => $limit, 'period_limit' => $period,
                'limit_period' => $periodType, 'limit_action' => 'flag', 'requires_receipt' => $receipt, 'receipt_above' => $above, 'rate' => $rate,
                'rate_international' => $rateIntl, 'taxable' => false, 'gl_code' => $gl, 'status' => 'active', 'company_id' => $companyId,
                'created_by' => $companyId, 'created_at' => $now, 'updated_at' => $now]);
        }
        if (! DB::table('travel_policies')->where('company_id', $companyId)->exists()) {
            DB::table('travel_policies')->insert(['name' => 'Standard travel policy', 'travel_type' => 'any', 'approval_chain' => 'manager',
                'escalate_above' => 100000, 'min_notice_days' => 3, 'max_days' => 30, 'max_advance_percent' => 50, 'hotel_limit' => 5000,
                'per_diem_domestic' => 1500, 'per_diem_international' => 5000,
                'allowed_modes' => 'Flight (economy), Train (AC), Bus, Cab, Own vehicle', 'status' => 'active', 'company_id' => $companyId,
                'created_by' => $companyId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    // ================================================================== rules

    private static function emp(int $userId): ?object
    {
        return DB::table('employees')->where('user_id', $userId)->first();
    }

    /** Most specific active policy for the employee and travel type. */
    public static function policyFor(int $companyId, int $userId, string $type): ?object
    {
        self::seed($companyId);
        $emp = self::emp($userId);
        $best = null;
        $bestScore = -1;
        foreach (DB::table('travel_policies')->where('company_id', $companyId)->where('status', 'active')->get() as $p) {
            if ($p->travel_type !== 'any' && $p->travel_type !== $type) {
                continue;
            }
            if ($p->grade_id && (int) $p->grade_id !== (int) ($emp->grade_id ?? 0)) {
                continue;
            }
            if ($p->department_id && (int) $p->department_id !== (int) ($emp->department_id ?? 0)) {
                continue;
            }
            $score = ($p->grade_id ? 4 : 0) + ($p->department_id ? 2 : 0) + ($p->travel_type !== 'any' ? 1 : 0);
            if ($score > $bestScore) {
                [$best, $bestScore] = [$p, $score];
            }
        }

        return $best;
    }

    /** May the caller decide the step `$role` for `$employeeId`? Never their own; owners always. */
    public static function canApprove(string $role, int $employeeId, ApiContext $ctx, array $permission): bool
    {
        if ((int) $ctx->user->id === $employeeId || $ctx->support) {
            return false;
        }
        if ($ctx->tier === 'company') {
            return true;
        }
        $emp = self::emp($employeeId);
        $hasPermission = $ctx->isStaff() && $ctx->can($permission);
        if ($role === 'manager') {
            return $emp && $emp->reporting_manager_id ? (int) $emp->reporting_manager_id === (int) $ctx->user->id : $hasPermission;
        }
        if ($role === 'hod') {
            $head = $emp && $emp->department_id ? DB::table('departments')->where('id', $emp->department_id)->value('head_id') : null;

            return $head ? (int) $head === (int) $ctx->user->id : $hasPermission;
        }

        return $hasPermission;
    }

    private static function chainLabel(string $role): string
    {
        return ['manager' => 'Reporting manager', 'hod' => 'Head of department', 'finance' => 'Finance'][$role] ?? ucfirst($role);
    }

    /** Employees see their own records plus those of people who report to them (to approve). */
    private static function scope(string $table, string $column = 'employee_id'): \Closure
    {
        return function ($q, ModuleEngine $e) use ($table, $column) {
            if ($e->ctx->companyId) {
                self::seed((int) $e->ctx->companyId);
            }
            $e->applyTenantScope($q, $table, 't');
            if ($e->ctx->isEmployee()) {
                $me = (int) $e->ctx->user->id;
                $q->where(fn ($w) => $w->where("t.{$column}", $me)
                    ->orWhereIn("t.{$column}", fn ($s) => $s->from('employees')->select('user_id')->where('reporting_manager_id', $me)));
            }
        };
    }

    /** Employees change only their own records (team members' records are visible to approve, not to edit). */
    private static function assertOwnForEmployee(ModuleEngine $e, ?int $ownerId): void
    {
        if ($e->ctx->isEmployee() && $ownerId !== null && $ownerId !== (int) $e->ctx->user->id) {
            throw new HttpException(403, 'You can only change your own requests.');
        }
    }

    private static function fy(string $date): string
    {
        return Statutory::fy($date);
    }

    /** Budget row for a department / cost centre in the FY of $date with committed and spent amounts. */
    public static function budgetFor(int $companyId, ?int $departmentId, ?int $costCenterId, string $date): ?array
    {
        $fy = self::fy($date);
        $b = DB::table('travel_budgets')->where('company_id', $companyId)->where('fy', $fy)->where('status', 'active')
            ->where(fn ($q) => $q->when($costCenterId, fn ($x) => $x->orWhere('cost_center_id', $costCenterId))
                ->when($departmentId, fn ($x) => $x->orWhere('department_id', $departmentId)))
            ->orderByRaw('cost_center_id is null')->first();
        if (! $b) {
            return null;
        }
        $used = self::committed($b);

        return ['row' => $b, 'committed' => $used, 'remaining' => round((float) $b->amount - $used, 2)];
    }

    /** Estimated cost of approved / pending trips of the budget's department or cost centre in its FY. */
    public static function committed(object $b, ?int $excludeTripId = null): float
    {
        $months = Statutory::fyMonths($b->fy);
        $from = $months[0] . '-01';
        $to = date('Y-m-t', strtotime(end($months) . '-01'));

        return (float) DB::table('trips')->where('company_id', $b->company_id)
            ->when($b->cost_center_id, fn ($q) => $q->where('cost_center_id', $b->cost_center_id), fn ($q) => $q->where('department_id', $b->department_id))
            ->whereIn('status', ['pending', 'approved', 'booked', 'ongoing', 'completed', 'settled'])->whereBetween('start_date', [$from, $to])
            ->when($excludeTripId, fn ($q) => $q->where('id', '!=', $excludeTripId))->sum(DB::raw('coalesce(estimated_cost, 0)'));
    }

    /** First month (from this one) whose regular payroll is still open. */
    public static function nextOpenPeriod(ApiContext $ctx): string
    {
        $t = strtotime(now()->format('Y-m-01'));
        for ($i = 0; $i < 12; $i++) {
            $period = date('Y-m', strtotime("+{$i} month", $t));
            $closed = DB::table('payroll_runs')->where('period', $period)->where('run_type', 'regular')->whereIn('status', ['approved', 'locked', 'released'])
                ->where(fn ($q) => $q->where('company_id', $ctx->companyId)->orWhere(fn ($x) => $x->whereNull('company_id')->whereIn('created_by', $ctx->companyUserIds)))->exists();
            if (! $closed) {
                return $period;
            }
        }

        return date('Y-m', strtotime('+12 month', $t));
    }

    private static function payrollAdjustment(ApiContext $ctx, int $employeeId, string $kind, float $amount, bool $taxable, string $note): int
    {
        if (! Payroll::ready()) {
            throw ValidationException::withMessages(['mode' => 'Payroll is not installed — pay by bank instead.']);
        }

        return (int) DB::table('payroll_adjustments')->insertGetId(['employee_id' => $employeeId, 'period' => self::nextOpenPeriod($ctx), 'kind' => $kind,
            'amount' => round($amount, 2), 'taxable' => $taxable, 'pf_applicable' => false, 'note' => mb_substr($note, 0, 500), 'status' => 'approved',
            'approved_by' => $ctx->user->id, 'approved_at' => now(), 'company_id' => $ctx->companyId, 'created_by' => $ctx->user->id,
            'created_at' => now(), 'updated_at' => now()]);
    }

    // ================================================================== apply

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $defs['expenseCategories'] = self::categoriesDef();
        $defs['travelPolicies'] = self::policiesDef();
        $defs['travelBudgets'] = self::budgetsDef();
        $defs['travel'] = self::tripsDef($defs['travel']);
        $defs['expenseClaims'] = self::claimsDef();
        $defs['expenses'] = self::linesDef($defs['expenses']);

        return $defs;
    }

    // ================================================================== masters

    private static function categoriesDef(): array
    {
        return [
            'title' => 'Expense Categories', 'table' => 'expense_categories',
            'scope' => function ($q, ModuleEngine $e) {
                if ($e->ctx->companyId) {
                    self::seed((int) $e->ctx->companyId);
                }
                $e->applyTenantScope($q, 'expense_categories', 't');
            },
            'formConfig' => ['labels' => ['name' => 'Name', 'code' => 'Code', 'glCode' => 'GL code'], 'locked' => ['name']],
            'fields' => [
                'name' => F::col('name'),
                'code' => F::col('code'),
                'kind' => F::col('kind', null, ['values' => ['expense', 'mileage', 'per_diem']]),
                'limitAmount' => F::num('limit_amount'),
                'periodLimit' => F::num('period_limit'),
                'limitPeriod' => F::col('limit_period', null, ['values' => ['none', 'day', 'month', 'year']]),
                'limitAction' => F::col('limit_action', null, ['values' => ['flag', 'block']]),
                'requiresReceipt' => F::bool('requires_receipt'),
                'receiptAbove' => F::num('receipt_above'),
                'rate' => F::num('rate'),
                'rateInternational' => F::num('rate_international'),
                'taxable' => F::bool('taxable'),
                'glCode' => F::col('gl_code'),
            ],
            'status' => F::statusCol('status', ['active', 'inactive']),
            'unique' => ['name'],
            'protect' => ['trip_expenses' => 'category_id'],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('expense_categories')->find($id) : null;
                $kind = $row['kind'] ?? $cur->kind ?? 'expense';
                if (in_array($kind, ['mileage', 'per_diem'], true) && (float) ($row['rate'] ?? $cur->rate ?? 0) <= 0) {
                    throw ValidationException::withMessages(['rate' => $kind === 'mileage' ? 'Enter the rate per km.' : 'Enter the per-diem rate per day.']);
                }
                if (($row['period_limit'] ?? $cur->period_limit ?? null) && ($row['limit_period'] ?? $cur->limit_period ?? 'none') === 'none') {
                    throw ValidationException::withMessages(['limitPeriod' => 'Pick the period the limit applies to (day, month or year).']);
                }
                foreach (['limit_amount' => 'limitAmount', 'period_limit' => 'periodLimit', 'receipt_above' => 'receiptAbove', 'rate' => 'rate'] as $col => $key) {
                    if (isset($row[$col]) && (float) $row[$col] < 0) {
                        throw ValidationException::withMessages([$key => 'Amounts cannot be negative.']);
                    }
                }
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
        ];
    }

    private static function policiesDef(): array
    {
        return [
            'title' => 'Travel Policies', 'table' => 'travel_policies', 'employee' => 'hidden',
            'scope' => function ($q, ModuleEngine $e) {
                if ($e->ctx->companyId) {
                    self::seed((int) $e->ctx->companyId);
                }
                $e->applyTenantScope($q, 'travel_policies', 't');
            },
            'fields' => [
                'name' => F::col('name'),
                'grade' => F::ref('grades', 'grade_id', 'r.name', false),
                'department' => F::ref('departments', 'department_id', 'r.name', false),
                'travelType' => F::col('travel_type', null, ['values' => ['any', 'domestic', 'international']]),
                'approvalChain' => F::col('approval_chain'),
                'escalateAbove' => F::num('escalate_above'),
                'minNoticeDays' => F::col('min_notice_days', 'int'),
                'maxDays' => F::col('max_days', 'int'),
                'maxAdvancePercent' => F::num('max_advance_percent'),
                'hotelLimit' => F::num('hotel_limit'),
                'perDiemDomestic' => F::num('per_diem_domestic'),
                'perDiemInternational' => F::num('per_diem_international'),
                'allowedModes' => F::col('allowed_modes'),
            ],
            'status' => F::statusCol('status', ['active', 'inactive']),
            'unique' => ['name'],
            'protect' => ['trips' => 'policy_id'],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                if (array_key_exists('approval_chain', $row)) {
                    $chain = array_values(array_unique(array_filter(array_map(fn ($v) => strtolower(trim($v)), explode(',', (string) $row['approval_chain'])))));
                    $bad = array_diff($chain, self::ROLES);
                    if (! $chain || $bad) {
                        throw ValidationException::withMessages(['approvalChain' => 'Use one or more of: manager, hod, finance (comma separated, in order).']);
                    }
                    $row['approval_chain'] = implode(',', $chain);
                }
                if (isset($row['max_advance_percent']) && ((float) $row['max_advance_percent'] < 0 || (float) $row['max_advance_percent'] > 100)) {
                    throw ValidationException::withMessages(['maxAdvancePercent' => 'Advance limit is a percentage between 0 and 100.']);
                }
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
        ];
    }

    private static function budgetsDef(): array
    {
        $committed = "(select coalesce(sum(tr.estimated_cost), 0) from trips tr where tr.company_id = t.company_id
            and (case when t.cost_center_id is not null then tr.cost_center_id = t.cost_center_id else tr.department_id = t.department_id end)
            and tr.status in ('pending','approved','booked','ongoing','completed','settled')
            and tr.start_date between to_date(left(t.fy, 4) || '-04-01', 'YYYY-MM-DD') and to_date(left(t.fy, 4) || '-04-01', 'YYYY-MM-DD') + interval '1 year' - interval '1 day')";

        return [
            'title' => 'Travel Budgets', 'table' => 'travel_budgets', 'employee' => 'hidden',
            'fields' => [
                'fy' => F::col('fy'),
                'department' => F::ref('departments', 'department_id', 'r.name', false),
                'costCenter' => F::ref('cost_centers', 'cost_center_id', 'r.name', false),
                'amount' => F::num('amount'),
                'committed' => F::expr($committed, 'number'),
                'remaining' => F::expr("t.amount - {$committed}", 'number'),
                'utilisation' => F::expr("case when t.amount > 0 then round({$committed} / t.amount * 100, 1) end", 'number'),
                'enforce' => F::bool('enforce', ['Block', 'Warn']),
                'note' => F::col('note'),
            ],
            'status' => F::statusCol('status', ['active', 'inactive']),
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('travel_budgets')->find($id) : null;
                $fy = trim((string) ($row['fy'] ?? $cur->fy ?? Statutory::fy(now()->toDateString())));
                if (! preg_match('/^20\d\d-\d\d$/', $fy)) {
                    throw ValidationException::withMessages(['fy' => 'Financial year looks like 2026-27.']);
                }
                $row['fy'] = $fy;
                $dept = $row['department_id'] ?? $cur->department_id ?? null;
                $cc = $row['cost_center_id'] ?? $cur->cost_center_id ?? null;
                if (! $dept && ! $cc) {
                    throw ValidationException::withMessages(['department' => 'Pick a department or a cost centre.']);
                }
                if ((float) ($row['amount'] ?? $cur->amount ?? 0) <= 0) {
                    throw ValidationException::withMessages(['amount' => 'Enter the budget amount.']);
                }
                if (DB::table('travel_budgets')->where('company_id', $e->ctx->companyId)->where('fy', $fy)
                    ->where(fn ($q) => $dept ? $q->where('department_id', $dept) : $q->whereNull('department_id'))
                    ->where(fn ($q) => $cc ? $q->where('cost_center_id', $cc) : $q->whereNull('cost_center_id'))
                    ->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                    throw ValidationException::withMessages(['fy' => 'A budget for this department / cost centre and year already exists.']);
                }
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
        ];
    }

    // ================================================================== trips

    private static function tripsDef(array $def): array
    {
        $perm = ['approve-trips'];
        $def['self'] = null;
        $def['scope'] = self::scope('trips');
        $def['lockAfterDecision'] = false;
        $def['fields'] = [
            'employee' => F::user('employee_id'),
            'tripType' => F::col('trip_type', null, ['values' => ['domestic', 'international']]),
            'fromCity' => F::col('from_city'),
            'to' => F::col('destination'),
            'from' => F::date('start_date'),
            'endDate' => F::date('end_date'),
            'dates' => F::expr("to_char(t.start_date, 'DD Mon') || ' – ' || to_char(t.end_date, 'DD Mon YYYY')"),
            'purpose' => F::col('purpose'),
            'travelMode' => F::col('travel_mode'),
            'estimatedCost' => F::num('estimated_cost'),
            'advance' => F::num('advance_amount'),
            'advanceStatus' => F::expr("initcap(coalesce(t.advance_status, ''))"),
            'policy' => F::expr('(select p.name from travel_policies p where p.id = t.policy_id)'),
            'approvalStep' => F::expr("case when t.status = 'pending' then (t.approval_level + 1) || ' of ' || json_array_length(t.approval_chain::json) || ': ' || initcap(t.approval_chain::json->>t.approval_level) end"),
            'policyFlags' => F::expr("(select string_agg(f, '; ') from json_array_elements_text(coalesce(t.policy_flags::json, '[]'::json)) f)"),
            'booking' => F::expr("nullif(concat_ws(' · ', t.booking_reference, t.booking_details, case when t.booking_cost is not null then '₹' || t.booking_cost end), '')"),
            'settlement' => F::expr('t.settlement_amount', 'number'),
            'rejectionReason' => F::expr('t.rejection_reason'),
            'description' => F::col('description'),
        ];
        $def['status'] = F::statusCol('status', self::TRIP_STATUSES);
        $def['statusLocked'] = true;
        $def['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
            $cur = $id ? DB::table('trips')->find($id) : null;
            if ($cur) {
                self::assertOwnForEmployee($e, (int) $cur->employee_id);
                if (! in_array($cur->status, ['draft', 'rejected', 'planned'], true)) {
                    throw ValidationException::withMessages(['_' => 'Only a draft or rejected trip can be changed. Cancel it and raise a new one.']);
                }
            }
            $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? $e->ctx->user->id);
            if ($e->ctx->isEmployee()) {
                $emp = (int) $e->ctx->user->id;
            }
            $row['employee_id'] = $emp;
            $start = $row['start_date'] ?? $cur->start_date ?? null;
            $end = $row['end_date'] ?? $cur->end_date ?? $start;
            if (! $start) {
                throw ValidationException::withMessages(['from' => 'Pick the travel start date.']);
            }
            if ($end < $start) {
                throw ValidationException::withMessages(['endDate' => 'The trip ends before it starts.']);
            }
            $row['end_date'] = $end;
            $estimate = (float) ($row['estimated_cost'] ?? $cur->estimated_cost ?? 0);
            $advance = (float) ($row['advance_amount'] ?? $cur->advance_amount ?? 0);
            if ($estimate < 0 || $advance < 0) {
                throw ValidationException::withMessages(['estimatedCost' => 'Amounts cannot be negative.']);
            }
            $type = $row['trip_type'] ?? $cur->trip_type ?? 'domestic';
            $policy = self::policyFor((int) $e->ctx->companyId, $emp, $type);
            $flags = [];
            if ($policy) {
                if ($advance > 0 && $advance > $estimate * (float) $policy->max_advance_percent / 100) {
                    throw ValidationException::withMessages(['advance' => 'The advance can be at most ' . (float) $policy->max_advance_percent . '% of the estimated cost (' . $policy->name . ').']);
                }
                $notice = (int) floor((strtotime($start) - strtotime(now()->toDateString())) / 86400);
                if ($notice < (int) $policy->min_notice_days) {
                    $flags[] = "Short notice: {$notice} day(s), policy asks for {$policy->min_notice_days}";
                }
                $days = (int) floor((strtotime($end) - strtotime($start)) / 86400) + 1;
                if ($policy->max_days && $days > (int) $policy->max_days) {
                    $flags[] = "{$days} days — policy allows {$policy->max_days}";
                }
                $mode = trim((string) ($row['travel_mode'] ?? $cur->travel_mode ?? ''));
                $allowed = array_filter(array_map('trim', explode(',', (string) $policy->allowed_modes)));
                if ($mode !== '' && $allowed && ! in_array(strtolower($mode), array_map('strtolower', $allowed), true)) {
                    $flags[] = "Travel mode \"{$mode}\" is outside the policy (" . implode(', ', $allowed) . ')';
                }
            }
            $row['policy_id'] = $policy->id ?? null;
            $row['policy_flags'] = json_encode($flags);
            $e2 = self::emp($emp);
            $row['department_id'] = $e2->department_id ?? null;
            $row['cost_center_id'] = $e2->cost_center_id ?? null;
            if ($creating) {
                $row['status'] = 'draft';
                $row['company_id'] = $e->ctx->companyId;
                $row['advance_status'] = $advance > 0 ? 'requested' : null;
            } elseif ($cur && $cur->status === 'rejected') {
                $row['status'] = 'draft';
            }
            if (array_key_exists('advance_amount', $row) && ! $creating) {
                $row['advance_status'] = $advance > 0 ? 'requested' : null;
            }

            return $row;
        };
        $def['delete'] = function (int $id, ModuleEngine $e) {
            $t = DB::table('trips')->find($id);
            self::assertOwnForEmployee($e, (int) $t->employee_id);
            if (! in_array($t->status, ['draft', 'rejected', 'cancelled', 'planned'], true)) {
                throw ValidationException::withMessages(['_' => 'Cancel the trip instead of deleting it.']);
            }
            DB::table('trips')->where('id', $id)->delete();
        };
        $def['rowActions'] = [
            'submit' => ['label' => 'Submit for approval', 'icon' => 'send', 'tone' => 'primary', 'ability' => 'read',
                'visible' => fn (array $r) => in_array($r['status'], ['Draft', 'Rejected'], true),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::submitTrip($id, $e)],
            'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'ability' => 'read',
                'fields' => [F::field('note', 'Comments', 'textarea')], 'visible' => fn (array $r) => $r['status'] === 'Pending',
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::decideTrip($id, $input, $e, true, $perm)],
            'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'ability' => 'read',
                'fields' => [F::field('note', 'Reason', 'textarea', ['required' => true])], 'visible' => fn (array $r) => $r['status'] === 'Pending',
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::decideTrip($id, $input, $e, false, $perm)],
            'book' => ['label' => 'Record booking', 'icon' => 'ticket', 'admin' => true, 'permission' => ['edit-trips'],
                'fields' => [F::field('bookingReference', 'PNR / booking reference', 'text', ['required' => true]), F::field('bookingDetails', 'Details', 'textarea'),
                    F::field('bookingCost', 'Booking cost (₹)', 'money')],
                'visible' => fn (array $r) => in_array($r['status'], ['Approved', 'Booked'], true),
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $cost = $input['bookingCost'] ?? null;
                    if ($cost !== null && $cost !== '' && (! is_numeric($cost) || (float) $cost < 0)) {
                        throw ValidationException::withMessages(['bookingCost' => 'Enter the cost in rupees.']);
                    }
                    DB::table('trips')->where('id', $id)->update(['status' => 'booked', 'booking_reference' => mb_substr((string) $input['bookingReference'], 0, 60),
                        'booking_details' => $input['bookingDetails'] ?? null, 'booking_cost' => $cost === '' ? null : $cost,
                        'booked_by' => $e->ctx->user->id, 'booked_at' => now(), 'updated_at' => now()]);

                    return 'Booking recorded';
                }],
            'payAdvance' => ['label' => 'Pay advance', 'icon' => 'wallet', 'admin' => true, 'permission' => ['approve-trip-expenses', 'manage-trip-expenses'],
                'fields' => [F::field('mode', 'Pay through', 'select', ['options' => ['Bank', 'Payroll'], 'required' => true]), F::field('reference', 'Bank / UTR reference', 'text')],
                'visible' => fn (array $r) => $r['advanceStatus'] === 'Approved',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $t = DB::table('trips')->find($id);
                    if ((int) $t->employee_id === (int) $e->ctx->user->id) {
                        throw ValidationException::withMessages(['_' => 'You cannot pay your own advance.']);
                    }
                    $mode = strtolower((string) $input['mode']);
                    if ($mode === 'bank' && trim((string) ($input['reference'] ?? '')) === '') {
                        throw ValidationException::withMessages(['reference' => 'Enter the bank / UTR reference.']);
                    }
                    $note = 'Travel advance — trip #' . $id . ' ' . $t->destination;
                    if ($mode === 'payroll') {
                        self::payrollAdjustment($e->ctx, (int) $t->employee_id, 'reimbursement', (float) $t->advance_amount, false, $note);
                    }
                    DB::table('trips')->where('id', $id)->update(['advance_status' => 'paid', 'advance_mode' => $mode, 'advance_paid_at' => now(),
                        'advance_reference' => $mode === 'bank' ? mb_substr((string) $input['reference'], 0, 60) : 'Payroll ' . self::nextOpenPeriod($e->ctx), 'updated_at' => now()]);

                    return $mode === 'payroll' ? 'Advance added to payroll for ' . self::nextOpenPeriod($e->ctx) : 'Advance marked as paid';
                }],
            'complete' => ['label' => 'Mark completed', 'icon' => 'check', 'ability' => 'read',
                'fields' => [F::field('report', 'Trip report', 'textarea')],
                'visible' => fn (array $r) => in_array($r['status'], ['Approved', 'Booked', 'Ongoing', 'Planned'], true),
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $t = DB::table('trips')->find($id);
                    if ((int) $t->employee_id !== (int) $e->ctx->user->id && ! $e->ctx->isTenantAdmin()) {
                        throw new HttpException(403, 'Only the traveller or HR can complete the trip.');
                    }
                    DB::table('trips')->where('id', $id)->update(['status' => 'completed', 'trip_report' => $input['report'] ?? $t->trip_report, 'updated_at' => now()]);

                    return 'Trip completed — submit an expense claim to settle it';
                }],
            'cancel' => ['label' => 'Cancel trip', 'icon' => 'x', 'tone' => 'danger', 'ability' => 'read',
                'visible' => fn (array $r) => in_array($r['status'], ['Draft', 'Pending', 'Approved', 'Booked', 'Planned'], true),
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $t = DB::table('trips')->find($id);
                    if ((int) $t->employee_id !== (int) $e->ctx->user->id && ! $e->ctx->isTenantAdmin()) {
                        throw new HttpException(403, 'Only the traveller or HR can cancel the trip.');
                    }
                    if ($t->advance_status === 'paid') {
                        throw ValidationException::withMessages(['_' => 'The advance is already paid — settle it with an expense claim first.']);
                    }
                    DB::table('trips')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);

                    return 'Trip cancelled';
                }],
        ];

        return $def;
    }

    private static function history(?string $json, array $entry): string
    {
        $list = json_decode((string) $json, true) ?: [];
        $list[] = $entry;

        return json_encode($list);
    }

    /** Each step of a request needs a different person (company owners excepted). */
    private static function assertNewApprover(?string $approvals, ModuleEngine $e): void
    {
        if ($e->ctx->tier === 'company') {
            return;
        }
        foreach (json_decode((string) $approvals, true) ?: [] as $a) {
            if (($a['event'] ?? '') === 'submitted') {
                $seen = []; // a resubmission starts a new round of approvals
                continue;
            }
            $seen[] = (int) ($a['byId'] ?? 0);
        }
        if (in_array((int) $e->ctx->user->id, $seen ?? [], true)) {
            throw new HttpException(403, 'You already approved an earlier step — another person must approve this one.');
        }
    }

    private static function submitTrip(int $id, ModuleEngine $e): string
    {
        $t = DB::table('trips')->find($id);
        if ((int) $t->employee_id !== (int) $e->ctx->user->id && ! $e->ctx->isTenantAdmin()) {
            throw new HttpException(403, 'Only the traveller or HR can submit the trip.');
        }
        if ((float) $t->estimated_cost <= 0) {
            throw ValidationException::withMessages(['estimatedCost' => 'Enter the estimated cost before submitting.']);
        }
        $policy = $t->policy_id ? DB::table('travel_policies')->find($t->policy_id) : self::policyFor((int) $e->ctx->companyId, (int) $t->employee_id, $t->trip_type);
        $chain = array_filter(array_map('trim', explode(',', (string) ($policy->approval_chain ?? 'manager'))));
        if ($policy && $policy->escalate_above && (float) $t->estimated_cost > (float) $policy->escalate_above && ! in_array('finance', $chain, true)) {
            $chain[] = 'finance';
        }
        $flags = json_decode((string) $t->policy_flags, true) ?: [];
        $budget = self::budgetFor((int) $e->ctx->companyId, $t->department_id ? (int) $t->department_id : null, $t->cost_center_id ? (int) $t->cost_center_id : null, (string) $t->start_date);
        if ($budget) {
            $remaining = (float) $budget['row']->amount - self::committed($budget['row'], $id);
            if ((float) $t->estimated_cost > $remaining) {
                if ($budget['row']->enforce) {
                    throw ValidationException::withMessages(['estimatedCost' => 'Over the travel budget: ₹' . number_format(max(0, $remaining)) . ' left for ' . $budget['row']->fy . '.']);
                }
                $flags[] = 'Over budget: ₹' . number_format(max(0, $remaining)) . ' left for ' . $budget['row']->fy;
            }
        }
        DB::table('trips')->where('id', $id)->update(['status' => 'pending', 'approval_chain' => json_encode(array_values($chain)), 'approval_level' => 0,
            'policy_flags' => json_encode(array_values(array_unique($flags))), 'rejection_reason' => null,
            'approvals' => self::history($t->approvals, ['event' => 'submitted', 'by' => $e->ctx->user->name, 'at' => now()->toDateTimeString()]), 'updated_at' => now()]);

        return 'Submitted — waiting for ' . strtolower(self::chainLabel($chain[0])) . ' approval' . ($flags ? ' (' . count($flags) . ' policy flag(s))' : '');
    }

    private static function decideTrip(int $id, array $input, ModuleEngine $e, bool $approve, array $perm): string
    {
        $t = DB::table('trips')->find($id);
        $chain = json_decode((string) $t->approval_chain, true) ?: ['manager'];
        $role = $chain[$t->approval_level] ?? end($chain);
        if (! self::canApprove($role, (int) $t->employee_id, $e->ctx, $perm)) {
            throw new HttpException(403, 'This step waits for the ' . strtolower(self::chainLabel($role)) . '.');
        }
        self::assertNewApprover($t->approvals, $e);
        $history = self::history($t->approvals, ['event' => $approve ? 'approved' : 'rejected', 'step' => $role, 'by' => $e->ctx->user->name, 'byId' => (int) $e->ctx->user->id,
            'at' => now()->toDateTimeString(), 'note' => $input['note'] ?? null]);
        if (! $approve) {
            DB::table('trips')->where('id', $id)->update(['status' => 'rejected', 'rejection_reason' => $input['note'], 'approvals' => $history, 'updated_at' => now()]);

            return 'Trip rejected';
        }
        $level = (int) $t->approval_level + 1;
        if ($level < count($chain)) {
            DB::table('trips')->where('id', $id)->update(['approval_level' => $level, 'approvals' => $history, 'updated_at' => now()]);

            return 'Approved — next: ' . strtolower(self::chainLabel($chain[$level]));
        }
        DB::table('trips')->where('id', $id)->update(['status' => 'approved', 'approval_level' => $level, 'approvals' => $history,
            'approved_by' => $e->ctx->user->id, 'approved_at' => now(), 'advance_status' => (float) $t->advance_amount > 0 ? 'approved' : $t->advance_status,
            'updated_at' => now()]);

        return 'Trip approved' . ((float) $t->advance_amount > 0 ? ' — advance ready to be paid' : '');
    }

    // ================================================================== claims

    private static function claimsDef(): array
    {
        $perm = ['approve-trip-expenses'];

        return [
            'title' => 'Expense Claims', 'table' => 'expense_claims', 'selfService' => true, 'self' => null,
            'scope' => self::scope('expense_claims'),
            'formConfig' => ['labels' => ['title' => 'Title', 'trip' => 'Trip'], 'locked' => ['title']],
            'fields' => [
                'title' => F::col('title'),
                'employee' => F::user('employee_id'),
                'trip' => F::ref('trips', 'trip_id', "r.purpose || ' — ' || r.destination || ' (' || to_char(r.start_date, 'DD Mon') || ')'", false),
                'lines' => F::expr('(select count(*) from trip_expenses x where x.claim_id = t.id)', 'int'),
                'claimed' => F::expr('(select coalesce(sum(x.amount_inr), 0) from trip_expenses x where x.claim_id = t.id)', 'number'),
                'approved' => F::expr('t.approved_total', 'number'),
                'advanceAdjusted' => F::expr('t.advance_adjusted', 'number'),
                'netPayable' => F::expr('t.net_payable', 'number'),
                'approvalStep' => F::expr("case when t.status in ('submitted','verification') then initcap(t.approval_chain::json->>t.approval_level) end"),
                'flags' => F::expr("(select count(*) from trip_expenses x where x.claim_id = t.id and coalesce(json_array_length(x.policy_flags::json), 0) > 0)", 'int'),
                'reimbursement' => F::expr("nullif(concat_ws(' · ', initcap(t.reimbursement_mode), t.reimbursement_reference, to_char(t.reimbursed_at, 'DD Mon YYYY')), '')"),
                'rejectionReason' => F::expr('t.rejection_reason'),
            ],
            'status' => F::statusCol('status', ['draft', 'submitted', 'verification', 'approved', 'reimbursed', 'rejected', 'cancelled']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('expense_claims')->find($id) : null;
                if ($cur) {
                    self::assertOwnForEmployee($e, (int) $cur->employee_id);
                    if (! in_array($cur->status, ['draft', 'rejected'], true)) {
                        throw ValidationException::withMessages(['_' => 'A submitted claim cannot be changed.']);
                    }
                }
                $emp = $e->ctx->isEmployee() ? (int) $e->ctx->user->id : (int) ($row['employee_id'] ?? $cur->employee_id ?? 0);
                if (! $emp) {
                    throw ValidationException::withMessages(['employee' => 'Pick the employee.']);
                }
                $row['employee_id'] = $emp;
                $trip = $row['trip_id'] ?? $cur->trip_id ?? null;
                if ($trip) {
                    $t = DB::table('trips')->find($trip);
                    if ((int) $t->employee_id !== $emp) {
                        throw ValidationException::withMessages(['trip' => 'That trip belongs to someone else.']);
                    }
                    if (! in_array($t->status, ['approved', 'booked', 'ongoing', 'completed', 'planned'], true)) {
                        throw ValidationException::withMessages(['trip' => 'Claims can be raised only for an approved trip.']);
                    }
                    if (DB::table('expense_claims')->where('trip_id', $trip)->whereNotIn('status', ['rejected', 'cancelled'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                        throw ValidationException::withMessages(['trip' => 'This trip already has a claim.']);
                    }
                }
                if (empty($row['title'] ?? $cur->title ?? null)) {
                    $row['title'] = $trip ? 'Trip claim — ' . DB::table('trips')->where('id', $trip)->value('destination') : 'Expense claim ' . now()->format('M Y');
                }
                if ($creating) {
                    $row['status'] = 'draft';
                    $row['company_id'] = $e->ctx->companyId;
                } elseif ($cur && $cur->status === 'rejected') {
                    $row['status'] = 'draft';
                }

                return $row;
            },
            'delete' => function (int $id, ModuleEngine $e) {
                $c = DB::table('expense_claims')->find($id);
                self::assertOwnForEmployee($e, (int) $c->employee_id);
                if (! in_array($c->status, ['draft', 'rejected', 'cancelled'], true)) {
                    throw ValidationException::withMessages(['_' => 'Only a draft claim can be deleted.']);
                }
                DB::table('expense_claims')->where('id', $id)->delete();
            },
            'rowActions' => [
                'submit' => ['label' => 'Submit claim', 'icon' => 'send', 'tone' => 'primary', 'ability' => 'read',
                    'visible' => fn (array $r) => in_array($r['status'], ['Draft', 'Rejected'], true),
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::submitClaim($id, $e)],
                'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'ability' => 'read',
                    'fields' => [F::field('note', 'Comments', 'textarea')], 'visible' => fn (array $r) => in_array($r['status'], ['Submitted', 'Verification'], true),
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::decideClaim($id, $input, $e, true, $perm)],
                'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'ability' => 'read',
                    'fields' => [F::field('note', 'Reason', 'textarea', ['required' => true])], 'visible' => fn (array $r) => in_array($r['status'], ['Submitted', 'Verification'], true),
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::decideClaim($id, $input, $e, false, $perm)],
                'reimburse' => ['label' => 'Reimburse', 'icon' => 'wallet', 'tone' => 'primary', 'admin' => true, 'permission' => ['approve-trip-expenses', 'manage-trip-expenses'],
                    'fields' => [F::field('mode', 'Pay through', 'select', ['options' => ['Payroll', 'Bank'], 'required' => true]), F::field('reference', 'Bank / UTR reference', 'text')],
                    'visible' => fn (array $r) => $r['status'] === 'Approved',
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::reimburse($id, $input, $e)],
                'cancel' => ['label' => 'Withdraw', 'icon' => 'x', 'ability' => 'read',
                    'visible' => fn (array $r) => in_array($r['status'], ['Draft', 'Submitted'], true),
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $c = DB::table('expense_claims')->find($id);
                        if ((int) $c->employee_id !== (int) $e->ctx->user->id) {
                            throw new HttpException(403, 'Only the employee can withdraw the claim.');
                        }
                        if ($c->status === 'submitted' && (int) $c->approval_level > 0) {
                            throw ValidationException::withMessages(['_' => 'The claim is already partly approved.']);
                        }
                        DB::table('expense_claims')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);

                        return 'Claim withdrawn';
                    }],
            ],
        ];
    }

    private static function submitClaim(int $id, ModuleEngine $e): string
    {
        $c = DB::table('expense_claims')->find($id);
        if ((int) $c->employee_id !== (int) $e->ctx->user->id && ! $e->ctx->isTenantAdmin()) {
            throw new HttpException(403, 'Only the employee or HR can submit the claim.');
        }
        $lines = DB::table('trip_expenses as x')->leftJoin('expense_categories as c', 'c.id', '=', 'x.category_id')->where('x.claim_id', $id)
            ->get(['x.*', 'c.name as cat', 'c.requires_receipt', 'c.receipt_above']);
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['_' => 'Add at least one expense to the claim.']);
        }
        $missing = $lines->filter(fn ($l) => $l->requires_receipt && (float) $l->amount_inr > (float) $l->receipt_above && ! $l->receipt);
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['_' => 'Attach receipts for: ' . $missing->map(fn ($l) => $l->cat . ' ₹' . number_format((float) $l->amount_inr) . ' on ' . date('d M', strtotime($l->expense_date)))->implode(', ')]);
        }
        $total = round((float) $lines->sum('amount_inr'), 2);
        DB::table('trip_expenses')->where('claim_id', $id)->update(['status' => 'pending', 'approved_amount' => null]);
        DB::table('expense_claims')->where('id', $id)->update(['status' => 'submitted', 'approval_chain' => json_encode(['manager', 'finance']), 'approval_level' => 0,
            'submitted_at' => now(), 'claimed_total' => $total, 'rejection_reason' => null,
            'approvals' => self::history($c->approvals, ['event' => 'submitted', 'by' => $e->ctx->user->name, 'at' => now()->toDateTimeString()]), 'updated_at' => now()]);

        return 'Claim of ₹' . number_format($total, 2) . ' submitted for approval';
    }

    private static function decideClaim(int $id, array $input, ModuleEngine $e, bool $approve, array $perm): string
    {
        $c = DB::table('expense_claims')->find($id);
        $chain = json_decode((string) $c->approval_chain, true) ?: ['manager', 'finance'];
        $role = $chain[$c->approval_level] ?? 'finance';
        if (! self::canApprove($role, (int) $c->employee_id, $e->ctx, $perm)) {
            throw new HttpException(403, 'This step waits for ' . ($role === 'finance' ? 'finance verification' : 'the ' . strtolower(self::chainLabel($role))) . '.');
        }
        self::assertNewApprover($c->approvals, $e);
        $history = self::history($c->approvals, ['event' => $approve ? ($role === 'finance' ? 'verified' : 'approved') : 'rejected', 'step' => $role,
            'by' => $e->ctx->user->name, 'byId' => (int) $e->ctx->user->id, 'at' => now()->toDateTimeString(), 'note' => $input['note'] ?? null]);
        if (! $approve) {
            DB::table('trip_expenses')->where('claim_id', $id)->update(['status' => 'rejected']);
            DB::table('expense_claims')->where('id', $id)->update(['status' => 'rejected', 'rejection_reason' => $input['note'], 'approvals' => $history, 'updated_at' => now()]);

            return 'Claim rejected';
        }
        // lines not adjusted by an approver are approved in full
        DB::table('trip_expenses')->where('claim_id', $id)->whereNull('approved_amount')->update(['approved_amount' => DB::raw('amount_inr')]);
        $level = (int) $c->approval_level + 1;
        if ($level < count($chain)) {
            DB::table('expense_claims')->where('id', $id)->update(['status' => 'verification', 'approval_level' => $level, 'approvals' => $history, 'updated_at' => now()]);

            return 'Approved — waiting for finance verification';
        }
        DB::table('trip_expenses')->where('claim_id', $id)->update(['status' => DB::raw("case when approved_amount > 0 then 'approved' else 'rejected' end")]);
        $approved = round((float) DB::table('trip_expenses')->where('claim_id', $id)->sum('approved_amount'), 2);
        $advance = 0.0;
        if ($c->trip_id) {
            $t = DB::table('trips')->find($c->trip_id);
            $advance = $t && $t->advance_status === 'paid' ? (float) $t->advance_amount : 0.0;
        }
        DB::table('expense_claims')->where('id', $id)->update(['status' => 'approved', 'approval_level' => $level, 'approvals' => $history,
            'approved_total' => $approved, 'advance_adjusted' => $advance, 'net_payable' => round($approved - $advance, 2), 'updated_at' => now()]);
        $partial = $approved < (float) $c->claimed_total;

        return 'Claim verified: ₹' . number_format($approved, 2) . ($partial ? ' of ₹' . number_format((float) $c->claimed_total, 2) . ' (partly approved)' : '')
            . ($advance > 0 ? ', less advance ₹' . number_format($advance, 2) : '');
    }

    private static function reimburse(int $id, array $input, ModuleEngine $e): string
    {
        $c = DB::table('expense_claims')->find($id);
        if ((int) $c->employee_id === (int) $e->ctx->user->id) {
            throw ValidationException::withMessages(['_' => 'You cannot reimburse your own claim.']);
        }
        $mode = strtolower((string) $input['mode']);
        if ($mode === 'bank' && trim((string) ($input['reference'] ?? '')) === '') {
            throw ValidationException::withMessages(['reference' => 'Enter the bank / UTR reference.']);
        }
        $net = (float) $c->net_payable;
        $adjustment = null;
        $message = '';
        DB::transaction(function () use ($c, $id, $mode, $input, $e, $net, &$adjustment, &$message) {
            if ($mode === 'payroll') {
                $taxable = (float) DB::table('trip_expenses as x')->join('expense_categories as cat', 'cat.id', '=', 'x.category_id')
                    ->where('x.claim_id', $id)->where('cat.taxable', true)->sum('x.approved_amount');
                $taxable = min(max(0.0, $net), $taxable);
                $exempt = round($net - $taxable, 2);
                $note = 'Expense claim #' . $id . ' ' . $c->title;
                if ($net < 0) {
                    $adjustment = self::payrollAdjustment($e->ctx, (int) $c->employee_id, 'recovery', abs($net), false, 'Unspent travel advance — ' . $note);
                    $message = 'Advance exceeded the claim: ₹' . number_format(abs($net), 2) . ' will be recovered in payroll';
                } else {
                    if ($exempt > 0) {
                        $adjustment = self::payrollAdjustment($e->ctx, (int) $c->employee_id, 'reimbursement', $exempt, false, $note);
                    }
                    if ($taxable > 0) {
                        $id2 = self::payrollAdjustment($e->ctx, (int) $c->employee_id, 'other_earning', $taxable, true, 'Taxable part — ' . $note);
                        $adjustment ??= $id2;
                    }
                    $message = '₹' . number_format($net, 2) . ' added to payroll for ' . self::nextOpenPeriod($e->ctx);
                }
            } else {
                $message = $net < 0 ? 'Recovery of ₹' . number_format(abs($net), 2) . ' recorded' : 'Paid ₹' . number_format($net, 2) . ' by bank';
            }
            DB::table('expense_claims')->where('id', $id)->update(['status' => 'reimbursed', 'reimbursement_mode' => $mode, 'payroll_adjustment_id' => $adjustment,
                'reimbursement_reference' => $mode === 'bank' ? mb_substr((string) $input['reference'], 0, 60) : 'Payroll ' . self::nextOpenPeriod($e->ctx),
                'reimbursed_at' => now(), 'updated_at' => now()]);
            if ($c->trip_id) {
                DB::table('trips')->where('id', $c->trip_id)->update(['status' => 'settled', 'settled_at' => now(), 'settlement_amount' => $net,
                    'total_expenses' => $c->approved_total, 'reimbursement_status' => 'paid', 'advance_status' => DB::raw("case when advance_status = 'paid' then 'reconciled' else advance_status end"),
                    'updated_at' => now()]);
            }
        });

        return $message . ($c->trip_id ? ' — trip settled' : '');
    }

    // ================================================================== claim lines

    private static function linesDef(array $def): array
    {
        $legacyDerive = $def['derive'];
        $def['parent'] = 'claim_id';
        $def['scope'] = function ($q, ModuleEngine $e) {
            if ($e->ctx->companyId) {
                self::seed((int) $e->ctx->companyId);
            }
            $e->applyTenantScope($q, 'trip_expenses', 't');
            if ($e->ctx->isEmployee()) {
                $me = (int) $e->ctx->user->id;
                $team = fn ($s) => $s->from('employees')->select('user_id')->where(fn ($w) => $w->where('user_id', $me)->orWhere('reporting_manager_id', $me));
                $q->where(fn ($w) => $w->whereExists(fn ($x) => $x->from('expense_claims as ec')->whereColumn('ec.id', 't.claim_id')->whereIn('ec.employee_id', $team))
                    ->orWhereExists(fn ($x) => $x->from('trips as tr')->whereColumn('tr.id', 't.trip_id')->whereNull('t.claim_id')->where('tr.employee_id', $me)));
            }
        };
        $def['fields'] = [
            'employee' => F::expr('(select u.name from users u where u.id = coalesce((select ec.employee_id from expense_claims ec where ec.id = t.claim_id), (select tr.employee_id from trips tr where tr.id = t.trip_id)))'),
            'claim' => F::ref('expense_claims', 'claim_id', 'r.title', false),
            'trip' => F::ref('trips', 'trip_id', "r.purpose || ' — ' || r.destination", false),
            'category' => F::col('expense_type'),
            'expenseCategory' => F::ref('expense_categories', 'category_id', 'r.name', false),
            'date' => F::date('expense_date'),
            'merchant' => F::col('merchant'),
            'quantity' => F::num('quantity'),
            'currency' => F::col('currency'),
            'exchangeRate' => F::num('exchange_rate'),
            'amount' => F::num('amount'),
            'amountInr' => F::expr('coalesce(t.amount_inr, t.amount)', 'number'),
            'approvedAmount' => F::expr('t.approved_amount', 'number'),
            'description' => F::col('description'),
            'receipt' => F::expr('t.receipt_name'),
            'flags' => F::expr("(select string_agg(f, '; ') from json_array_elements_text(coalesce(t.policy_flags::json, '[]'::json)) f)"),
            'reviewNote' => F::expr('t.review_note'),
        ];
        $def['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($legacyDerive) {
            $cur = $id ? DB::table('trip_expenses')->find($id) : null;
            $claimId = $row['claim_id'] ?? $cur->claim_id ?? null;
            if (! $claimId) {
                return $legacyDerive($row, $input, $creating, $e, $id);   // older trip expenses keep working
            }
            $claim = DB::table('expense_claims')->find($claimId);
            self::assertOwnForEmployee($e, (int) $claim->employee_id);
            if (! in_array($claim->status, ['draft', 'rejected'], true)) {
                throw ValidationException::withMessages(['_' => 'The claim is already submitted. Approvers adjust amounts with "Adjust amount".']);
            }
            $catId = $row['category_id'] ?? $cur->category_id ?? null;
            $cat = $catId ? DB::table('expense_categories')->find($catId) : null;
            if (! $cat || $cat->status !== 'active') {
                throw ValidationException::withMessages(['expenseCategory' => 'Pick an expense category.']);
            }
            $date = $row['expense_date'] ?? $cur->expense_date ?? null;
            if (! $date) {
                throw ValidationException::withMessages(['date' => 'Pick the expense date.']);
            }
            if ($date > now()->toDateString()) {
                throw ValidationException::withMessages(['date' => 'The expense date cannot be in the future.']);
            }
            $trip = $claim->trip_id ? DB::table('trips')->find($claim->trip_id) : null;
            $policy = $trip && $trip->policy_id ? DB::table('travel_policies')->find($trip->policy_id) : null;
            $flags = [];
            $quantity = isset($row['quantity']) ? (float) $row['quantity'] : (float) ($cur->quantity ?? 0);
            $currency = strtoupper(trim((string) ($row['currency'] ?? $cur->currency ?? 'INR'))) ?: 'INR';
            if (! preg_match('/^[A-Z]{3}$/', $currency)) {
                throw ValidationException::withMessages(['currency' => 'Use a 3-letter currency code (INR, USD, EUR…).']);
            }
            if ($cat->kind === 'mileage' || $cat->kind === 'per_diem') {
                if ($quantity <= 0) {
                    throw ValidationException::withMessages(['quantity' => $cat->kind === 'mileage' ? 'Enter the distance in km.' : 'Enter the number of days.']);
                }
                $rate = (float) $cat->rate;
                if ($cat->kind === 'per_diem') {
                    $intl = $trip && $trip->trip_type === 'international';
                    $rate = (float) ($intl ? ($policy->per_diem_international ?? $cat->rate_international ?? $cat->rate) : ($policy->per_diem_domestic ?? $cat->rate));
                    if ($trip) {
                        $tripDays = (int) floor((strtotime($trip->end_date) - strtotime($trip->start_date)) / 86400) + 1;
                        if ($quantity > $tripDays) {
                            throw ValidationException::withMessages(['quantity' => "The trip lasted {$tripDays} day(s)."]);
                        }
                    }
                }
                $row['rate'] = $rate;
                $row['quantity'] = $quantity;
                $row['amount'] = round($quantity * $rate, 2);
                $currency = 'INR';
            }
            $amount = (float) ($row['amount'] ?? $cur->amount ?? 0);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Enter the amount.']);
            }
            $sameCurrency = $cur && strtoupper((string) $cur->currency) === $currency;
            $fx = $currency === 'INR' ? 1.0 : (float) ($row['exchange_rate'] ?? ($sameCurrency ? $cur->exchange_rate : 0));
            if ($currency !== 'INR' && $fx <= 0) {
                throw ValidationException::withMessages(['exchangeRate' => "Enter the exchange rate: ₹ for 1 {$currency}."]);
            }
            $inr = round($amount * $fx, 2);
            $row['currency'] = $currency;
            $row['exchange_rate'] = $fx;
            $row['amount_inr'] = $inr;
            $row['expense_type'] = $cat->name;
            $row['trip_id'] = $claim->trip_id;
            // limits
            $violations = [];
            if ($cat->limit_amount && $inr > (float) $cat->limit_amount) {
                $violations[] = "{$cat->name} limit is ₹" . number_format((float) $cat->limit_amount) . ' per expense';
            }
            if ($cat->period_limit && $cat->limit_period !== 'none') {
                [$from, $to] = match ($cat->limit_period) {
                    'day' => [$date, $date],
                    'month' => [date('Y-m-01', strtotime($date)), date('Y-m-t', strtotime($date))],
                    default => [Statutory::fyMonths(Statutory::fy($date))[0] . '-01', date('Y-m-t', strtotime(end(Statutory::fyMonths(Statutory::fy($date))) . '-01'))],
                };
                $used = (float) DB::table('trip_expenses as x')->join('expense_claims as ec', 'ec.id', '=', 'x.claim_id')
                    ->where('ec.employee_id', $claim->employee_id)->where('x.category_id', $cat->id)->whereBetween('x.expense_date', [$from, $to])
                    ->whereNotIn('ec.status', ['rejected', 'cancelled'])->when($id, fn ($q) => $q->where('x.id', '!=', $id))->sum('x.amount_inr');
                if ($used + $inr > (float) $cat->period_limit) {
                    $violations[] = "{$cat->name} limit is ₹" . number_format((float) $cat->period_limit) . " per {$cat->limit_period} (₹" . number_format($used) . ' already claimed)';
                }
            }
            if ($policy && $policy->hotel_limit && strtoupper((string) $cat->code) === 'HOTEL' && $inr > (float) $policy->hotel_limit * max(1, $quantity)) {
                $violations[] = 'Hotel limit is ₹' . number_format((float) $policy->hotel_limit) . ' per night';
            }
            if ($violations && $cat->limit_action === 'block') {
                throw ValidationException::withMessages(['amount' => implode('; ', $violations)]);
            }
            $flags = array_merge($flags, $violations);
            if ($trip && ($date < substr((string) $trip->start_date, 0, 10) || $date > substr((string) $trip->end_date, 0, 10))) {
                $flags[] = 'Outside the trip dates';
            }
            if ($date < now()->subDays(90)->toDateString()) {
                $flags[] = 'Older than 90 days';
            }
            $dup = DB::table('trip_expenses as x')->join('expense_claims as ec', 'ec.id', '=', 'x.claim_id')->where('ec.employee_id', $claim->employee_id)
                ->where('x.category_id', $cat->id)->where('x.expense_date', $date)->where('x.amount_inr', $inr)->whereNotIn('ec.status', ['rejected', 'cancelled'])
                ->when($id, fn ($q) => $q->where('x.id', '!=', $id))->value('ec.id');
            if ($dup) {
                $flags[] = "Possible duplicate (same category, date and amount in claim #{$dup})";
            }
            if ($cur && $cur->receipt_hash && in_array('Duplicate receipt', json_decode((string) $cur->policy_flags, true) ?: [], true)) {
                $flags[] = 'Duplicate receipt';
            }
            $row['policy_flags'] = json_encode(array_values(array_unique($flags)));
            $row['is_reimbursable'] = true;
            if ($creating) {
                $row['status'] = 'pending';
                $row['company_id'] = $e->ctx->companyId;
            }

            return $row;
        };
        $def['delete'] = function (int $id, ModuleEngine $e) {
            $line = DB::table('trip_expenses')->find($id);
            if ($line->claim_id) {
                $claim = DB::table('expense_claims')->find($line->claim_id);
                self::assertOwnForEmployee($e, (int) $claim->employee_id);
                if (! in_array($claim->status, ['draft', 'rejected'], true)) {
                    throw ValidationException::withMessages(['_' => 'Expenses of a submitted claim cannot be deleted.']);
                }
            }
            DB::table('trip_expenses')->where('id', $id)->delete();
        };
        $def['rowActions'] = [
            'adjust' => ['label' => 'Adjust amount', 'icon' => 'edit', 'ability' => 'read',
                'fields' => [F::field('approvedAmount', 'Approved amount (₹)', 'money', ['required' => true]), F::field('note', 'Reason', 'textarea', ['required' => true])],
                'visible' => fn (array $r) => $r['status'] === 'Pending' && in_array(DB::table('expense_claims')
                    ->where('id', DB::table('trip_expenses')->where('id', $r['id'])->value('claim_id'))->value('status'), ['submitted', 'verification'], true),
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $line = DB::table('trip_expenses')->find($id);
                    $claim = DB::table('expense_claims')->find($line->claim_id);
                    if (! $claim || ! in_array($claim->status, ['submitted', 'verification'], true)) {
                        throw ValidationException::withMessages(['_' => 'Amounts can be adjusted while the claim is being approved.']);
                    }
                    $chain = json_decode((string) $claim->approval_chain, true) ?: ['manager', 'finance'];
                    if (! self::canApprove($chain[$claim->approval_level] ?? 'finance', (int) $claim->employee_id, $e->ctx, ['approve-trip-expenses'])) {
                        throw new HttpException(403, 'Only the current approver can adjust amounts.');
                    }
                    $amount = (float) str_replace([',', '₹', ' '], '', (string) $input['approvedAmount']);
                    if ($amount < 0 || $amount > (float) $line->amount_inr) {
                        throw ValidationException::withMessages(['approvedAmount' => 'Approve between ₹0 and the claimed ₹' . number_format((float) $line->amount_inr, 2) . '.']);
                    }
                    DB::table('trip_expenses')->where('id', $id)->update(['approved_amount' => $amount, 'review_note' => $input['note'], 'updated_at' => now()]);

                    return 'Approved amount set to ₹' . number_format($amount, 2);
                }],
        ];
        $def['statusLocked'] = true;

        return $def;
    }
}
