<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Leave policy engine (on top of LeaveRules).
 *
 *   policyFor()     the leave policy that applies to an employee for a leave type: most specific match on
 *                   employment type, gender, branch and department, effective from a date
 *   applyPolicy()   probation restriction, minimum notice, sandwich rule (weekends / holidays between leave
 *                   days count), max days per application — after LeaveRules' own checks
 *   negativeLimit() how far below zero a balance may go (used by LeaveRules)
 *   accrue()        monthly / quarterly / yearly credits (idempotent through the ledger), prorated for joiners
 *   yearEnd()       carry forward up to the limit into the next year, lapse the rest
 *   comp off        credit with an expiry; lapse() removes what was not used in time
 *   ledger          every credit and debit (leave_ledger) = leave debit / credit history
 */
class LeaveEngine
{
    public static function ready(): bool
    {
        return SchemaCache::hasTable('leave_ledger') && SchemaCache::hasColumn('leave_policies', 'sandwich');
    }

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $defs['leavePolicies']['fields'] += [
            'leaveType' => F::ref('leave_types', 'leave_type_id', 'r.name', false),
            'accrual' => F::col('accrual_type', null, ['values' => ['monthly', 'quarterly', 'yearly', 'none']]),
            'accrualRate' => F::ranged('accrual_rate', 0, 365),
            'carryForwardLimit' => F::ranged('carry_forward_limit', 0, 365),
            'carryForwardExpiryMonths' => F::ranged('carry_forward_expiry_months', 0, 36, true),
            'maxPerApplication' => F::ranged('max_days_per_application', 0, 365),
            'sandwich' => F::bool('sandwich'),
            'negativeLimit' => F::ranged('negative_limit', 0, 60),
            'encashable' => F::bool('encashable'),
            'maxEncashDays' => F::ranged('max_encash_days', 0, 365),
            'probationAllowed' => F::bool('probation_allowed'),
            'noticeDays' => F::ranged('notice_days', 0, 90, true),
            'employmentType' => F::col('employment_type'),
            'gender' => F::col('gender', null, ['values' => ['male', 'female']]),
            'branch' => F::ref('branches', 'branch_id', 'r.name', false),
            'department' => F::ref('departments', 'department_id', 'r.name', false),
            'effectiveFrom' => F::date('effective_from'),
            'prorate' => F::bool('prorate'),
        ];
        $base = $defs['leave']['derive'] ?? null;
        $defs['leave']['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($base) {
            $row = $base ? $base($row, $input, $creating, $e, $id) : $row;

            return self::applyPolicy($row, $creating, $e, $id);
        };
        $defs['leaveLedger'] = [
            'title' => 'Leave Ledger', 'table' => 'leave_ledger', 'employee' => 'read', 'self' => 'employee_id',
            'fields' => [
                'employee' => F::user('employee_id'),
                'leaveType' => F::ref('leave_types', 'leave_type_id', 'r.name', false),
                'date' => F::date('entry_date'),
                'days' => F::num('days'),
                'kind' => F::expr("initcap(replace(t.kind, '_', ' '))"),
                'reference' => F::col('reference'),
                'note' => F::col('note'),
            ],
            'status' => F::statusConst('Posted'),
            'create' => fn () => throw ValidationException::withMessages(['_' => 'The ledger is written by the system. Adjust balances on Leave Balances.']),
            'update' => fn () => throw ValidationException::withMessages(['_' => 'Ledger entries cannot be changed.']),
            'delete' => fn () => throw ValidationException::withMessages(['_' => 'Ledger entries cannot be deleted.']),
        ];

