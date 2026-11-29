<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceRegularization extends BaseModel
{
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'attendance_record_id',
        'date',
        'requested_clock_in',
        'requested_clock_out',
        'original_clock_in',
        'original_clock_out',
        'reason',
        'status',
        'manager_comments',
        'approved_by',
        'approved_at',
        'created_by'
    ];

    protected $casts = [
        'date' => 'date',
        'approved_at' => 'datetime',
    ];

    /**
     * Get the employee.
     */
    public function employee()
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    /**
     * Get the attendance record.
     */
    public function attendanceRecord()
    {
        return $this->belongsTo(AttendanceRecord::class);
    }

    /**
     * Get the manager who approved/rejected.
     */
    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Get the user who created the regularization.
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Apply approved regularization to attendance record.
     */
    public function applyToAttendanceRecord()
    {
        if ($this->status === 'approved' && $this->attendanceRecord) {
            // Update the attendance record with requested times (calculateTotalHours() reads the saved values)
            $record = $this->attendanceRecord;
            $record->update([
                'clock_in' => $this->requested_clock_in,
                'clock_out' => $this->requested_clock_out,
            ]);

            // Process complete attendance calculation with shift and policy
            $record->processAttendance();

            // QA M6-B1: processAttendance() only re-derives the status while clock_in/out are dirty, which
            // update() already cleared — so an absent day stayed absent. Derive it from the hours here.
            $record->refresh();
            if (! $record->is_holiday && ! in_array($record->status, ['on_leave', 'holiday'], true)) {
                $standard = ($record->shift && $record->shift->working_hours > 0) ? (float) $record->shift->working_hours : 8.0;
                $hours = (float) $record->total_hours;
                $record->status = $hours >= $standard / 2 ? 'present' : ($hours > 0 ? 'half_day' : 'absent');
                $record->is_absent = $record->status === 'absent';
                $record->save();
            }
        }
    }
}