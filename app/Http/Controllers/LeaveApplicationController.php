<?php

namespace App\Http\Controllers;

use App\Models\LeaveApplication;
use App\Models\LeaveType;
use App\Models\LeavePolicy;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

class LeaveApplicationController extends Controller
{
    public function index(Request $request)
    {
        $query = LeaveApplication::withPermissionCheck()
            ->with(['employee', 'leaveType', 'leavePolicy', 'approver', 'creator']);

        // Handle search
        if ($request->has('search') && !empty($request->search)) {
            $query->where(function ($q) use ($request) {
                $q->where('reason', 'ilike', '%' . $request->search . '%')
                    ->orWhereHas('employee', function ($subQ) use ($request) {
                        $subQ->where('name', 'ilike', '%' . $request->search . '%');
                    })
                    ->orWhereHas('leaveType', function ($subQ) use ($request) {
                        $subQ->where('name', 'ilike', '%' . $request->search . '%');
                    });
            });
        }

        // Handle employee filter
        if ($request->has('employee_id') && !empty($request->employee_id) && $request->employee_id !== 'all') {
            $query->where('employee_id', $request->employee_id);
        }

        // Handle leave type filter
        if ($request->has('leave_type_id') && !empty($request->leave_type_id) && $request->leave_type_id !== 'all') {
            $query->where('leave_type_id', $request->leave_type_id);
        }

        // Handle status filter
        if ($request->has('status') && !empty($request->status) && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        // Handle sorting
        if ($request->has('sort_field') && !empty($request->sort_field)) {
            $query->orderBy($request->sort_field, $request->sort_direction ?? 'asc');
        } else {
            $query->orderBy('id', 'desc');
        }

        $leaveApplications = $query->paginate($request->per_page ?? 10);

        // Get employees for filter dropdown
        // $employees = User::where('type', 'employee')
        //     ->whereIn('created_by', getCompanyAndUsersId())
        //     ->get(['id', 'name']);

         // Get employees for filter dropdown
        $employee = Auth::user();
        
        if($employee->type == 'company'){
             $employees = User::where('type', 'employee')
            ->whereIn('created_by', getCompanyAndUsersId())
            ->get(['id', 'name']);
        }else{
             $employees = User::where('type', 'employee')->where('id',$employee->id)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->get(['id', 'name']);
        }
        // dd($employees);

        // Get leave types for filter dropdown
        $leaveTypes = LeaveType::whereIn('created_by', getCompanyAndUsersId())
            ->where('status', 'active')
            ->get(['id', 'name', 'color']);

        return Inertia::render('hr/leave-applications/index', [
            'leaveApplications' => $leaveApplications,
            'employees' => $employees,
            'leaveTypes' => $leaveTypes,
            'filters' => $request->all(['search', 'employee_id', 'leave_type_id', 'status', 'sort_field', 'sort_direction', 'per_page']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:users,id',
            'leave_type_id' => 'required|exists:leave_types,id',
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'required|date|after_or_equal:start_date',
            'reason' => 'required|string',
            'attachment' => 'nullable|string',
            'half_day' => 'nullable',
        ]);

        $validated['created_by'] = creatorId();

        // Calculate total days
        $startDate = Carbon::parse($validated['start_date']);
        $endDate = Carbon::parse($validated['end_date']);
        $halfDay = $request->half_day;
       if ($startDate->equalTo($endDate)) {

            $validated['total_days'] = ($halfDay == 1) ? 0.5 : 1;

        } else {

            $days = $startDate->diffInDays($endDate) + 1;
             if ($halfDay == 1) {
                $days -= 0.5;
            }

            $validated['total_days'] = $days;
        }

        

        // Get leave policy for this leave type
        $leavePolicy = LeavePolicy::where('leave_type_id', $validated['leave_type_id'])
            ->whereIn('created_by', getCompanyAndUsersId())
            ->where('status', 'active')
            ->first();

        if (!$leavePolicy) {
            return redirect()->back()->with('error', __('No active policy found for selected leave type.'));
        }

      
        $validated['leave_policy_id'] = $leavePolicy->id;

        // Validate days per application
        if ($validated['total_days'] < $leavePolicy->min_days_per_application || 
            $validated['total_days'] > $leavePolicy->max_days_per_application) {
            return redirect()->back()->with('error', 
                __('Leave days must be between :min and :max days.', [
                    'min' => $leavePolicy->min_days_per_application,
                    'max' => $leavePolicy->max_days_per_application
                ])
            );
        }

        // Check if employee has enough leave balance
        $currentYear = now()->year;
        $leaveBalance = \App\Models\LeaveBalance::where('employee_id', $validated['employee_id'])
            ->where('leave_type_id', $validated['leave_type_id'])
            ->where('year', $currentYear)
            ->first();

        if (!$leaveBalance) {
            // Create initial balance if doesn't exist
            $leaveBalance = \App\Models\LeaveBalance::create([
                'employee_id' => $validated['employee_id'],
                'leave_type_id' => $validated['leave_type_id'],
                'leave_policy_id' => $leavePolicy->id,
                'year' => $currentYear,
                'allocated_days' => $leavePolicy->max_days_per_year ?? 10,
                'used_days' => 0,
                'remaining_days' => $leavePolicy->max_days_per_year ?? 10,
                'created_by' => creatorId(),
            ]);
        }

        // Check if enough balance available
        if ($leaveBalance->remaining_days < $validated['total_days']) {
            return redirect()->back()->with('error', 
                __('Insufficient leave balance. Available: :available days, Requested: :requested days', [
                    'available' => $leaveBalance->remaining_days,
                    'requested' => $validated['total_days']
                ])
            );
        }

        // Handle attachment from media library
        if ($request->has('attachment')) {
            $validated['attachment'] = $request->attachment;
        }

        // Set status based on policy
        $validated['status'] = $leavePolicy->requires_approval ? 'pending' : 'approved';
     
        $leaveApplication = LeaveApplication::create($validated);

        


        // Create attendance records if auto-approved
        if ($validated['status'] === 'approved') {
            $leaveApplication->createAttendanceRecords();
        }


        Mail::send([], [], function ($message) use ($leaveApplication) {
             $createdbymail = User::where('id', $leaveApplication->employee->created_by)->first();
            $html = '
            <div style="font-family: Arial, sans-serif; background-color:#f9f9f9; padding:30px;">
                <div style="max-width: 480px; background:#ffffff; border-radius:8px; margin:0 auto; padding:25px; text-align:center; box-shadow:0 2px 8px rgba(0,0,0,0.1);">
                    <h2 style="color:#333; border-bottom:2px solid #007bff; display:inline-block; padding-bottom:4px;">Approve Leave Request</h2>

                    <p style="color:#555; margin-top:20px;">Requested By</p>
                    <h3 style="margin:5px 0; color:#000;">' . e($leaveApplication->employee->name) . '</h3>

                    <p style="color:#555;">for</p>
                    <h3 style="margin:5px 0; color:#000;">' . Carbon::parse($leaveApplication->start_date)->format('l, d F Y') . '</h3>
                    <p style="color:#777; font-size:14px;">' . ($leaveApplication->total_days < 1 ? 'Hald Day' : 'day')  .  ($leaveApplication->total_days > 1 ? 's' : '') . ' of ' . e($leaveApplication->leaveType->name) . ($leaveApplication->total_days < 1 ? 'for Hald Day' : 'for leave') .' </p>

                    <p style="margin-top:20px; color:#555;">Requested On</p>
                    <p style="color:#000; font-weight:500;">' . Carbon::parse($leaveApplication->created_at)->format('d M Y') . '</p>

                    <p style="margin-top:20px; font-weight:bold; color:#333;">REASON</p>
                    <p style="color:#555;">' . (!empty($leaveApplication->reason) ? e($leaveApplication->reason) : 'Not specified') . '</p>

                    <a href="' . route('hr.leave-applications.index') . '" 
                        style="display:inline-block; margin-top:15px; background-color:#007bff; color:#fff; padding:12px 25px !important; border-radius:5px; text-decoration:none; border-radius:6px; font-weight:bold;">
                        Take Action
                    </a>

                    <p style="margin-top:30px; color:#555;">
                Regards,<br><strong>' . e($createdbymail->name) . '</strong>
            </p>
                </div>
            </div>
            ';

           
            $message->from($leaveApplication->employee->email, ' Employee');
            $message->to($createdbymail->email)
                    ->subject($leaveApplication->employee->name . ' has requested for leave')
                    ->html($html);
        });

        return redirect()->back()->with('success', __('Leave application created successfully.'));
    }

    public function update(Request $request, $leaveApplicationId)
    {
        $leaveApplication = LeaveApplication::where('id', $leaveApplicationId)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->first();

        if ($leaveApplication) {
            try {
                $validated = $request->validate([
                    'employee_id' => 'required|exists:users,id',
                    'leave_type_id' => 'required|exists:leave_types,id',
                    'start_date' => 'required|date',
                    'end_date' => 'required|date|after_or_equal:start_date',
                    'reason' => 'required|string',
                    'attachment' => 'nullable|string',
                    'half_day' => 'nullable',   // <-- added
                ]);

                // Calculate total days
                $startDate = Carbon::parse($validated['start_date']);
                $endDate = Carbon::parse($validated['end_date']);

                $halfDay = $request->half_day;

                if ($startDate->equalTo($endDate)) {
                    $validated['total_days'] = ($halfDay == 1) ? 0.5 : 1;
                } else {
                    $days = $startDate->diffInDays($endDate) + 1;
                    if ($halfDay == 1) {
                        $days -= 0.5;
                    }
                    $validated['total_days'] = $days;
                }
                $validated['total_days'] = $startDate->diffInDays($endDate) + 1;

                // Get leave policy
                $leavePolicy = LeavePolicy::where('leave_type_id', $validated['leave_type_id'])
                    ->whereIn('created_by', getCompanyAndUsersId())
                    ->where('status', 'active')
                    ->first();

                if (!$leavePolicy) {
                    return redirect()->back()->with('error', __('No active policy found for selected leave type.'));
                }

                $validated['leave_policy_id'] = $leavePolicy->id;

                // Handle attachment from media library
                if ($request->has('attachment')) {
                    $validated['attachment'] = $request->attachment;
                }

                $leaveApplication->update($validated);
               
                Mail::send([], [], function ($message) use ($leaveApplication) {
                    $createdbymail = User::where('id', $leaveApplication->employee->created_by)->first();
                    $html = '
                    <div style="font-family: Arial, sans-serif; background-color:#f9f9f9; padding:30px;">
                        <div style="max-width: 480px; background:#ffffff; border-radius:8px; margin:0 auto; padding:25px; text-align:center; box-shadow:0 2px 8px rgba(0,0,0,0.1);">
                            <h2 style="color:#333; border-bottom:2px solid #007bff; display:inline-block; padding-bottom:4px;">Approve Leave Request</h2>

                            <p style="color:#555; margin-top:20px;">Requested By</p>
                            <h3 style="margin:5px 0; color:#000;">' . e($leaveApplication->employee->name) . '</h3>

                            <p style="color:#555;">for</p>
                            <h3 style="margin:5px 0; color:#000;">' . Carbon::parse($leaveApplication->start_date)->format('l, d F Y') . '</h3>
                            <p style="color:#777; font-size:14px;">' . ($leaveApplication->total_days < 1 ? 'Hald Day' : 'day')  .  ($leaveApplication->total_days > 1 ? 's' : '') . ' of ' . e($leaveApplication->leaveType->name) . ($leaveApplication->total_days < 1 ? 'for Hald Day' : 'for leave') .' </p>

                            <p style="margin-top:20px; color:#555;">Requested On</p>
                            <p style="color:#000; font-weight:500;">' . Carbon::parse($leaveApplication->created_at)->format('d M Y') . '</p>

                            <p style="margin-top:20px; font-weight:bold; color:#333;">REASON</p>
                            <p style="color:#555;">' . (!empty($leaveApplication->reason) ? e($leaveApplication->reason) : 'Not specified') . '</p>

                           <a href="' . route('hr.leave-applications.index') . '" 
                                style="display:inline-block; margin-top:15px; background-color:#007bff; color:#fff; padding:12px 25px !important; border-radius:5px; text-decoration:none; border-radius:6px; font-weight:bold;">
                                Take Action
                            </a>

                            <p style="margin-top:30px; color:#555;">
                Regards,<br><strong>' . e($createdbymail->name) . '</strong>
            </p>
                        </div>
                    </div>
                    ';
                    
                    $message->from($leaveApplication->employee->email, ' Employee');
                    $message->to($createdbymail->email)
                            ->subject($leaveApplication->employee->name . ' has requested for leave')
                            ->html($html);
                });

                return redirect()->back()->with('success', __('Leave application updated successfully'));
            } catch (\Exception $e) {
                return redirect()->back()->with('error', $e->getMessage() ?: __('Failed to update leave application'));
            }
        } else {
            return redirect()->back()->with('error', __('Leave application Not Found.'));
        }
    }

    public function destroy($leaveApplicationId)
    {
        $leaveApplication = LeaveApplication::where('id', $leaveApplicationId)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->first();

        if ($leaveApplication) {
            try {
                $leaveApplication->delete();
                return redirect()->back()->with('success', __('Leave application deleted successfully'));
            } catch (\Exception $e) {
                return redirect()->back()->with('error', $e->getMessage() ?: __('Failed to delete leave application'));
            }
        } else {
            return redirect()->back()->with('error', __('Leave application Not Found.'));
        }
    }

    public function updateStatus(Request $request, $leaveApplicationId)
    {
        $validated = $request->validate([
            'status' => 'required|in:approved,rejected',
            'manager_comments' => 'nullable|string',
        ]);

        $leaveApplication = LeaveApplication::where('id', $leaveApplicationId)
            ->whereIn('created_by', getCompanyAndUsersId())
            ->first();

        if ($leaveApplication) {
            try {
                $leaveApplication->update([
                    'status' => $validated['status'],
                    'manager_comments' => $validated['manager_comments'],
                    'approved_by' => Auth::id(),
                    'approved_at' => now(),
                ]);

                // Create attendance records if approved
                if ($validated['status'] === 'approved') {
                    // Double-check balance before final approval
                    $currentYear = now()->year;
                    $leaveBalance = \App\Models\LeaveBalance::where('employee_id', $leaveApplication->employee_id)
                        ->where('leave_type_id', $leaveApplication->leave_type_id)
                        ->where('year', $currentYear)
                        ->first();

                    if ($leaveBalance && $leaveBalance->remaining_days < $leaveApplication->total_days) {
                        return redirect()->back()->with('error', 
                            __('Cannot approve: Insufficient leave balance. Available: :available days, Required: :required days', [
                                'available' => $leaveBalance->remaining_days,
                                'required' => $leaveApplication->total_days
                            ])
                        );
                    }

                    $leaveApplication->createAttendanceRecords();
                }

                if ($validated['status'] === 'rejected') {
                    Mail::send([], [], function ($message) use ($leaveApplication, $validated) {
                    $status = ucfirst($validated['status']);
                    $comments = !empty($validated['manager_comments']) ? e($validated['manager_comments']) : 'No additional comments provided.';
                    $createdbymail = User::where('id', $leaveApplication->employee->created_by)->first();

                    $html = '
                    <div style="font-family: Arial, sans-serif; background-color:#f9f9f9; padding:30px;">
                        <div style="max-width: 480px; background:#ffffff; border-radius:8px; margin:0 auto; padding:25px; text-align:center; box-shadow:0 2px 8px rgba(0,0,0,0.1);">
                            
                            <h2 style="color:#333; border-bottom:2px solid #007bff; display:inline-block; padding-bottom:4px;">
                                Leave Request ' . $status . '
                            </h2>

                            <p style="color:#555; margin-top:20px;">Hi <strong>' . e($leaveApplication->employee->name) . '</strong>,</p>
                            <p style="color:#555; margin-top:10px;">
                                Your leave request has been <strong style="color:' . ($status == 'Approved' ? '#28a745' : ($status == 'Rejected' ? '#dc3545' : '#ffc107')) . ';">' . $status . '</strong>.
                            </p>

                            <div style="margin:20px 0; text-align:left;">
                                <p style="color:#333; font-weight:bold;">Leave Request Details</p>
                                <hr style="border:none; border-top:1px solid #ddd;">
                                
                                <p style="margin:6px 0; color:#555;"><strong>Start Date:</strong> ' . Carbon::parse($leaveApplication->start_date)->format('l, d F Y') . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>End Date:</strong> ' . Carbon::parse($leaveApplication->end_date)->format('l, d F Y') . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>Duration:</strong> ' . $leaveApplication->total_days . ' day' . ($leaveApplication->total_days > 1 ? 's' : '') . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>Leave Type:</strong> ' . e($leaveApplication->leaveType->name) . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>Rejected By:</strong> ' . e($leaveApplication->approver->name ?? 'HR Department') . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>Manager Comments:</strong> ' . $comments . '</p>
                            </div>

                            <a href="' . route('hr.leave-applications.index') . '"
                                 style="display:inline-block; margin-top:15px; background-color:#007bff; color:#fff; padding:12px 25px !important; border-radius:5px; text-decoration:none; border-radius:6px; font-weight:bold;">
                                View Details
                            </a>

                            <p style="margin-top:30px; color:#555;">
                Regards,<br><strong>' . e($createdbymail->name) . '</strong>
            </p>
                        </div>
                    </div>
                    ';
                   
                    $message->from('no-reply@test.careercreedhrms.com', $leaveApplication->approver->name)

                    // Hide real approver email — but allow replies to go to them
                    ->replyTo($leaveApplication->approver->email)

                    ->to($leaveApplication->employee->email)
                    ->subject(ucfirst($leaveApplication->employee->name) . ' | Leave Request | ' . $status)
                    ->html($html);

                    // $message->from(
                    //     $leaveApplication->approver->email ?? 'no-reply@test.careercreedhrms.com',
                    //     $leaveApplication->approver->name ?? 'Test HR'
                    // )
                    // ->to($leaveApplication->employee->email)
                    // ->subject('Leave Request ' . $status)
                    // ->html($html);
                });

                }else{

                    Mail::send([], [], function ($message) use ($leaveApplication, $validated) {
                    $status = ucfirst($validated['status']);
                    $comments = !empty($validated['manager_comments']) ? e($validated['manager_comments']) : 'No additional comments provided.';
                        $createdbymail = User::where('id', $leaveApplication->employee->created_by)->first();
                    $html = '
                    <div style="font-family: Arial, sans-serif; background-color:#f9f9f9; padding:30px;">
                        <div style="max-width: 480px; background:#ffffff; border-radius:8px; margin:0 auto; padding:25px; text-align:center; box-shadow:0 2px 8px rgba(0,0,0,0.1);">
                            
                            <h2 style="color:#333; border-bottom:2px solid #007bff; display:inline-block; padding-bottom:4px;">
                                Leave Request ' . $status . '
                            </h2>

                            <p style="color:#555; margin-top:20px;">Hi <strong>' . e($leaveApplication->employee->name) . '</strong>,</p>
                            <p style="color:#555; margin-top:10px;">
                                Your leave request has been <strong style="color:' . ($status == 'Approved' ? '#28a745' : ($status == 'Rejected' ? '#dc3545' : '#ffc107')) . ';">' . $status . '</strong>.
                            </p>

                            <div style="margin:20px 0; text-align:left;">
                                <p style="color:#333; font-weight:bold;">Leave Request Details</p>
                                <hr style="border:none; border-top:1px solid #ddd;">
                                
                                <p style="margin:6px 0; color:#555;"><strong>Start Date:</strong> ' . Carbon::parse($leaveApplication->start_date)->format('l, d F Y') . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>End Date:</strong> ' . Carbon::parse($leaveApplication->end_date)->format('l, d F Y') . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>Duration:</strong> ' . $leaveApplication->total_days . ' day' . ($leaveApplication->total_days > 1 ? 's' : '') . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>Leave Type:</strong> ' . e($leaveApplication->leaveType->name) . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>Approved By:</strong> ' . e($leaveApplication->approver->name ?? 'HR Department') . '</p>
                                <p style="margin:6px 0; color:#555;"><strong>Manager Comments:</strong> ' . $comments . '</p>
                            </div>

                            <a href="' . route('hr.leave-applications.index') . '"
                                 style="display:inline-block; margin-top:15px; background-color:#007bff; color:#fff; padding:12px 25px !important; border-radius:5px; text-decoration:none; border-radius:6px; font-weight:bold;">
                                View Details
                            </a>

                            <p style="margin-top:30px; color:#555;">
                Regards,<br><strong>' . e($createdbymail->name) . '</strong>
            </p>
                        </div>
                    </div>
                    ';

                    $message->from('no-reply@test.careercreedhrms.com', $leaveApplication->approver->name)
                    // Hide real approver email — but allow replies to go to them
                    ->replyTo($leaveApplication->approver->email ?? 'hr@test.careercreedhrms.com')

                    ->to($leaveApplication->employee->email)
                     ->subject(ucfirst($leaveApplication->employee->name) . ' | Leave Request | ' . $status)
                    ->html($html);
                    // $message->from(
                    //     $leaveApplication->approver->email ?? 'no-reply@test.careercreedhrms.com',
                    //     $leaveApplication->approver->name ?? 'Test HR'
                    // )
                    // ->to($leaveApplication->employee->email)
                    // ->subject('Leave Request ' . $status)
                    // ->html($html);
                });

                   
                }

                 

                return redirect()->back()->with('success', __('Leave application status updated successfully'));
            } catch (\Exception $e) {
                return redirect()->back()->with('error', $e->getMessage() ?: __('Failed to update leave application status'));
            }
        } else {
            return redirect()->back()->with('error', __('Leave application Not Found.'));
        }
    }
}