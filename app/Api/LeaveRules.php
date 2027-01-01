<?php

namespace App\Api;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Business rules for time-off requests, shared by the leave, WFH and regularisation modules.
 *
 * Leave day types (leave_applications.day_type):
 *   full         one or more whole working days (weekends and company holidays are not counted)
 *   first_half   0.5 day, morning
 *   second_half  0.5 day, afternoon
 *   short        a few hours out of one day; does not consume leave balance but is capped
 *                (SHORT_MAX_HOURS per request, SHORT_PER_MONTH requests per calendar month)
 */
class LeaveRules
{
    public const SHORT_MAX_HOURS = 2;

    public const SHORT_PER_MONTH = 2;

    public const DAY_TYPES = ['full', 'first_half', 'second_half', 'short'];

    private const OPEN = ['pending', 'approved'];

    // ------------------------------------------------------------------ leave

    public static function deriveLeave(array $row, array $input, bool $creating, ModuleEngine $e, ?int $id): array
    {
        $cur = $id ? DB::table('leave_applications')->find($id) : null;
        $type = $row['day_type'] ?? ($cur->day_type ?? 'full');
        if (! in_array($type, self::DAY_TYPES, true)) {
            self::fail('dayType', 'Choose Full day, First half, Second half or Short leave.');
        }
        $start = $row['start_date'] ?? ($cur ? substr((string) $cur->start_date, 0, 10) : null);
        $end = $row['end_date'] ?? ($cur ? substr((string) $cur->end_date, 0, 10) : null);
        if (! $start) {
            self::fail('from', 'Pick the date the leave starts.');
        }
        if ($type !== 'full' || ! $end) {
            $end = $type === 'full' && ! $end ? self::endFromDays($start, $input['days'] ?? null) : $start;
        }
        if ($end < $start) {
            self::fail('to', 'The end date must be on or after the start date.');
        }
        $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? $e->ctx->user->id);

        if ($type === 'full') {
            $days = self::workingDays($start, $end, $e, $emp);
            if ($days <= 0) {
                self::fail('from', 'The selected dates are weekends or company holidays, so there are no working days to take off.');
            }
            $row['total_days'] = $days;
            $row['start_time'] = null;
            $row['end_time'] = null;
        } elseif ($type === 'short') {
            $startTime = $row['start_time'] ?? ($cur->start_time ?? null);
            $endTime = $row['end_time'] ?? ($cur->end_time ?? null);
            if (! $startTime || ! $endTime) {
                self::fail('startTime', 'Pick the time window for the short leave.');
            }
            $minutes = (strtotime($endTime) - strtotime($startTime)) / 60;
            if ($minutes <= 0) {
                self::fail('endTime', 'The end time must be after the start time.');
            }
            if ($minutes > self::SHORT_MAX_HOURS * 60) {
                self::fail('endTime', 'A short leave can be at most ' . self::SHORT_MAX_HOURS . ' hours. Apply for a half day instead.');
            }
            self::assertWorkingDay($start, $e, $emp);
            $month = Carbon::parse($start);
            $used = DB::table('leave_applications')->where('employee_id', $emp)->where('day_type', 'short')
                ->whereIn('status', self::OPEN)->when($id, fn ($q) => $q->where('id', '!=', $id))
                ->whereBetween('start_date', [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()])
                ->count();
            if ($used >= self::SHORT_PER_MONTH) {
                self::fail('from', 'You have already used ' . self::SHORT_PER_MONTH . ' short leaves in ' . $month->format('F') . '.');
            }
            $row['total_days'] = 0;
        } else {
            self::assertWorkingDay($start, $e, $emp);
            $row['total_days'] = 0.5;
            $row['start_time'] = null;
            $row['end_time'] = null;
        }
        $row['day_type'] = $type;
        $row['start_date'] = $start;
        $row['end_date'] = $end;

        // overlapping requests: a full day clashes with anything; two halves clash only if the same half
        $clash = DB::table('leave_applications')->where('employee_id', $emp)->whereIn('status', self::OPEN)
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->where('start_date', '<=', $end)->where('end_date', '>=', $start)
            ->get(['start_date', 'end_date', 'day_type', 'status']);
        foreach ($clash as $other) {
            $theirs = $other->day_type ?? 'full';
            $conflict = $type === 'full' || $theirs === 'full' || ($type === $theirs && $type !== 'short');
            if ($conflict) {
                $range = substr((string) $other->start_date, 0, 10) === substr((string) $other->end_date, 0, 10)
                    ? Carbon::parse($other->start_date)->format('j M')
                    : Carbon::parse($other->start_date)->format('j M') . ' – ' . Carbon::parse($other->end_date)->format('j M');
                self::fail('from', "You already have a {$other->status} leave on {$range}.");
            }
        }

        // balance: remaining days minus what is already waiting for approval
        $typeId = $row['leave_type_id'] ?? ($cur->leave_type_id ?? null);
        if ($type !== 'short' && $typeId) {
            $balance = DB::table('leave_balances')->where('employee_id', $emp)->where('leave_type_id', $typeId)
                ->where('year', (int) Carbon::parse($start)->year)->first();
            if ($balance) {
                $pending = (float) DB::table('leave_applications')->where('employee_id', $emp)->where('leave_type_id', $typeId)
                    ->where('status', 'pending')->when($id, fn ($q) => $q->where('id', '!=', $id))->sum('total_days');
                // the applicable policy may allow the balance to go below zero (negative leave)
                $available = (float) $balance->remaining_days - $pending + (LeaveEngine::ready() ? LeaveEngine::negativeLimit($emp, (int) $typeId) : 0);
                if ($available < (float) $row['total_days']) {
                    $name = (string) DB::table('leave_types')->where('id', $typeId)->value('name');
                    self::fail('type', sprintf(
                        'Not enough %s balance: %s day(s) available%s, %s requested.',
                        $name ?: 'leave', self::num(max(0, $available)), $pending > 0 ? ' after pending requests' : '', self::num((float) $row['total_days'])
                    ));
                }
            }
        }

