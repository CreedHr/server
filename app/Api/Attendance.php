<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Attendance (applied after Lifecycle; skipped until its migration has run).
 *
 *   geofencing         branch latitude / longitude / radius; the attendance policy decides off | warn | enforce
 *   punches            web / mobile clock in, biometric devices (push API) and CSV import share applyPunch()
 *   daily processing   absent, weekend, holiday, on leave, on duty, half day, miss punch, late / early minutes, overtime
 *   rosters            shift per employee per day (bulk assign); clock-in and processing use the roster shift
 *   locks              a locked month rejects punches, imports, edits, regularizations and processing
 *   onDuty, compOffs   requests with approval; comp off credits leave with an expiry (LeaveEngine)
 */
class Attendance
{
    public const WEEKDAYS = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7];

    public const COMP_OFF_EXPIRY_DAYS = 90;

    public static function ready(): bool
    {
        return SchemaCache::hasTable('attendance_locks') && SchemaCache::hasColumn('attendance_records', 'punch_source');
    }

    // ================================================================== rules

    public static function companyOf(int $userId): int
    {
        return (int) (companyId($userId) ?? $userId);
    }

    public static function isLocked(int $companyId, string $date): bool
    {
        return self::ready() && DB::table('attendance_locks')->where('company_id', $companyId)->where('period', substr($date, 0, 7))->exists();
    }

    public static function assertOpen(int $companyId, string $date, string $key = '_'): void
    {
        if (self::isLocked($companyId, $date)) {
            throw ValidationException::withMessages([$key => 'Attendance for ' . date('F Y', strtotime($date)) . ' is locked. Ask HR to unlock the month first.']);
        }
    }

    /**
     * Roster shift of the day, else the employee's default shift — with the shift's timings as they
     * were ON that date (Phase 2 effective dates: a later edit never rewrites past days).
     */
    public static function shiftFor(int $userId, string $date): ?object
    {
        $id = DB::table('shift_rosters')->where('employee_id', $userId)->where('roster_date', $date)->value('shift_id')
            ?? DB::table('employees')->where('user_id', $userId)->value('shift_id');

        return $id ? EffectiveDating::asOf('shifts', (int) $id, $date) : null;
    }

    /**
     * The employee's attendance policy, else the company's first active one, else defaults.
     * With $date, the policy's rules as they were on that date (Phase 2 effective dates).
     */
    public static function policyFor(int $userId, ?string $date = null): object
    {
        $id = DB::table('employees')->where('user_id', $userId)->value('attendance_policy_id');
        $companyUsers = DB::table('users')->where('id', self::companyOf($userId))->orWhere('created_by', self::companyOf($userId))->pluck('id');
        if (! $id) {
            $id = DB::table('attendance_policies')->whereIn('created_by', $companyUsers)->where('status', 'active')->orderBy('id')->value('id');
        }
        $policy = $id ? EffectiveDating::asOf('attendance_policies', (int) $id, $date) : null;

        return $policy ?? (object) ['geofence_mode' => 'off', 'half_day_hours' => 4, 'full_day_hours' => 8, 'overtime_after_hours' => null,
            'miss_punch_action' => 'flag', 'weekly_off' => 'sat,sun', 'late_arrival_grace' => 0, 'early_departure_grace' => 0];
    }

    public static function isWeeklyOff(object $policy, string $date): bool
    {
        $days = array_filter(array_map(fn ($d) => self::WEEKDAYS[strtolower(trim($d))] ?? null, explode(',', (string) ($policy->weekly_off ?? 'sat,sun'))));

        return in_array((int) date('N', strtotime($date)), $days, true);
    }

    public static function isHoliday(int $userId, string $date): ?string
    {
        // Phase 2 #0005: legal entity / business unit / branch / location mapping (Holidays::forUser)
        if (Holidays::ready()) {
            return Holidays::forUser($userId, $date, $date)[$date] ?? null;
        }
        $company = self::companyOf($userId);
        $branch = DB::table('employees')->where('user_id', $userId)->value('branch_id');
        $q = DB::table('holidays as h')->whereIn('h.created_by', DB::table('users')->where('id', $company)->orWhere('created_by', $company)->pluck('id'))
            ->where('h.start_date', '<=', $date)->where(fn ($w) => $w->where('h.end_date', '>=', $date)->orWhere(fn ($x) => $x->whereNull('h.end_date')->where('h.start_date', $date)))
            ->where(fn ($w) => $w->whereNull('h.category')->orWhere('h.category', '!=', 'optional'));
        if (SchemaCache::hasTable('holiday_branch')) {
            // branch-specific holidays only count for that branch; holidays without branches count for everyone
            $q->where(fn ($w) => $w->whereNotExists(fn ($x) => $x->from('holiday_branch as hb')->whereColumn('hb.holiday_id', 'h.id'))
                ->orWhereExists(fn ($x) => $x->from('holiday_branch as hb')->whereColumn('hb.holiday_id', 'h.id')->where('hb.branch_id', $branch ?? 0)));
        }

        return $q->value('h.name');
    }

    /**
     * Geofence check for a punch: [status inside|outside|unknown|off, distance metres].
     * Enforce mode rejects a punch outside the branch radius or without a location.
     */
    public static function geofence(int $userId, ?float $lat, ?float $lng): array
    {
        $policy = self::policyFor($userId);
        $mode = $policy->geofence_mode ?? 'off';
        if ($mode === 'off') {
            return ['off', null];
        }
        $branch = DB::table('employees as e')->join('branches as b', 'b.id', '=', 'e.branch_id')->where('e.user_id', $userId)
            ->first(['b.name', 'b.geo_latitude', 'b.geo_longitude', 'b.geo_radius_m']);
        if (! $branch || $branch->geo_latitude === null || ! $branch->geo_radius_m) {
            return ['unknown', null]; // no geofence configured for the branch
        }
        if ($lat === null || $lng === null) {
            if ($mode === 'enforce') {
                throw ValidationException::withMessages(['location' => 'Allow location access: attendance can only be marked at your office location.']);
            }

            return ['unknown', null];
        }
        $distance = (int) round(self::distance($lat, $lng, (float) $branch->geo_latitude, (float) $branch->geo_longitude));
        $inside = $distance <= (int) $branch->geo_radius_m;
        if (! $inside && $mode === 'enforce') {
            throw ValidationException::withMessages(['location' => "You are {$distance} m from {$branch->name}. Attendance can only be marked within {$branch->geo_radius_m} m."]);
        }

        return [$inside ? 'inside' : 'outside', $distance];
    }

    /** Haversine distance in metres. */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /** Late minutes against the shift start + grace (null without a shift). */
    public static function lateMinutes(?object $shift, string $date, string $clockIn): ?int
    {
        if (! $shift || ! $shift->start_time) {
            return null;
        }
        $limit = strtotime("{$date} {$shift->start_time}") + 60 * (int) $shift->grace_period;
        $in = strtotime("{$date} {$clockIn}");

        return $in > $limit ? (int) round(($in - strtotime("{$date} {$shift->start_time}")) / 60) : 0;
    }

    /** Record one punch (device, import or system). Returns the attendance record id. */
    public static function applyPunch(int $userId, string $datetime, string $direction, string $source, ?int $deviceId = null): int
    {
        $ts = strtotime($datetime);
        $date = date('Y-m-d', $ts);
        $time = date('H:i:s', $ts);
        self::assertOpen(self::companyOf($userId), $date, 'time');
        $rec = DB::table('attendance_records')->where('employee_id', $userId)->where('date', $date)->first();
        $shift = self::shiftFor($userId, $date);
        $row = ['punch_source' => $source, 'device_id' => $deviceId, 'updated_at' => now()];
        if (! $rec || ! $rec->clock_in) {
            $row += ['clock_in' => $time, 'status' => 'present', 'is_absent' => false, 'shift_id' => $shift->id ?? null];
        } elseif ($direction === 'in' && $time < $rec->clock_in) {
            $row['clock_in'] = $time;
        } elseif ($direction !== 'in' && $time > $rec->clock_in && (! $rec->clock_out || $time > $rec->clock_out)) {
            $row['clock_out'] = $time;
        } else {
            return (int) ($rec->id ?? 0); // duplicate / earlier out punch: nothing changes
        }
        $in = $row['clock_in'] ?? $rec->clock_in;
        $out = $row['clock_out'] ?? ($rec->clock_out ?? null);
        $late = self::lateMinutes($shift, $date, $in);
        $row += ['late_minutes' => $late, 'is_late' => (bool) $late];
        if ($out) {
            $row['total_hours'] = round(max(0, strtotime("{$date} {$out}") - strtotime("{$date} {$in}")) / 3600, 2);
            $row['is_miss_punch'] = false;
        }
        if ($rec) {
            DB::table('attendance_records')->where('id', $rec->id)->update($row);

            return (int) $rec->id;
        }

        return (int) DB::table('attendance_records')->insertGetId($row + ['employee_id' => $userId, 'date' => $date, 'created_by' => $userId, 'created_at' => now()]);
    }

    /**
     * Daily processing of one company for one date (re-runnable): fills days without punches and
     * evaluates punched days. Returns counts per status.
     */
    public static function processDay(int $companyId, string $date): array
    {
        if (self::isLocked($companyId, $date)) {
            return ['locked' => 1];
        }
        EffectiveDating::applyDue($companyId); // a change effective today is in force before the day is processed
        $counts = [];
        $users = DB::table('users')->where('id', $companyId)->orWhere('created_by', $companyId)->pluck('id');
        $employees = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.created_by', $users)
            ->where('u.status', 'active')->where(fn ($q) => $q->whereNull('e.date_of_joining')->orWhere('e.date_of_joining', '<=', $date))
            ->pluck('e.user_id');
        foreach ($employees as $uid) {
            $uid = (int) $uid;
            $policy = self::policyFor($uid, $date); // rules as of the processed day
            $rec = DB::table('attendance_records')->where('employee_id', $uid)->where('date', $date)->first();
            if (! $rec) {
                $status = match (true) {
                    (bool) self::isHoliday($uid, $date) => 'holiday',
                    self::isWeeklyOff($policy, $date) => 'weekend',
                    DB::table('leave_applications')->where('employee_id', $uid)->where('status', 'approved')
                        ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->where(fn ($q) => $q->whereNull('day_type')->orWhere('day_type', 'full'))->exists() => 'on_leave',
                    DB::table('on_duty_requests')->where('employee_id', $uid)->where('status', 'approved')
                        ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->exists() => 'on_duty',
                    default => 'absent',
                };
                DB::table('attendance_records')->insert(['employee_id' => $uid, 'date' => $date, 'status' => $status, 'is_absent' => $status === 'absent',
                    'is_holiday' => $status === 'holiday', 'is_weekend' => $status === 'weekend', 'punch_source' => 'system', 'total_hours' => 0,
                    'created_by' => $companyId, 'created_at' => now(), 'updated_at' => now()]);
                $counts[$status] = ($counts[$status] ?? 0) + 1;
                continue;
            }
            if (! $rec->clock_in || in_array($rec->status, ['on_leave', 'holiday', 'weekend', 'on_duty'], true)) {
                $counts[$rec->status] = ($counts[$rec->status] ?? 0) + 1;
                continue;
            }
            $shift = self::shiftFor($uid, $date);
            $row = ['late_minutes' => self::lateMinutes($shift, $date, $rec->clock_in), 'updated_at' => now()];
            $row['is_late'] = (bool) $row['late_minutes'];
            if (! $rec->clock_out) {
                if ($date >= now()->toDateString()) {
                    continue; // still working today
                }
                $row['is_miss_punch'] = true;
                $row['status'] = match ($policy->miss_punch_action ?? 'flag') { 'absent' => 'absent', 'half_day' => 'half_day', default => $rec->status };
                $row['is_absent'] = $row['status'] === 'absent';
            } else {
                $hours = round(max(0, strtotime("{$date} {$rec->clock_out}") - strtotime("{$date} {$rec->clock_in}")) / 3600, 2);
                $row['total_hours'] = $hours;
                $row['is_miss_punch'] = false;
                if ($rec->status === 'present' && $hours < (float) ($policy->half_day_hours ?? 4)) {
                    $row['status'] = 'half_day';
                }
                if ($shift && $shift->end_time && ! $shift->is_night_shift) {
                    $end = strtotime("{$date} {$shift->end_time}");
                    $outTs = strtotime("{$date} {$rec->clock_out}");
                    $row['early_minutes'] = $outTs < $end ? (int) round(($end - $outTs) / 60) : 0;
                    $row['is_early_departure'] = $row['early_minutes'] > (int) ($policy->early_departure_grace ?? 0);
                }
                $otAfter = (float) ($policy->overtime_after_hours ?? $policy->full_day_hours ?? 8);
                $row['overtime_hours'] = max(0, round($hours - $otAfter, 2));
            }
            DB::table('attendance_records')->where('id', $rec->id)->update($row);
            $key = ($row['is_miss_punch'] ?? false) ? 'miss_punch' : ($row['status'] ?? $rec->status);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    // ================================================================== module definitions

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $defs['branches']['fields'] += [
            'geoLatitude' => F::ranged('geo_latitude', -90, 90),
            'geoLongitude' => F::ranged('geo_longitude', -180, 180),
            'geoRadius' => F::ranged('geo_radius_m', 10, 100000, true),
        ];
        $defs['attendancePolicies']['fields'] += [
            'geofenceMode' => F::col('geofence_mode', null, ['values' => ['off', 'warn', 'enforce']]),
            'lateGrace' => F::ranged('late_arrival_grace', 0, 240, true),
            'earlyGrace' => F::ranged('early_departure_grace', 0, 240, true),
            'halfDayHours' => F::ranged('half_day_hours', 0, 24),
            'fullDayHours' => F::ranged('full_day_hours', 0, 24),
            'overtimeAfterHours' => F::ranged('overtime_after_hours', 0, 24),
            'missPunchAction' => F::col('miss_punch_action', null, ['values' => ['flag', 'half_day', 'absent']]),
            'weeklyOff' => F::col('weekly_off'),
        ];
        $defs['attendancePolicies']['derive'] = function (array $row) {
            if (array_key_exists('weekly_off', $row) && $row['weekly_off'] !== null) {
                $days = array_values(array_filter(array_map(fn ($d) => strtolower(substr(trim($d), 0, 3)), explode(',', (string) $row['weekly_off']))));
                foreach ($days as $d) {
                    if (! isset(self::WEEKDAYS[$d])) {
                        throw ValidationException::withMessages(['weeklyOff' => 'Use day names separated by commas, e.g. "sat,sun".']);
                    }
                }
                $row['weekly_off'] = implode(',', array_unique($days));
            }
            if (isset($row['half_day_hours'], $row['full_day_hours']) && $row['half_day_hours'] > $row['full_day_hours']) {
                throw ValidationException::withMessages(['halfDayHours' => 'Half-day hours cannot exceed full-day hours.']);
            }

            return $row;
        };
        $defs['attendance']['fields'] += [
            'source' => F::expr("initcap(coalesce(t.punch_source, 'web'))"),
            'geo' => F::expr("case t.geo_status when 'inside' then 'Inside' when 'outside' then 'Outside (' || t.geo_distance_m || ' m)' else null end"),
            'lateMinutes' => F::expr('t.late_minutes', 'int'),
            'earlyMinutes' => F::expr('t.early_minutes', 'int'),
            'overtime' => F::expr('t.overtime_hours', 'number'),
            'missPunch' => F::expr("case when t.is_miss_punch then 'Yes' else 'No' end"),
        ];
        $base = $defs['attendance']['derive'] ?? null;
        $defs['attendance']['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($base) {
            $date = $row['date'] ?? ($id ? (string) DB::table('attendance_records')->where('id', $id)->value('date') : null);
            if ($date) {
                self::assertOpen((int) $e->ctx->companyId, substr($date, 0, 10), 'date');
            }

            return $base ? $base($row, $input, $creating, $e, $id) : $row;
        };
        // regularization approval writes attendance: blocked in a locked month
        foreach (['attendanceRegularizations', 'leave', 'wfh'] as $key) {
            if (! empty($defs[$key]['rowActions']['approve']['handle'])) {
                $inner = $defs[$key]['rowActions']['approve']['handle'];
                $table = ['attendanceRegularizations' => 'attendance_regularizations', 'leave' => 'leave_applications', 'wfh' => 'wfh_application'][$key];
                $defs[$key]['rowActions']['approve']['handle'] = function (int $id, array $input, ModuleEngine $e) use ($inner, $table, $key) {
                    $date = (string) (DB::table($table)->where('id', $id)->value(SchemaCache::hasColumn($table, 'date') ? 'date' : 'start_date'));
                    if ($date) {
                        self::assertOpen((int) $e->ctx->companyId, substr($date, 0, 10));
                    }
                    $result = $inner($id, $input, $e);
                    if ($key === 'leave') {
                        LeaveEngine::recordLeave($id, $e->ctx);
                    }

                    return $result;
                };
            }
        }

        $defs['attendanceDevices'] = self::devicesDef();
        $defs['shiftRosters'] = self::rostersDef();
        $defs['attendanceLocks'] = self::locksDef();
        $defs['onDuty'] = self::onDutyDef();
        $defs['compOffs'] = self::compOffDef();

        return $defs;
    }

    private static function devicesDef(): array
    {
        return [
            'title' => 'Attendance Devices', 'table' => 'attendance_devices', 'employee' => 'hidden', 'self' => null,
            'fields' => [
                'name' => F::col('name'),
                'serialNumber' => F::col('serial_number'),
                'branch' => F::ref('branches', 'branch_id', 'r.name', false),
                'connected' => F::expr("case when t.token_hash is null then 'No token' else 'Ready' end"),
                'lastSeen' => F::expr('t.last_seen_at', 'datetime'),
                // compared with the application clock (timestamps are written in the app time zone)
                'health' => F::expr("case when t.last_seen_at is null then 'Never connected' when t.last_seen_at > '" . now()->subMinutes(30)->format('Y-m-d H:i:s') . "' then 'Online' when t.last_seen_at > '" . now()->subDay()->format('Y-m-d H:i:s') . "' then 'Idle' else 'Offline' end"),
                'punchesToday' => F::expr("(select count(*) from attendance_punches p where p.device_id = t.id and p.created_at >= '" . now()->startOfDay()->format('Y-m-d H:i:s') . "')", 'int'),
            ],
            'status' => F::statusCol('status', OrgSetup::ACTIVE),
            'unique' => [['name'], ['serial_number']],
            'rowActions' => [
                'newToken' => ['label' => 'Generate device token', 'icon' => 'key', 'admin' => true, 'permission' => ['edit-attendance-policies'],
                    'confirm' => 'Generate a new token? The device stops working until it is configured with the new token.',
                    'handle' => function (int $id) {
                        $token = 'dev_' . Str::random(40);
                        DB::table('attendance_devices')->where('id', $id)->update(['token_hash' => hash('sha256', $token), 'updated_at' => now()]);

                        // the token is shown once in a copy dialog (never in the toast, where long text was cut off)
                        return ['message' => 'New device token generated — copy it now, it is shown only once', 'data' => ['secret' => [
                            'title' => 'Device token',
                            'value' => $token,
                            'note' => 'This token is shown only once and is stored scrambled. Copy it into the biometric device or its vendor software now. '
                                . 'If it is lost, generate a new one — the old token stops working.',
                            'fields' => [
                                ['label' => 'Push URL (POST)', 'value' => url('/api/v1/public/attendance/punch')],
                                ['label' => 'Header name', 'value' => 'X-Device-Token'],
                                ['label' => 'Body (JSON)', 'value' => '{"punches":[{"employeeCode":"EMP001","time":"2026-12-09T09:30:00","direction":"in"}]}'],
                            ],
                        ]]];
                    }],
            ],
        ];
    }

    private static function rostersDef(): array
    {
        return [
            'title' => 'Shift Roster', 'table' => 'shift_rosters', 'employee' => 'read',
            'fields' => [
                'employee' => F::user('employee_id'),
                'date' => F::date('roster_date'),
                'shift' => F::ref('shifts', 'shift_id', 'r.name', false),
                'time' => F::expr("(select to_char(s.start_time, 'HH24:MI') || '–' || to_char(s.end_time, 'HH24:MI') from shifts s where s.id = t.shift_id)"),
                'note' => F::col('note'),
            ],
            'status' => F::statusConst('Scheduled'),
            'unique' => [['employee_id', 'roster_date']],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $date = $row['roster_date'] ?? ($id ? (string) DB::table('shift_rosters')->where('id', $id)->value('roster_date') : null);
                if ($date) {
                    self::assertOpen((int) $e->ctx->companyId, $date, 'date');
                }

                return $row;
            },
        ];
    }

    private static function locksDef(): array
    {
        return [
            'title' => 'Attendance Locks', 'table' => 'attendance_locks', 'employee' => 'hidden', 'self' => null,
            'fields' => [
                'period' => F::col('period'),
                'note' => F::col('note'),
                'lockedBy' => F::expr('(select u.name from users u where u.id = t.created_by)'),
                'lockedAt' => F::expr('t.created_at', 'datetime'),
            ],
            'status' => F::statusConst('Locked'),
            'unique' => [['period']],
            'derive' => function (array $row, array $input, bool $creating) {
                if (isset($row['period']) && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $row['period'])) {
                    throw ValidationException::withMessages(['period' => 'Use the month as YYYY-MM, e.g. 2026-11.']);
                }
                if ($creating && isset($row['period']) && $row['period'] > now()->format('Y-m')) {
                    throw ValidationException::withMessages(['period' => 'A future month cannot be locked.']);
                }

                return $row;
            },
        ];
    }

    /** Approve / reject actions for a request table (never your own). */
    private static function approvals(string $table, \Closure $onApprove): array
    {
        $notOwn = function (int $id, ModuleEngine $e) use ($table) {
            if ((int) DB::table($table)->where('id', $id)->value('employee_id') === (int) $e->ctx->user->id) {
                throw ValidationException::withMessages(['_' => 'You cannot approve or reject your own request.']);
            }
        };
        $perm = ['approve-attendance-regularizations', 'edit-attendance-regularizations'];

        return [
            'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => $perm,
                'fields' => [F::field('comments', 'Comments', 'textarea')],
                'visible' => fn (array $r) => $r['status'] === 'Pending',
                'handle' => function (int $id, array $input, ModuleEngine $e) use ($table, $notOwn, $onApprove) {
                    $notOwn($id, $e);
                    $message = $onApprove($id, $e);
                    DB::table($table)->where('id', $id)->update(['status' => 'approved', 'manager_comments' => $input['comments'] ?? null,
                        'approved_by' => $e->ctx->user->id, 'approved_at' => now(), 'updated_at' => now()]);

                    return $message;
                }],
            'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => $perm,
                'fields' => [F::field('comments', 'Reason', 'textarea')],
                'visible' => fn (array $r) => $r['status'] === 'Pending',
                'handle' => function (int $id, array $input, ModuleEngine $e) use ($table, $notOwn) {
                    $notOwn($id, $e);
                    DB::table($table)->where('id', $id)->update(['status' => 'rejected', 'manager_comments' => $input['comments'] ?? null,
                        'approved_by' => $e->ctx->user->id, 'approved_at' => now(), 'updated_at' => now()]);

                    return 'Request rejected';
                }],
        ];
    }

    private static function onDutyDef(): array
    {
        return [
            'title' => 'On Duty Requests', 'table' => 'on_duty_requests', 'selfService' => true, 'lockAfterDecision' => true,
            'fields' => [
                'employee' => F::user('employee_id'),
                'from' => F::date('start_date'),
                'to' => F::date('end_date'),
                'purpose' => F::col('purpose'),
                'location' => F::col('location'),
                'comments' => F::expr('t.manager_comments'),
            ],
            'status' => F::statusCol('status', ['pending', 'approved', 'rejected']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('on_duty_requests')->find($id) : null;
                $start = $row['start_date'] ?? ($cur->start_date ?? null);
                $end = $row['end_date'] ?? ($cur->end_date ?? $start);
                if (! $start) {
                    throw ValidationException::withMessages(['from' => 'Pick the date.']);
                }
                if ($end < $start) {
                    throw ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
                }
                if ((strtotime($end) - strtotime($start)) / 86400 > 30) {
                    throw ValidationException::withMessages(['to' => 'An on-duty request can cover at most 31 days.']);
                }
                $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? $e->ctx->user->id);
                if (DB::table('on_duty_requests')->where('employee_id', $emp)->whereIn('status', ['pending', 'approved'])->when($id, fn ($q) => $q->where('id', '!=', $id))
                    ->where('start_date', '<=', $end)->where('end_date', '>=', $start)->exists()) {
                    throw ValidationException::withMessages(['from' => 'You already have an on-duty request for these dates.']);
                }
                self::assertOpen((int) $e->ctx->companyId, $start, 'from');
                $row['end_date'] = $end;
                if ($creating) {
                    $row['status'] = 'pending';
                }

                return $row;
            },
            'rowActions' => self::approvals('on_duty_requests', function (int $id, ModuleEngine $e) {
                $r = DB::table('on_duty_requests')->find($id);
                $marked = 0;
                for ($d = strtotime($r->start_date); $d <= strtotime($r->end_date); $d += 86400) {
                    $date = date('Y-m-d', $d);
                    self::assertOpen((int) $e->ctx->companyId, $date);
                    if (self::isWeeklyOff(self::policyFor((int) $r->employee_id, $date), $date) || self::isHoliday((int) $r->employee_id, $date)) {
                        continue;
                    }
                    $rec = DB::table('attendance_records')->where('employee_id', $r->employee_id)->where('date', $date)->first();
                    if ($rec && $rec->clock_in) {
                        continue; // punched in anyway: keep the real record
                    }
                    $row = ['status' => 'on_duty', 'is_absent' => false, 'notes' => 'On duty: ' . $r->purpose, 'punch_source' => 'system', 'updated_at' => now()];
                    $rec ? DB::table('attendance_records')->where('id', $rec->id)->update($row)
                        : DB::table('attendance_records')->insert($row + ['employee_id' => $r->employee_id, 'date' => $date, 'total_hours' => 0, 'created_by' => $e->ctx->user->id, 'created_at' => now()]);
                    $marked++;
                }

                return "On duty approved — {$marked} day(s) marked";
            }),
        ];
    }

    private static function compOffDef(): array
    {
        return [
            'title' => 'Comp Off Requests', 'table' => 'comp_off_requests', 'selfService' => true, 'lockAfterDecision' => true,
            'fields' => [
                'employee' => F::user('employee_id'),
                'workedDate' => F::date('worked_date'),
                'days' => F::col('days', null, ['values' => ['1', '0.5']]),
                'reason' => F::col('reason'),
                'expiresOn' => F::expr('t.expires_on', 'date'),
                'comments' => F::expr('t.manager_comments'),
            ],
            'status' => F::statusCol('status', ['pending', 'approved', 'rejected', 'lapsed']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('comp_off_requests')->find($id) : null;
                $date = $row['worked_date'] ?? ($cur->worked_date ?? null);
                $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? $e->ctx->user->id);
                if (! $date) {
                    throw ValidationException::withMessages(['workedDate' => 'Pick the day you worked.']);
                }
                if ($date > now()->toDateString() || $date < now()->subDays(30)->toDateString()) {
                    throw ValidationException::withMessages(['workedDate' => 'Comp off can be claimed for work done in the last 30 days.']);
                }
                if (! self::isWeeklyOff(self::policyFor($emp, $date), $date) && ! self::isHoliday($emp, $date)) {
                    throw ValidationException::withMessages(['workedDate' => 'Comp off is only for work on a weekly off or a company holiday.']);
                }
                if (! DB::table('attendance_records')->where('employee_id', $emp)->where('date', $date)->whereNotNull('clock_in')->exists()) {
                    throw ValidationException::withMessages(['workedDate' => 'There is no attendance punch for that day.']);
                }
                if (DB::table('comp_off_requests')->where('employee_id', $emp)->where('worked_date', $date)->whereIn('status', ['pending', 'approved'])
                    ->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                    throw ValidationException::withMessages(['workedDate' => 'Comp off for that day is already claimed.']);
                }
                $row['days'] ??= '1';
                if ($creating) {
                    $row['status'] = 'pending';
                }

                return $row;
            },
            'rowActions' => self::approvals('comp_off_requests', function (int $id, ModuleEngine $e) {
                $expires = LeaveEngine::creditCompOff($id, $e->ctx);

                return 'Comp off approved — credited to leave balance, valid until ' . date('d M Y', strtotime($expires));
            }),
        ];
    }

    // ================================================================== reporting

    /** Today's (or a date's) attendance summary for the caller's scope. */
    public static function summary(ApiContext $ctx, string $date): array
    {
        $q = DB::table('attendance_records as t')->where('t.date', $date)->whereIn('t.employee_id', self::scopeUsers($ctx));
        $by = (clone $q)->selectRaw('t.status, count(*) as n')->groupBy('t.status')->pluck('n', 'status');
        $headcount = count(self::scopeUsers($ctx));

        return [
            'date' => $date, 'headcount' => $headcount,
            'present' => (int) ($by['present'] ?? 0), 'halfDay' => (int) ($by['half_day'] ?? 0), 'absent' => (int) ($by['absent'] ?? 0),
            'onLeave' => (int) ($by['on_leave'] ?? 0), 'onDuty' => (int) ($by['on_duty'] ?? 0), 'holiday' => (int) ($by['holiday'] ?? 0), 'weekend' => (int) ($by['weekend'] ?? 0),
            'late' => (clone $q)->where('t.is_late', true)->count(), 'missPunch' => (clone $q)->where('t.is_miss_punch', true)->count(),
            'wfh' => (clone $q)->where('t.is_wfh', true)->count(), 'outsideGeofence' => (clone $q)->where('t.geo_status', 'outside')->count(),
            'notMarked' => max(0, $headcount - (clone $q)->count()), 'locked' => self::isLocked((int) $ctx->companyId, $date),
        ];
    }

    /** Active employees the caller may see (tenant + access scope; employees only themselves). */
    public static function scopeUsers(ApiContext $ctx): array
    {
        if ($ctx->isEmployee()) {
            return [(int) $ctx->user->id];
        }
        $q = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.created_by', $ctx->companyUserIds)->where('u.status', 'active');
        if (($allowed = AccessScope::allowedUserIds($ctx)) !== null) {
            $q->whereIn('u.id', $allowed ?: [0]);
        }

        return $q->pluck('u.id')->map(fn ($v) => (int) $v)->all();
    }

    /** One employee's month: a row per day with status, punches, hours and flags, plus totals. */
    public static function calendar(ApiContext $ctx, int $userId, string $month): array
    {
        if (! in_array($userId, self::scopeUsers($ctx), true)) {
            throw new HttpException(403, 'That employee is outside your access.');
        }
        $start = "{$month}-01";
        $end = date('Y-m-t', strtotime($start));
        $records = DB::table('attendance_records')->where('employee_id', $userId)->whereBetween('date', [$start, $end])->get()->keyBy(fn ($r) => substr((string) $r->date, 0, 10));
        $days = [];
        $totals = ['present' => 0, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0, 'on_duty' => 0, 'holiday' => 0, 'weekend' => 0, 'late' => 0, 'miss_punch' => 0, 'hours' => 0.0, 'overtime' => 0.0];
        for ($d = strtotime($start); $d <= strtotime($end); $d += 86400) {
            $date = date('Y-m-d', $d);
            $r = $records[$date] ?? null;
            $status = $r->status ?? null;
            if ($status && isset($totals[$status])) {
                $totals[$status]++;
            }
            if ($r) {
                $totals['late'] += $r->is_late ? 1 : 0;
                $totals['miss_punch'] += ($r->is_miss_punch ?? false) ? 1 : 0;
                $totals['hours'] += (float) $r->total_hours;
                $totals['overtime'] += (float) ($r->overtime_hours ?? 0);
            }
            $days[] = ['date' => $date, 'status' => $status, 'in' => $r ? substr((string) $r->clock_in, 0, 5) : null, 'out' => $r ? substr((string) $r->clock_out, 0, 5) : null,
                'hours' => $r ? (float) $r->total_hours : null, 'late' => (bool) ($r->is_late ?? false), 'missPunch' => (bool) ($r->is_miss_punch ?? false),
                'wfh' => (bool) ($r->is_wfh ?? false), 'note' => $r->notes ?? null];
        }
        $totals['hours'] = round($totals['hours'], 2);
        $totals['overtime'] = round($totals['overtime'], 2);

        return ['employee' => DB::table('users')->where('id', $userId)->value('name'), 'month' => $month, 'days' => $days, 'totals' => $totals,
            'locked' => self::isLocked((int) $ctx->companyId, $start)];
    }

    /** Team leave calendar: approved + pending leave, on-duty and holidays per day of a month. */
    public static function teamCalendar(ApiContext $ctx, string $month): array
    {
        $start = "{$month}-01";
        $end = date('Y-m-t', strtotime($start));
        $users = self::scopeUsers($ctx);
        if ($ctx->isEmployee()) { // employees see their department's availability (names and dates only)
            $dept = DB::table('employees')->where('user_id', $ctx->user->id)->value('department_id');
            $users = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->where('e.department_id', $dept ?? 0)->where('u.status', 'active')->pluck('u.id')->map(fn ($v) => (int) $v)->all();
        }
        $leaves = DB::table('leave_applications as l')->join('users as u', 'u.id', '=', 'l.employee_id')->leftJoin('leave_types as t', 't.id', '=', 'l.leave_type_id')
            ->whereIn('l.employee_id', $users ?: [0])->whereIn('l.status', ['approved', 'pending'])->where('l.start_date', '<=', $end)->where('l.end_date', '>=', $start)
            ->get(['u.name', 'l.start_date', 'l.end_date', 'l.status', 'l.day_type', 't.name as type']);
        $od = DB::table('on_duty_requests as o')->join('users as u', 'u.id', '=', 'o.employee_id')->whereIn('o.employee_id', $users ?: [0])->where('o.status', 'approved')
            ->where('o.start_date', '<=', $end)->where('o.end_date', '>=', $start)->get(['u.name', 'o.start_date', 'o.end_date']);
        $days = [];
        for ($d = strtotime($start); $d <= strtotime($end); $d += 86400) {
            $date = date('Y-m-d', $d);
            $away = [];
            foreach ($leaves as $l) {
                if (substr($l->start_date, 0, 10) <= $date && substr($l->end_date, 0, 10) >= $date) {
                    $away[] = ['name' => $l->name, 'kind' => $ctx->isEmployee() ? 'Leave' : ($l->type ?? 'Leave'), 'status' => ucfirst($l->status),
                        'half' => in_array($l->day_type, ['first_half', 'second_half'], true)];
                }
            }
            foreach ($od as $o) {
                if (substr($o->start_date, 0, 10) <= $date && substr($o->end_date, 0, 10) >= $date) {
                    $away[] = ['name' => $o->name, 'kind' => 'On duty', 'status' => 'Approved', 'half' => false];
                }
            }
            $holiday = $users ? self::isHoliday($users[0], $date) : null;
            $days[] = ['date' => $date, 'holiday' => $holiday, 'away' => $away, 'awayCount' => count($away)];
        }

        return ['month' => $month, 'team' => count($users), 'days' => $days];
    }
}
