<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\Attendance;
use App\Api\AuditLog;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Api\SupportAccess;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Attendance operations:
 *   POST /public/attendance/punch           biometric device push (header X-Device-Token): {punches:[{employeeCode,time,direction}]}
 *   POST /attendance/import                 CSV upload: employee_code,date,in,out  (HR)
 *   POST /attendance/process                {from,to} — (re)process days: absent, weekend, holiday, half day, miss punch, OT (HR)
 *   GET  /attendance/summary?date=          today's dashboard counts for the caller's scope
 *   GET  /attendance/calendar?month=&employeeUserId=   one employee's month (employees: their own)
 *   GET  /attendance/team-calendar?month=   who is away when (leave, on duty) + holidays
 *   POST /attendance/roster/bulk            {employees:[userId…], from, to, shift, weekdaysOnly}  (HR)
 */
class AttendanceController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        if (! Attendance::ready()) {
            throw new HttpException(503, 'Attendance is not installed yet. Run the database migrations.');
        }
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || ! $ctx->companyId) {
            throw new HttpException(403, 'Attendance belongs to a company account.');
        }

        return $ctx;
    }

    private function hr(ApiContext $ctx, string $permission): void
    {
        if ($ctx->isEmployee() || ($ctx->isStaff() && ! $ctx->can($permission))) {
            throw new HttpException(403, 'You are not allowed to do this.');
        }
    }

    private function month(Request $request): string
    {
        $month = (string) $request->query('month', now()->format('Y-m'));
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['month' => 'Use YYYY-MM.']);
        }

        return $month;
    }

    public function punch(Request $request): JsonResponse
    {
        $token = (string) $request->header('X-Device-Token', '');
        $device = strlen($token) > 20 ? DB::table('attendance_devices')->where('token_hash', hash('sha256', $token))->where('status', 'active')->first() : null;
        if (! $device) {
            throw new HttpException(401, 'Unknown or inactive device.');
        }
        // Phase 2 #0002: punch times are the device company's local time
        \App\Api\CompanyTime::useCompany((int) $device->company_id);
        $punches = $request->input('punches');
        if (! is_array($punches) || ! $punches || count($punches) > 500) {
            throw ValidationException::withMessages(['punches' => 'Send 1 to 500 punches.']);
        }
        $users = DB::table('users')->where('id', $device->company_id)->orWhere('created_by', $device->company_id)->pluck('id');
        $results = ['applied' => 0, 'unknown_employee' => 0, 'locked' => 0, 'invalid' => 0];
        foreach ($punches as $p) {
            $code = trim((string) ($p['employeeCode'] ?? ''));
            $time = strtotime((string) ($p['time'] ?? ''));
            $direction = in_array($p['direction'] ?? 'auto', ['in', 'out', 'auto'], true) ? ($p['direction'] ?? 'auto') : 'auto';
            if ($code === '' || $time === false || $time > time() + 300) {
                $results['invalid']++;
                continue;
            }
            $uid = DB::table('employees')->whereIn('created_by', $users)->where('employee_id', $code)->value('user_id');
            $result = 'applied';
            if (! $uid) {
                $result = 'unknown_employee';
            } else {
                try {
                    Attendance::applyPunch((int) $uid, date('Y-m-d H:i:s', $time), $direction, 'biometric', (int) $device->id);
                } catch (ValidationException) {
                    $result = 'locked';
                }
            }
            $results[$result]++;
            DB::table('attendance_punches')->insert(['company_id' => $device->company_id, 'employee_id' => $uid, 'employee_code' => mb_substr($code, 0, 60),
                'device_id' => $device->id, 'punched_at' => date('Y-m-d H:i:s', $time), 'direction' => $direction, 'source' => 'biometric', 'result' => $result, 'created_at' => now()]);
        }
        DB::table('attendance_devices')->where('id', $device->id)->update(['last_seen_at' => now(), 'last_punch_at' => now(), 'updated_at' => now()]);

        return response()->json($results);
    }

    public function import(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->hr($ctx, 'create-attendance-records');
        SupportAccess::deny($ctx, 'import attendance');
        $file = $request->file('file');
        if (! $file || strtolower($file->getClientOriginalExtension()) !== 'csv' || $file->getSize() > 2 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'Upload a CSV file (up to 2 MB) with columns employee_code, date, in, out.']);
        }
        $rows = array_map('str_getcsv', preg_split('/\r?\n/', trim((string) file_get_contents($file->getRealPath()))));
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), array_shift($rows) ?? []);
        $col = fn (string $name) => array_search($name, $header, true);
        if ($col('employee_code') === false || $col('date') === false || $col('in') === false) {
            throw ValidationException::withMessages(['file' => 'The first line must name the columns: employee_code, date, in, out.']);
        }
        $allowed = Attendance::scopeUsers($ctx);
        $report = [];
        $ok = 0;
        foreach (array_slice($rows, 0, 5000) as $i => $r) {
            $line = $i + 2;
            $code = trim((string) ($r[$col('employee_code')] ?? ''));
            $date = strtotime((string) ($r[$col('date')] ?? ''));
            $in = trim((string) ($r[$col('in')] ?? ''));
            $out = $col('out') !== false ? trim((string) ($r[$col('out')] ?? '')) : '';
            $uid = (int) DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->where('employee_id', $code)->value('user_id');
            try {
                if (! $uid || ! in_array($uid, $allowed, true)) {
                    throw ValidationException::withMessages(['row' => "unknown employee {$code}"]);
                }
                if ($date === false || ! preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $in) || ($out !== '' && ! preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $out))) {
                    throw ValidationException::withMessages(['row' => 'date or time not valid']);
                }
                $day = date('Y-m-d', $date);
                Attendance::applyPunch($uid, "{$day} {$in}", 'in', 'import');
                if ($out !== '') {
                    Attendance::applyPunch($uid, "{$day} {$out}", 'out', 'import');
                }
                $ok++;
            } catch (ValidationException $e) {
                $report[] = "Line {$line}: " . collect($e->errors())->flatten()->first();
            }
        }
        AuditLog::record('action', 'attendance', null, "Imported attendance: {$ok} row(s), " . count($report) . ' rejected');

        return response()->json(['imported' => $ok, 'rejected' => count($report), 'errors' => array_slice($report, 0, 50)]);
    }

    public function process(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->hr($ctx, 'edit-attendance-records');
        $from = (string) $request->input('from', now()->subDay()->toDateString());
        $to = (string) $request->input('to', $from);
        if (! strtotime($from) || ! strtotime($to) || $to < $from || (strtotime($to) - strtotime($from)) / 86400 > 62 || $to > now()->toDateString()) {
            throw ValidationException::withMessages(['from' => 'Choose up to 62 days, not in the future.']);
        }
        $totals = [];
        for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) {
            foreach (Attendance::processDay((int) $ctx->companyId, date('Y-m-d', $d)) as $k => $n) {
                $totals[$k] = ($totals[$k] ?? 0) + $n;
            }
        }
        AuditLog::record('action', 'attendance', null, "Attendance processed {$from} to {$to}", $totals);

        return response()->json(['from' => $from, 'to' => $to, 'totals' => $totals]);
    }

    public function summary(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $date = (string) $request->query('date', now()->toDateString());

        return response()->json(Attendance::summary($ctx, strtotime($date) ? date('Y-m-d', strtotime($date)) : now()->toDateString()));
    }

    public function calendar(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $uid = ctype_digit((string) $request->query('employeeUserId', '')) ? (int) $request->query('employeeUserId') : (int) $ctx->user->id;

        return response()->json(Attendance::calendar($ctx, $uid, $this->month($request)));
    }

    public function teamCalendar(Request $request): JsonResponse
    {
        return response()->json(Attendance::teamCalendar($this->ctx($request), $this->month($request)));
    }

    public function rosterBulk(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->hr($ctx, 'edit-shifts');
        $engine = new ModuleEngine($ctx, 'shiftRosters', ModuleRegistry::get('shiftRosters'));
        $shift = $engine->resolveRef(\App\Api\F::ref('shifts', 'shift_id', 'r.name', false), (string) $request->input('shift', ''), 'shift');
        $from = (string) $request->input('from');
        $to = (string) $request->input('to', $from);
        if (! strtotime($from) || ! strtotime($to) || $to < $from || (strtotime($to) - strtotime($from)) / 86400 > 92) {
            throw ValidationException::withMessages(['from' => 'Choose a date range of up to 93 days.']);
        }
        $allowed = Attendance::scopeUsers($ctx);
        $ids = array_values(array_intersect(array_map('intval', (array) $request->input('employees', [])), $allowed));
        if (! $ids) {
            throw ValidationException::withMessages(['employees' => 'Choose at least one employee you manage.']);
        }
        $weekdaysOnly = filter_var($request->input('weekdaysOnly', false), FILTER_VALIDATE_BOOLEAN);
        $n = 0;
        for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) {
            $date = date('Y-m-d', $d);
            Attendance::assertOpen((int) $ctx->companyId, $date, 'from');
            if ($weekdaysOnly && (int) date('N', $d) >= 6) {
                continue;
            }
            foreach ($ids as $uid) {
                DB::table('shift_rosters')->updateOrInsert(['employee_id' => $uid, 'roster_date' => $date],
                    ['shift_id' => $shift, 'company_id' => $ctx->companyId, 'created_by' => $ctx->user->id, 'updated_at' => now(), 'created_at' => now()]);
                $n++;
            }
        }
        AuditLog::record('action', 'shiftRosters', null, "Rostered {$n} employee-day(s) {$from} to {$to}");

        return response()->json(['rostered' => $n]);
    }
}