        return $defs;
    }

    /** Most specific active policy for the employee and leave type (null when none). */
    public static function policyFor(int $userId, ?int $typeId): ?object
    {
        if (! $typeId || ! self::ready()) {
            return null;
        }
        $emp = DB::table('employees')->where('user_id', $userId)->first();
        $company = Attendance::companyOf($userId);
        $users = DB::table('users')->where('id', $company)->orWhere('created_by', $company)->pluck('id');
        $best = null;
        $bestScore = -1;
        foreach (DB::table('leave_policies')->whereIn('created_by', $users)->where('leave_type_id', $typeId)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', now()->toDateString()))->get() as $p) {
            $score = 0;
            foreach ([['employment_type', strtolower((string) ($emp->employment_type ?? ''))], ['gender', strtolower((string) ($emp->gender ?? ''))],
                ['branch_id', (string) ($emp->branch_id ?? '')], ['department_id', (string) ($emp->department_id ?? '')]] as [$col, $value]) {
                if ($p->{$col} === null || $p->{$col} === '') {
                    continue;
                }
                if (strtolower((string) $p->{$col}) !== $value) {
                    continue 2; // does not apply to this employee
                }
                $score++;
            }
            if ($score > $bestScore || ($score === $bestScore && $best && $p->effective_from > $best->effective_from)) {
                [$best, $bestScore] = [$p, $score];
            }
        }

        return $best;
    }

    public static function negativeLimit(int $userId, ?int $typeId): float
    {
        return (float) (self::policyFor($userId, $typeId)->negative_limit ?? 0);
    }

    public static function applyPolicy(array $row, bool $creating, ModuleEngine $e, ?int $id): array
    {
        $cur = $id ? DB::table('leave_applications')->find($id) : null;
        $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? $e->ctx->user->id);
        $typeId = (int) ($row['leave_type_id'] ?? $cur->leave_type_id ?? 0);
        $policy = self::policyFor($emp, $typeId);
        if (! $policy || ($row['day_type'] ?? 'full') === 'short') {
            return $row;
        }
        $fail = fn (string $key, string $m) => throw ValidationException::withMessages([$key => $m]);
        $status = DB::table('employees')->where('user_id', $emp)->value('confirmation_status');
        if (! $policy->probation_allowed && in_array($status, ['on_probation', 'extended'], true)) {
            $fail('type', 'This leave type is not available during probation.');
        }
        if ($creating && (int) $policy->notice_days > 0 && $e->ctx->isEmployee()
            && $row['start_date'] < now()->addDays((int) $policy->notice_days)->toDateString()) {
            $fail('from', "Apply at least {$policy->notice_days} day(s) in advance for this leave type.");
        }
        if ($policy->sandwich && ($row['day_type'] ?? 'full') === 'full') {
            // weekends and holidays between the first and last leave day are counted as leave
            $calendar = (int) round((strtotime($row['end_date']) - strtotime($row['start_date'])) / 86400) + 1;
            if ($calendar > (float) $row['total_days']) {
                $row['total_days'] = $calendar;
                $balance = DB::table('leave_balances')->where('employee_id', $emp)->where('leave_type_id', $typeId)->where('year', (int) substr($row['start_date'], 0, 4))->first();
                if ($balance) {
                    $pending = (float) DB::table('leave_applications')->where('employee_id', $emp)->where('leave_type_id', $typeId)->where('status', 'pending')
                        ->when($id, fn ($q) => $q->where('id', '!=', $id))->sum('total_days');
                    $available = (float) $balance->remaining_days - $pending + (float) $policy->negative_limit;
                    if ($available < $calendar) {
                        $fail('type', "Sandwich rule: the weekends / holidays in between count, so this leave needs {$calendar} day(s); {$available} available.");
                    }
                }
            }
        }
        if ($policy->max_days_per_application && (float) $row['total_days'] > (float) $policy->max_days_per_application) {
            $fail('to', "At most {$policy->max_days_per_application} day(s) per application for this leave type.");
        }

        return $row;
    }

    // ================================================================== ledger & balances

    private static function balance(int $userId, int $typeId, int $year, ?int $policyId = null): object
    {
        $b = DB::table('leave_balances')->where('employee_id', $userId)->where('leave_type_id', $typeId)->where('year', $year)->first();
        if ($b) {
            return $b;
        }
        $id = DB::table('leave_balances')->insertGetId(['employee_id' => $userId, 'leave_type_id' => $typeId, 'leave_policy_id' => $policyId, 'year' => $year,
            'allocated_days' => 0, 'used_days' => 0, 'remaining_days' => 0, 'carried_forward' => 0, 'manual_adjustment' => 0,
            'created_by' => Attendance::companyOf($userId), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('leave_balances')->find($id);
    }

    /** Append a ledger line once (kind + reference are unique per employee and type). */
    private static function ledger(int $userId, int $typeId, string $date, float $days, string $kind, string $ref, ?string $note = null, ?int $by = null): bool
    {
        return DB::table('leave_ledger')->insertOrIgnore(['company_id' => Attendance::companyOf($userId), 'employee_id' => $userId, 'leave_type_id' => $typeId,
            'entry_date' => $date, 'days' => $days, 'kind' => $kind, 'reference' => $ref, 'note' => $note ? mb_substr($note, 0, 255) : null,
            'created_by' => $by, 'created_at' => now()]) > 0;
    }

    /** Ledger debit when a leave is approved (the balance itself is updated by the leave model). */
    public static function recordLeave(int $leaveId, ApiContext $ctx): void
    {
        if (! self::ready()) {
            return;
        }
        $l = DB::table('leave_applications')->find($leaveId);
        if ($l && $l->status === 'approved' && (float) $l->total_days > 0 && $l->leave_type_id) {
            self::ledger((int) $l->employee_id, (int) $l->leave_type_id, substr((string) $l->start_date, 0, 10), -(float) $l->total_days, 'leave', "la-{$leaveId}",
                substr((string) $l->start_date, 0, 10) . ' to ' . substr((string) $l->end_date, 0, 10), (int) $ctx->user->id);
        }
    }

    /** Accrual run for a date (safe to repeat: each period is credited once). Returns credits made. */
    public static function accrue(?string $date = null): int
    {
        $date ??= now()->toDateString();
        $ts = strtotime($date);
        $credits = 0;
        foreach (DB::table('leave_policies')->where('status', 'active')->whereIn('accrual_type', ['monthly', 'quarterly', 'yearly', 'annual'])
            ->where('accrual_rate', '>', 0)->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $date))->get() as $p) {
            [$ref, $periodStart, $periodMonths] = match ($p->accrual_type) {
                'monthly' => [date('Y-m', $ts), date('Y-m-01', $ts), 1],
                'quarterly' => [date('Y', $ts) . '-Q' . (int) ceil(date('n', $ts) / 3), date('Y', $ts) . '-' . str_pad((string) ((int) (ceil(date('n', $ts) / 3) - 1) * 3 + 1), 2, '0', STR_PAD_LEFT) . '-01', 3],
                default => [date('Y', $ts), date('Y-01-01', $ts), 12],
            };
            $company = Attendance::companyOf((int) $p->created_by);
            $users = DB::table('users')->where('id', $company)->orWhere('created_by', $company)->pluck('id');
            $employees = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.created_by', $users)->where('u.status', 'active')
                ->where(fn ($q) => $q->whereNull('e.date_of_joining')->orWhere('e.date_of_joining', '<=', $date))->get(['e.user_id', 'e.date_of_joining']);
            foreach ($employees as $emp) {
                $uid = (int) $emp->user_id;
                if ((int) (self::policyFor($uid, (int) $p->leave_type_id)->id ?? 0) !== (int) $p->id) {
                    continue; // another (more specific) policy applies to this person
                }
                $days = (float) $p->accrual_rate;
                if ($emp->date_of_joining && $emp->date_of_joining > $periodStart) {
                    if (! $p->prorate) {
                        continue;
                    }
                    // prorate by the share of the period still ahead on the joining date
                    $periodEnd = strtotime("{$periodStart} +{$periodMonths} months") - 86400;
                    $share = max(0, ($periodEnd - strtotime($emp->date_of_joining) + 86400) / ($periodEnd - strtotime($periodStart) + 86400));
                    $days = round($days * $share * 2) / 2; // nearest half day
                }
                if ($days <= 0) {
                    continue;
                }
                DB::transaction(function () use ($uid, $p, $date, $days, $ref, &$credits) {
                    if (self::ledger($uid, (int) $p->leave_type_id, $date, $days, 'accrual', $ref, "Accrual {$ref}")) {
                        $b = self::balance($uid, (int) $p->leave_type_id, (int) substr($date, 0, 4), (int) $p->id);
                        DB::table('leave_balances')->where('id', $b->id)->update(['allocated_days' => (float) $b->allocated_days + $days,
                            'remaining_days' => (float) $b->remaining_days + $days, 'updated_at' => now()]);
                        $credits++;
                    }
                });
            }
        }

        return $credits;
    }

    /** Year-end: carry forward up to each policy's limit into the next year; lapse the rest. Returns [carried, lapsed]. */
    public static function yearEnd(int $year): array
    {
        $carried = $lapsed = 0;
        foreach (DB::table('leave_balances')->where('year', $year)->where('remaining_days', '>', 0)->get() as $b) {
            $policy = self::policyFor((int) $b->employee_id, (int) $b->leave_type_id);
            $limit = (float) ($policy->carry_forward_limit ?? 0);
            $carry = min((float) $b->remaining_days, $limit);
            $lapse = round((float) $b->remaining_days - $carry, 2);
            DB::transaction(function () use ($b, $year, $carry, $lapse, &$carried, &$lapsed) {
                if ($carry > 0 && self::ledger((int) $b->employee_id, (int) $b->leave_type_id, ($year + 1) . '-01-01', $carry, 'carry_forward', "cf-{$year}", "Carried forward from {$year}")) {
                    $next = self::balance((int) $b->employee_id, (int) $b->leave_type_id, $year + 1, $b->leave_policy_id ? (int) $b->leave_policy_id : null);
                    DB::table('leave_balances')->where('id', $next->id)->update(['carried_forward' => (float) $next->carried_forward + $carry,
                        'remaining_days' => (float) $next->remaining_days + $carry, 'updated_at' => now()]);
                    $carried++;
                }
                if ($lapse > 0 && self::ledger((int) $b->employee_id, (int) $b->leave_type_id, "{$year}-12-31", -$lapse, 'lapse', "lapse-{$year}", "Lapsed at the end of {$year}")) {
                    $lapsed++;
                }
            });
        }

        return [$carried, $lapsed];
    }

    /** The company's "Compensatory Off" leave type (created on first use). */
    public static function compOffType(int $companyId): int
    {
        $users = DB::table('users')->where('id', $companyId)->orWhere('created_by', $companyId)->pluck('id');
        $id = DB::table('leave_types')->whereIn('created_by', $users)->whereRaw("lower(name) in ('compensatory off', 'comp off')")->value('id');

        return (int) ($id ?? DB::table('leave_types')->insertGetId(['name' => 'Compensatory Off', 'description' => 'Earned by working on a weekly off or holiday',
            'max_days_per_year' => 0, 'is_paid' => true, 'color' => '#8b5cf6', 'status' => 'active', 'created_by' => $companyId, 'created_at' => now(), 'updated_at' => now()]));
    }

    /** Credit an approved comp off; returns its expiry date. */
    public static function creditCompOff(int $requestId, ApiContext $ctx): string
    {
        $r = DB::table('comp_off_requests')->find($requestId);
        $type = self::compOffType((int) $ctx->companyId);
        $expires = date('Y-m-d', strtotime($r->worked_date . ' +' . Attendance::COMP_OFF_EXPIRY_DAYS . ' days'));
        if (self::ledger((int) $r->employee_id, $type, now()->toDateString(), (float) $r->days, 'comp_off', "co-{$requestId}", "Worked on {$r->worked_date}, valid until {$expires}", (int) $ctx->user->id)) {
            $b = self::balance((int) $r->employee_id, $type, (int) now()->format('Y'));
            DB::table('leave_balances')->where('id', $b->id)->update(['allocated_days' => (float) $b->allocated_days + (float) $r->days,
                'remaining_days' => (float) $b->remaining_days + (float) $r->days, 'updated_at' => now()]);
        }
        DB::table('comp_off_requests')->where('id', $requestId)->update(['expires_on' => $expires]);

        return $expires;
    }

    /** Lapse comp offs past their expiry (what is still left in the comp-off balance, up to the credit). */
    public static function lapseCompOffs(): int
    {
        $n = 0;
        foreach (DB::table('comp_off_requests')->where('status', 'approved')->where('expires_on', '<', now()->toDateString())->get() as $r) {
            $type = self::compOffType(Attendance::companyOf((int) $r->employee_id));
            $b = DB::table('leave_balances')->where('employee_id', $r->employee_id)->where('leave_type_id', $type)->where('year', (int) substr($r->expires_on, 0, 4))->first()
                ?? DB::table('leave_balances')->where('employee_id', $r->employee_id)->where('leave_type_id', $type)->orderByDesc('year')->first();
            $take = $b ? min((float) $r->days, max(0, (float) $b->remaining_days)) : 0;
            DB::transaction(function () use ($r, $type, $b, $take, &$n) {
                if ($take > 0 && self::ledger((int) $r->employee_id, $type, now()->toDateString(), -$take, 'comp_off_lapse', "col-{$r->id}", "Comp off for {$r->worked_date} expired")) {
                    DB::table('leave_balances')->where('id', $b->id)->update(['remaining_days' => (float) $b->remaining_days - $take, 'updated_at' => now()]);
                }
                DB::table('comp_off_requests')->where('id', $r->id)->update(['status' => 'lapsed', 'updated_at' => now()]);
                $n++;
            });
        }

        return $n;
    }
}
