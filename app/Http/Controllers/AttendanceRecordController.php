<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\Shift;
use App\Models\AttendancePolicy;
use App\Models\User;
use App\Services\MapGeocodingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Carbon\Carbon;

class AttendanceRecordController extends Controller
{
    private function locationValidationRules(string $prefix): array
    {
        return [
            "{$prefix}_latitude" => 'nullable|numeric|between:-90,90',
            "{$prefix}_longitude" => 'nullable|numeric|between:-180,180',
            "{$prefix}_address" => 'nullable|string|max:1000',
            "{$prefix}_location" => 'nullable|string|max:1000',
        ];
    }

    private function resolveLocationAddress(?float $latitude, ?float $longitude, ?string $address, ?string $location): ?string
    {
        if (! empty($location)) {
            return $location;
        }

        if (! empty($address)) {
            return $address;
        }

        if ($latitude === null || $longitude === null) {
            return null;
        }

        return app(MapGeocodingService::class)->reverseGeocode($latitude, $longitude);
    }

    private function buildClockInLocationData(Request $request): array
    {
        $latitude = $request->filled('clock_in_latitude') ? (float) $request->clock_in_latitude : null;
        $longitude = $request->filled('clock_in_longitude') ? (float) $request->clock_in_longitude : null;

        if ($latitude === null || $longitude === null) {
            return [];
        }

        return [
            'clock_in_latitude' => $latitude,
            'clock_in_longitude' => $longitude,
            'clock_in_location' => $this->resolveLocationAddress(
                $latitude,
                $longitude,
                $request->input('clock_in_address'),
                $request->input('clock_in_location')
            ),
        ];
    }

    private function buildClockOutLocationData(Request $request): array
    {
        $latitude = $request->filled('clock_out_latitude') ? (float) $request->clock_out_latitude : null;
        $longitude = $request->filled('clock_out_longitude') ? (float) $request->clock_out_longitude : null;

        if ($latitude === null || $longitude === null) {
            return [];
        }

        return [
            'clock_out_latitude' => $latitude,
            'clock_out_longitude' => $longitude,
            'clock_out_location' => $this->resolveLocationAddress(
                $latitude,
                $longitude,
                $request->input('clock_out_address'),
                $request->input('clock_out_location')
            ),
        ];
    }