        return $row;
    }

    // ------------------------------------------------------------------ WFH

    public static function deriveWfh(array $row, array $input, bool $creating, ModuleEngine $e, ?int $id): array
    {
        $cur = $id ? DB::table('wfh_application')->find($id) : null;
        $start = $row['start_date'] ?? ($cur ? substr((string) $cur->start_date, 0, 10) : null);
        if (! $start) {
            self::fail('date', 'Pick the WFH date.');
        }
        $end = $row['end_date'] ?? (isset($input['days']) || ! $cur ? self::endFromDays($start, $input['days'] ?? null) : substr((string) $cur->end_date, 0, 10));
        if ($end < $start) {
            self::fail('days', 'The end date must be on or after the start date.');
        }
        $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? $e->ctx->user->id);
        $days = self::workingDays($start, $end, $e, $emp);
        if ($days <= 0) {
            self::fail('date', 'The selected dates are weekends or company holidays.');
        }
        $clash = DB::table('wfh_application')->where('employee_id', $emp)->whereIn('status', self::OPEN)
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->where('start_date', '<=', $end)->where('end_date', '>=', $start)->first(['status']);
        if ($clash) {
            self::fail('date', "You already have a {$clash->status} WFH request on these dates.");
        }
        $onLeave = DB::table('leave_applications')->where('employee_id', $emp)->where('status', 'approved')
            ->where('day_type', 'full')->where('start_date', '<=', $end)->where('end_date', '>=', $start)->exists();
        if ($onLeave) {
            self::fail('date', 'You are on approved leave on these dates.');
        }
        $row['start_date'] = $start;
        $row['end_date'] = $end;
        $row['total_days'] = $days;
        if ($creating) {
            $row['reason'] ??= '';
        }

        return $row;
    }

    // ------------------------------------------------------------------ regularisation

    public static function assertRegularization(array $row, ?int $id, ModuleEngine $e): void
    {
        $cur = $id ? DB::table('attendance_regularizations')->find($id) : null;
        $date = $row['date'] ?? ($cur ? substr((string) $cur->date, 0, 10) : null);
        if (! $date) {
            self::fail('date', 'Pick the date to regularise.');
        }
        if ($date > now()->toDateString()) {
            self::fail('date', 'You can only regularise today or a past date.');
        }
        if ($date < now()->subDays(45)->toDateString()) {
            self::fail('date', 'Regularisation is allowed for the last 45 days only.');
        }
        $in = $row['requested_clock_in'] ?? ($cur->requested_clock_in ?? null);
        $out = $row['requested_clock_out'] ?? ($cur->requested_clock_out ?? null);
        if (! $in && ! $out) {
            self::fail('requestedIn', 'Enter the correct check-in and/or check-out time.');
        }
        if ($in && $out && strtotime($out) <= strtotime($in)) {
            self::fail('requestedOut', 'Check-out must be after check-in.');
        }
        $reason = trim((string) ($row['reason'] ?? ($cur->reason ?? '')));
        if ($reason === '') {
            self::fail('reason', 'Tell your manager why the record needs correcting.');
        }
        $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? $e->ctx->user->id);
        $dup = DB::table('attendance_regularizations')->where('employee_id', $emp)->where('date', $date)->where('status', 'pending')
            ->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
        if ($dup) {
            self::fail('date', 'There is already a pending regularisation for this date.');
        }
    }

    // ------------------------------------------------------------------ helpers

    /** Working days in [start, end]: weekends and the company's holidays are skipped. */
    public static function workingDays(string $start, string $end, ModuleEngine $e, ?int $emp = null): int
    {
        $holidays = self::holidaySet($start, $end, $e, $emp);
        $count = 0;
        for ($d = Carbon::parse($start); $d->lte(Carbon::parse($end)); $d->addDay()) {
            if (! $d->isWeekend() && ! isset($holidays[$d->toDateString()])) {
                $count++;
            }
        }

        return $count;
    }

    private static function assertWorkingDay(string $date, ModuleEngine $e, ?int $emp = null): void
    {
        if (self::workingDays($date, $date, $e, $emp) === 0) {
            self::fail('from', Carbon::parse($date)->isWeekend() ? 'That date is a weekend.' : 'That date is a company holiday.');
        }
    }

    private static function holidaySet(string $start, string $end, ModuleEngine $e, ?int $emp = null): array
    {
        // Phase 2 #0005: only the holidays mapped to this employee (optional holidays are working days)
        if ($emp && Holidays::ready()) {
            return array_fill_keys(array_keys(Holidays::forUser($emp, $start, $end)), true);
        }
        $set = [];
        $rows = DB::table('holidays')->whereIn('created_by', $e->ctx->companyUserIds)
            ->where('start_date', '<=', $end)
            ->whereRaw('coalesce(end_date, start_date) >= ?', [$start])
            ->get(['start_date', 'end_date']);
        foreach ($rows as $h) {
            for ($d = Carbon::parse($h->start_date); $d->lte(Carbon::parse($h->end_date ?? $h->start_date)); $d->addDay()) {
                $set[$d->toDateString()] = true;
            }
        }

        return $set;
    }

    private static function endFromDays(string $start, $days): string
    {
        $n = is_numeric($days) ? max(1, (int) ceil((float) $days)) : 1;

        return Carbon::parse($start)->addDays($n - 1)->toDateString();
    }

    private static function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
