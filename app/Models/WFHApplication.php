<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Carbon\Carbon;

class WFHApplication extends BaseModel
{
    use HasFactory;

    protected $table = 'wfh_application';

    /**
     * Permission module key (must match PermissionSeeder module name).
     */
    public function getPermissionModule(): string
    {
        return 'wfh_applications';
    }

    protected $fillable = [
        'employee_id',
        'start_date',
        'end_date',
        'total_days',
        'reason',
        'attachment',
        'status',
        'manager_comments',
        'approved_by',
        'approved_at',
        'created_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'approved_at' => 'datetime',
    ];

    public function employee()
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Create placeholder attendance rows for approved WFH days.
     * Employees must still clock in/out; hours are calculated on clock out.
     */
    public function createAttendanceRecords(): void
    {
        if ($this->status !== 'approved') {
            return;
        }

        $employee = Employee::where('user_id', $this->employee_id)->first();
        $shift = $employee?->shift_id
            ? Shift::find($employee->shift_id)
            : Shift::whereIn('created_by', getCompanyAndUsersId())->where('status', 'active')->first();
        $policy = $employee?->attendance_policy_id
            ? AttendancePolicy::find($employee->attendance_policy_id)
            : AttendancePolicy::whereIn('created_by', getCompanyAndUsersId())->where('status', 'active')->first();

        for ($date = $this->start_date->copy(); $date->lte($this->end_date); $date->addDay()) {
            if ($date->isWeekend()) {
                continue;
            }

            $existing = AttendanceRecord::where('employee_id', $this->employee_id)
                ->where('date', $date->format('Y-m-d'))
                ->first();

            if (!$existing) {
                AttendanceRecord::create([
                    'employee_id' => $this->employee_id,
                    'shift_id' => $shift?->id,
                    'attendance_policy_id' => $policy?->id,
                    'date' => $date->format('Y-m-d'),
                    'status' => 'wfh',
                    'is_wfh' => true,
                    'is_absent' => false,
                    'is_weekend' => $date->isWeekend(),
                    'total_hours' => 0,
                    'notes' => 'WFH',
                    'created_by' => $this->created_by,
                ]);
            } elseif ($existing->status !== 'on_leave') {
                $existing->update([
                    'status' => $existing->clock_in ? $existing->status : 'wfh',
                    'is_wfh' => true,
                    'notes' => 'WFH',
                    'shift_id' => $existing->shift_id ?? $shift?->id,
                    'attendance_policy_id' => $existing->attendance_policy_id ?? $policy?->id,
                ]);

                if ($existing->clock_in && $existing->clock_out) {
                    $existing->refresh();
                    $existing->processAttendance();
                }
            }
        }
    }

    /**
     * Remove WFH attendance placeholders when a request is rejected.
     */
    public function removeAttendanceRecords(): void
    {
        for ($date = $this->start_date->copy(); $date->lte($this->end_date); $date->addDay()) {
            $record = AttendanceRecord::where('employee_id', $this->employee_id)
                ->where('date', $date->format('Y-m-d'))
                ->where('is_wfh', true)
                ->first();

            if (!$record) {
                continue;
            }

            if (!$record->clock_in && !$record->clock_out && $record->status === 'wfh') {
                $record->delete();
                continue;
            }

            $record->update([
                'is_wfh' => false,
                'notes' => null,
            ]);

            if ($record->clock_in && $record->clock_out) {
                $record->processAttendance();
            } elseif (!$record->clock_in) {
                $record->update(['status' => 'absent', 'is_absent' => true]);
            }
        }
    }

    public static function hasApprovedForDate(int $employeeId, $date): bool
    {
        $dateStr = Carbon::parse($date)->toDateString();

        return static::where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $dateStr)
            ->whereDate('end_date', '>=', $dateStr)
            ->exists();
    }

    public static function findApprovedForDate(int $employeeId, $date): ?self
    {
        $dateStr = Carbon::parse($date)->toDateString();

        return static::where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $dateStr)
            ->whereDate('end_date', '>=', $dateStr)
            ->first();
    }

    public static function hasOverlap(int $employeeId, Carbon $startDate, Carbon $endDate, ?int $excludeId = null): bool
    {
        $start = $startDate->toDateString();
        $end = $endDate->toDateString();

        $query = static::where('employee_id', $employeeId)
            ->where('status', '!=', 'rejected')
            ->where(function ($q) use ($start, $end) {
                $q->where('start_date', '<=', $end)
                    ->where('end_date', '>=', $start);
            });

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        return $query->exists();
    }
}
