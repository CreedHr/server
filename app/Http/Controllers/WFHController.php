<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\WFHApplication;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

class WFHController extends Controller
{
    public function index(Request $request)
    {
        $query = WFHApplication::withPermissionCheck()
            ->with(['employee', 'approver', 'creator']);

        if ($request->has('search') && !empty($request->search)) {
            $query->where(function ($q) use ($request) {
                $q->where('reason', 'ilike', '%' . $request->search . '%')
                    ->orWhereHas('employee', function ($subQ) use ($request) {
                        $subQ->where('name', 'ilike', '%' . $request->search . '%');
                    });
            });
        }

        if ($request->has('employee_id') && !empty($request->employee_id) && $request->employee_id !== 'all') {
            $query->where('employee_id', $request->employee_id);
        }

        if ($request->has('status') && !empty($request->status) && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        if ($request->has('sort_field') && !empty($request->sort_field)) {
            $query->orderBy($request->sort_field, $request->sort_direction ?? 'asc');
        } else {
            $query->orderBy('id', 'desc');
        }

        $wfhApplications = $query->paginate($request->per_page ?? 10);

        $user = Auth::user();

        if ($user->type === 'company') {
            $employees = User::where('type', 'employee')
                ->whereIn('created_by', getCompanyAndUsersId())
                ->get(['id', 'name']);
        } else {
            $employees = User::where('type', 'employee')
                ->where('id', $user->id)
                ->whereIn('created_by', getCompanyAndUsersId())
                ->get(['id', 'name']);
        }

        return Inertia::render('hr/wfh/index', [
            'wfhApplications' => $wfhApplications,
            'employees' => $employees,
            'filters' => $request->all(['search', 'employee_id', 'status', 'sort_field', 'sort_direction', 'per_page']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:users,id',
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'required|date|after_or_equal:start_date',
            'reason' => 'required|string',
            'attachment' => 'nullable|string',
        ]);

        $startDate = Carbon::parse($validated['start_date']);
        $endDate = Carbon::parse($validated['end_date']);
        $validated['total_days'] = $startDate->diffInDays($endDate) + 1;
        $validated['created_by'] = creatorId();
        $validated['status'] = 'pending';

        if (WFHApplication::hasOverlap((int) $validated['employee_id'], $startDate, $endDate)) {
            return redirect()->back()->with('error', __('An overlapping WFH application already exists for these dates.'));
        }

        $application = WFHApplication::create($validated);

        try {
            $this->sendRequestEmail($application);
        } catch (\Throwable $e) {
            \Log::warning('WFH request email failed: ' . $e->getMessage());
        }

        return back()->with('success', __('WFH application created successfully.'));
    }

    public function update(Request $request, $id)
    {
        $application = WFHApplication::with('employee')->findOrFail($id);

        if ($application->status !== 'pending') {
            return redirect()->back()->with('error', __('Only pending WFH applications can be edited.'));
        }

        $validated = $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'reason' => 'required|string',
            'attachment' => 'nullable|string',
        ]);

        $startDate = Carbon::parse($validated['start_date']);
        $endDate = Carbon::parse($validated['end_date']);
        $validated['total_days'] = $startDate->diffInDays($endDate) + 1;

        if (WFHApplication::hasOverlap($application->employee_id, $startDate, $endDate, $application->id)) {
            return redirect()->back()->with('error', __('An overlapping WFH application already exists for these dates.'));
        }

        $application->update($validated);
        $application->refresh();

        try {
            $this->sendRequestEmail($application);
        } catch (\Throwable $e) {
            \Log::warning('WFH request email failed: ' . $e->getMessage());
        }

        return back()->with('success', __('WFH application updated successfully.'));
    }

    public function destroy($id)
    {
        $application = WFHApplication::findOrFail($id);

        if ($application->status === 'approved') {
            $application->removeAttendanceRecords();
        }

        $application->delete();

        return back()->with('success', __('WFH application deleted successfully.'));
    }

    public function updateStatus(Request $request, $id)
    {
        $application = WFHApplication::with('employee', 'approver')->findOrFail($id);

        if ($application->status !== 'pending') {
            return redirect()->back()->with('error', __('This WFH application has already been processed.'));
        }

        $validated = $request->validate([
            'status' => 'required|in:approved,rejected',
            'manager_comments' => 'nullable|string',
        ]);

        $application->update([
            'status' => $validated['status'],
            'approved_by' => Auth::id(),
            'approved_at' => now(),
            'manager_comments' => $validated['manager_comments'] ?? null,
        ]);
        $application->refresh();

        if ($validated['status'] === 'approved') {
            $application->createAttendanceRecords();
        } else {
            $application->removeAttendanceRecords();
        }

        try {
            $this->sendStatusEmail($application, $validated);
        } catch (\Throwable $e) {
            \Log::warning('WFH status email failed: ' . $e->getMessage());
        }

        return back()->with('success', __('WFH application status updated.'));
    }