    public function index(Request $request)
    {
        $query = AttendanceRecord::withPermissionCheck()
            ->with(['employee', 'shift', 'attendancePolicy', 'creator']);

        // Handle search
        if ($request->has('search') && !empty($request->search)) {
            $query->where(function ($q) use ($request) {
                $q->whereHas('employee', function ($subQ) use ($request) {
                    $subQ->where('name', 'ilike', '%' . $request->search . '%');
                });
            });
        }

        // Handle employee filter
        if ($request->has('employee_id') && !empty($request->employee_id) && $request->employee_id !== 'all') {
            $query->where('employee_id', $request->employee_id);
        }

        // Handle status filter
        if ($request->has('status') && !empty($request->status) && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        // Handle date range filter
        if ($request->has('date_from') && !empty($request->date_from)) {
            $query->where('date', '>=', $request->date_from);
        }
        if ($request->has('date_to') && !empty($request->date_to)) {
            $query->where('date', '<=', $request->date_to);
        }

        // Handle sorting
        if ($request->has('sort_field') && !empty($request->sort_field)) {
            $query->orderBy($request->sort_field, $request->sort_direction ?? 'asc');
        } else {
            $query->orderBy('id', 'desc');
        }

        $attendanceRecords = $query->paginate($request->per_page ?? 10);

        // Add leave type / WFH info for attendance records
        $attendanceRecords->getCollection()->transform(function ($record) {
            if ($record->status === 'on_leave') {
                $leaveApplication = \App\Models\LeaveApplication::where('employee_id', $record->employee_id)
                    ->whereDate('start_date', '<=', $record->date)
                    ->whereDate('end_date', '>=', $record->date)
                    ->where('status', 'approved')
                    ->with('leaveType')
                    ->first();

                $record->leave_type = $leaveApplication?->leaveType;
            }

            $wfhApplication = \App\Models\WFHApplication::where('employee_id', $record->employee_id)
                ->whereDate('start_date', '<=', $record->date)
                ->whereDate('end_date', '>=', $record->date)
                ->where('status', 'approved')
                ->first();

            if ($wfhApplication) {
                $record->wfh_application = $wfhApplication;
                $record->is_wfh = true;
            } elseif ($record->is_wfh || $record->status === 'wfh') {
                $record->wfh_application = \App\Models\WFHApplication::where('employee_id', $record->employee_id)
                    ->whereDate('start_date', '<=', $record->date)
                    ->whereDate('end_date', '>=', $record->date)
                    ->where('status', 'approved')
                    ->first();
            }

            return $record;
        });

        // Get employees for filter dropdown
        $employees = User::where('type', 'employee')
            ->whereIn('created_by', getCompanyAndUsersId())
            ->get(['id', 'name']);

        return Inertia::render('hr/attendance-records/index', [
            'attendanceRecords' => $attendanceRecords,
            'employees' => $employees,
            'filters' => $request->all(['search', 'employee_id', 'status', 'date_from', 'date_to', 'sort_field', 'sort_direction', 'per_page']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:users,id',
            'date' => 'required|date',
            'clock_in' => 'nullable|date_format:H:i',
            'clock_out' => 'nullable|date_format:H:i',
            'break_hours' => 'nullable|numeric|min:0',
            'is_holiday' => 'boolean',
            'status' => 'required|in:present,absent,half_day,on_leave,holiday,wfh',
            'notes' => 'nullable|string',
        ]);

        // Get employee with shift and policy
        $employee = \App\Models\Employee::where('user_id', $validated['employee_id'])->first();

        // Use employee's assigned shift and policy, or get defaults
        $shift = $employee && $employee->shift_id ?
            Shift::find($employee->shift_id) :
            Shift::whereIn('created_by', getCompanyAndUsersId())->where('status', 'active')->first();

        $policy = $employee && $employee->attendance_policy_id ?
            AttendancePolicy::find($employee->attendance_policy_id) :
            AttendancePolicy::whereIn('created_by', getCompanyAndUsersId())->where('status', 'active')->first();

        $validated['shift_id'] = $shift?->id;
        $validated['attendance_policy_id'] = $policy?->id;
        $validated['created_by'] = creatorId();
        $validated['is_holiday'] = $validated['is_holiday'] ?? false;
        $validated['break_hours'] = $validated['break_hours'] ?? 0;

        // Check if record already exists
        $exists = AttendanceRecord::where('employee_id', $validated['employee_id'])
            ->where('date', $validated['date'])
            ->whereIn('created_by', getCompanyAndUsersId())
            ->exists();

        if ($exists) {
            return redirect()->back()->with('error', __('Attendance record already exists for this employee and date.'));
        }

        // Set weekend flag
        $validated['is_weekend'] = Carbon::parse($validated['date'])->isWeekend();

        $record = AttendanceRecord::create($validated);

        // Process complete attendance calculation
        $record->fresh(); // Reload to get relationships
        $record->processAttendance();

        return redirect()->back()->with('success', __('Attendance record created successfully.'));
    }

    public function update(Request $request, $attendanceRecordId)
    {
        $attendanceRecord = AttendanceRecord::where('id', $attendanceRecordId)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->first();

        if ($attendanceRecord) {
            try {
                $validated = $request->validate([
                    'employee_id' => 'required|exists:users,id',
                    'date' => 'required|date',
                    'clock_in' => 'nullable|date_format:H:i',
                    'clock_out' => 'nullable|date_format:H:i',
                    'break_hours' => 'nullable|numeric|min:0',
                    'is_holiday' => 'boolean',
                    'status' => 'required|in:present,absent,half_day,on_leave,holiday,wfh',
                    'notes' => 'nullable|string',
                ]);

                // Check if employee or date changed and if duplicate exists
                if ($attendanceRecord->employee_id != $validated['employee_id'] || $attendanceRecord->date != $validated['date']) {
                    $exists = AttendanceRecord::where('employee_id', $validated['employee_id'])
                        ->where('date', $validated['date'])
                        ->where('id', '!=', $attendanceRecordId)
                        ->exists();

                    if ($exists) {
                        return redirect()->back()->with('error', __('Attendance record already exists for this employee and date.'));
                    }
                }

                // Get employee with shift and policy
                $employee = \App\Models\Employee::where('user_id', $validated['employee_id'])->first();
                
                // Use employee's assigned shift and policy, or get defaults
                $shift = $employee && $employee->shift_id ? 
                    Shift::find($employee->shift_id) : 
                    Shift::whereIn('created_by', getCompanyAndUsersId())->where('status', 'active')->first();
                    
                $policy = $employee && $employee->attendance_policy_id ? 
                    AttendancePolicy::find($employee->attendance_policy_id) : 
                    AttendancePolicy::whereIn('created_by', getCompanyAndUsersId())->where('status', 'active')->first();

                $validated['shift_id'] = $shift?->id;
                $validated['attendance_policy_id'] = $policy?->id;

                // Set weekend flag
                $validated['is_weekend'] = Carbon::parse($validated['date'])->isWeekend();

                $attendanceRecord->update($validated);

                // Process complete attendance calculation
                $attendanceRecord->fresh(); // Reload to get relationships
                $attendanceRecord->processAttendance();

                return redirect()->back()->with('success', __('Attendance record updated successfully'));
            } catch (\Exception $e) {
                return redirect()->back()->with('error', $e->getMessage() ?: __('Failed to update attendance record'));
            }
        } else {
            return redirect()->back()->with('error', __('Attendance record Not Found.'));
        }
    }

    public function destroy($attendanceRecordId)
    {
        $attendanceRecord = AttendanceRecord::where('id', $attendanceRecordId)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->first();

        if ($attendanceRecord) {
            try {
                $attendanceRecord->delete();
                return redirect()->back()->with('success', __('Attendance record deleted successfully'));
            } catch (\Exception $e) {
                return redirect()->back()->with('error', $e->getMessage() ?: __('Failed to delete attendance record'));
            }
        } else {
            return redirect()->back()->with('error', __('Attendance record Not Found.'));
        }
    }

    public function clockIn(Request $request)
    {
        try {
            $validated = $request->validate(array_merge([
                'employee_id' => 'required|exists:users,id',
            ], $this->locationValidationRules('clock_in')));

            $today = Carbon::today();
            $now = Carbon::now();            

            // Check if already clocked in today
            $existingRecord = AttendanceRecord::where('employee_id', $validated['employee_id'])
            ->where('date', $today)
            ->first();
            
            if ($existingRecord && $existingRecord->status === 'on_leave') {
                return redirect()->back()->with('error', __('You are on leave today and cannot clock in.'));
            }

            if ($existingRecord && $existingRecord->clock_in) {
                return redirect()->back()->with('error', __('Already clocked in today.'));
            }

            // Get employee with shift and policy
            $employee = \App\Models\Employee::where('user_id', $validated['employee_id'])->first();
            
            if (!$employee) {
                return redirect()->back()->with('error', __('Employee profile not found.'));
            }

            // Use employee's assigned shift and policy, or get defaults
            $shift = $employee->shift_id ?
                Shift::find($employee->shift_id) :
                Shift::whereIn('created_by', getCompanyAndUsersId())->where('status', 'active')->first();

            $policy = $employee->attendance_policy_id ?
                AttendancePolicy::find($employee->attendance_policy_id) :
                AttendancePolicy::whereIn('created_by', getCompanyAndUsersId())->where('status', 'active')->first();


            if (!$shift || !$policy) {
                return redirect()->back()->with('error', __('No active shift or attendance policy found. Please contact HR.'));
            }

            if ($existingRecord) {
                $updateData = [
                    'clock_in' => $now->format('H:i:s'),
                    'shift_id' => $shift->id,
                    'attendance_policy_id' => $policy->id,
                ];

                $isWfhDay = \App\Models\WFHApplication::hasApprovedForDate($validated['employee_id'], $today);

                if ($isWfhDay || $existingRecord->is_wfh || $existingRecord->status === 'wfh') {
                    $updateData['is_wfh'] = true;
                    $updateData['status'] = 'wfh';
                    $updateData['notes'] = 'WFH';
                } else {
                    $updateData['status'] = 'present';
                }

                $updateData = array_merge($updateData, $this->buildClockInLocationData($request));

                $existingRecord->update($updateData);
                $record = $existingRecord->fresh(['shift', 'attendancePolicy']);
            } else {
                $isWfhDay = \App\Models\WFHApplication::hasApprovedForDate($validated['employee_id'], $today);

                $record = AttendanceRecord::create(array_merge([
                    'employee_id' => $validated['employee_id'],
                    'date' => $today,
                    'clock_in' => $now->format('H:i:s'),
                    'shift_id' => $shift->id,
                    'attendance_policy_id' => $policy->id,
                    'is_weekend' => $today->isWeekend(),
                    'is_wfh' => $isWfhDay,
                    'status' => $isWfhDay ? 'wfh' : 'present',
                    'notes' => $isWfhDay ? 'WFH' : null,
                    'created_by' => creatorId(),
                ], $this->buildClockInLocationData($request)));
            }

            // Check for late arrival if methods exist
            if (method_exists($record, 'checkLateArrival')) {
                $record->checkLateArrival();
                $record->save();
            }

            return redirect()->back()->with('success', __('Clocked in successfully.'));
        } catch (\Exception $e) {
            \Log::error('Clock in failed: ' . $e->getMessage());
            return redirect()->back()->with('error', __('Failed to clock in. Please try again.'));
        }
    }

    public function clockOut(Request $request)
    {
        try {
            $validated = $request->validate(array_merge([
                'employee_id' => 'required|exists:users,id',
            ], $this->locationValidationRules('clock_out')));

            $today = Carbon::today();
            $now = Carbon::now();

            $record = AttendanceRecord::where('employee_id', $validated['employee_id'])
                ->where('date', $today)
                ->first();

            if (!$record || !$record->clock_in) {
                return redirect()->back()->with('error', __('Must clock in first.'));
            }

            if ($record->clock_out) {
                return redirect()->back()->with('error', __('Already clocked out today.'));
            }

            $record->update(array_merge([
                'clock_out' => $now->format('H:i:s'),
            ], $this->buildClockOutLocationData($request)));

            $record = $record->fresh(['shift', 'attendancePolicy']);
            $record->syncWfhFromApplication();

            // Process complete attendance calculation if method exists
            if (method_exists($record, 'processAttendance')) {
                $record->processAttendance();
            }

            return redirect()->back()->with('success', __('Clocked out successfully.'));
        } catch (\Exception $e) {
            \Log::error('Clock out failed: ' . $e->getMessage());
            return redirect()->back()->with('error', __('Failed to clock out. Please try again.'));
        }
    }

    public function getTodayAttendance(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:users,id',
        ]);

        $today = Carbon::today();
        $attendance = AttendanceRecord::where('employee_id', $validated['employee_id'])
            ->where('date', $today)
            ->first();

        return Inertia::render('employee-dashboard', [
            'attendance' => $attendance
        ]);
    }
}