    private function sendRequestEmail(WFHApplication $application): void
    {
        Mail::send([], [], function ($message) use ($application) {
            $createdByMail = User::where('id', $application->employee->created_by)->first();
            if (!$createdByMail) {
                return;
            }

            $fromDate = Carbon::parse($application->start_date)->format('l, d F Y');
            $toDate = Carbon::parse($application->end_date)->format('l, d F Y');

            $html = '
            <div style="font-family: Arial, sans-serif; background-color:#f9f9f9; padding:30px;">
                <div style="max-width: 480px; background:#ffffff; border-radius:8px; margin:0 auto; padding:25px; text-align:center; box-shadow:0 2px 8px rgba(0,0,0,0.1);">
                    <h2 style="color:#333; border-bottom:2px solid #007bff; display:inline-block; padding-bottom:4px;">WFH Request Approval</h2>
                    <p style="color:#555; margin-top:20px;">Requested By</p>
                    <h3 style="margin:5px 0; color:#000;">' . e($application->employee->name) . '</h3>
                    <p style="color:#555;">WFH Duration</p>
                    <h3 style="margin:5px 0; color:#000;">From: ' . $fromDate . '<br>To: ' . $toDate . '</h3>
                    <p style="color:#777; font-size:14px;">' . $application->total_days . ' day' . ($application->total_days > 1 ? 's' : '') . ' of WFH</p>
                    <p style="margin-top:20px; font-weight:bold; color:#333;">REASON</p>
                    <p style="color:#555;">' . (!empty($application->reason) ? e($application->reason) : 'Not specified') . '</p>
                    <a href="' . url('/hr/wfh') . '" style="display:inline-block; margin-top:15px; background-color:#007bff; color:#fff; padding:12px 25px; border-radius:6px; text-decoration:none; font-weight:bold;">Take Action</a>
                </div>
            </div>';

            $message->from($application->employee->email, 'Employee');
            $message->to($createdByMail->email)
                ->subject($application->employee->name . ' has requested for WFH')
                ->html($html);
        });
    }

    private function sendStatusEmail(WFHApplication $application, array $validated): void
    {
        Mail::send([], [], function ($message) use ($application, $validated) {
            $status = ucfirst($validated['status']);
            $comments = !empty($validated['manager_comments']) ? e($validated['manager_comments']) : $status;

            $html = '
            <div style="font-family: Arial, sans-serif; background-color:#f9f9f9; padding:30px;">
                <div style="max-width: 480px; background:#ffffff; border-radius:8px; margin:0 auto; padding:25px; text-align:center; box-shadow:0 2px 8px rgba(0,0,0,0.1);">
                    <h2 style="color:#333; border-bottom:2px solid #007bff; display:inline-block; padding-bottom:4px;">WFH Request ' . $status . '</h2>
                    <p style="color:#555; margin-top:20px;">Hi <strong>' . e($application->employee->name) . '</strong>,</p>
                    <p style="color:#555; margin-top:10px;">Your WFH request has been <strong>' . $status . '</strong>.</p>
                    <p style="margin:6px 0; color:#555;"><strong>Start Date:</strong> ' . Carbon::parse($application->start_date)->format('l, d F Y') . '</p>
                    <p style="margin:6px 0; color:#555;"><strong>End Date:</strong> ' . Carbon::parse($application->end_date)->format('l, d F Y') . '</p>
                    <p style="margin:6px 0; color:#555;"><strong>Manager Comments:</strong> ' . $comments . '</p>
                    <p style="margin-top:15px; color:#555;">Please clock in and clock out on WFH days to complete your attendance.</p>
                    <a href="' . url('/hr/wfh') . '" style="display:inline-block; margin-top:15px; background-color:#007bff; color:#fff; padding:12px 25px; border-radius:6px; text-decoration:none; font-weight:bold;">View Details</a>
                </div>
            </div>';

            $message->from('no-reply@test.careercreedhrms.com', $application->approver->name ?? 'HR Department')
                ->replyTo($application->approver->email ?? config('mail.from.address'))
                ->to($application->employee->email)
                ->subject(ucfirst($application->employee->name) . ' | WFH Request | ' . $status)
                ->html($html);
        });
    }
}
