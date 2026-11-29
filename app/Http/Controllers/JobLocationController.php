<?php

namespace App\Http\Controllers;

use App\Models\JobLocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;

class JobLocationController extends Controller
{
    public function index(Request $request)
    {
        $query = JobLocation::withPermissionCheck();

        if ($request->has('search') && !empty($request->search)) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'ilike', '%' . $request->search . '%')
                    ->orWhere('city', 'ilike', '%' . $request->search . '%')
                    ->orWhere('address', 'ilike', '%' . $request->search . '%');
            });
        }

        if ($request->has('status') && !empty($request->status) && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        if ($request->has('is_remote') && $request->is_remote !== 'all') {
            $query->where('is_remote', $request->is_remote === 'true');
        }

        $query->orderBy('id', 'desc');
        $jobLocations = $query->paginate($request->per_page ?? 10);

        return Inertia::render('hr/recruitment/job-locations/index', [
            'jobLocations' => $jobLocations,
            'filters' => $request->all(['search', 'status', 'is_remote', 'per_page']),
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:255',
            'state' => 'nullable|string|max:255',
            'country' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:20',
            'is_remote' => 'boolean',
            'status' => 'nullable|string|in:active,inactive',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        JobLocation::create([
            'name' => $request->name,
            'address' => $request->address,
            'city' => $request->city,
            'state' => $request->state,
            'country' => $request->country,
            'postal_code' => $request->postal_code,
            'is_remote' => $request->boolean('is_remote'),
            'status' => $request->status ?? 'active',
            'created_by' => creatorId(),
        ]);

        return redirect()->back()->with('success', __('Job location created successfully'));
    }

    public function update(Request $request, JobLocation $jobLocation)
    {
        if (!in_array($jobLocation->created_by, getCompanyAndUsersId())) {
            return redirect()->back()->with('error', 'You do not have permission to update this job location');
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:255',
            'state' => 'nullable|string|max:255',
            'country' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:20',
            'is_remote' => 'boolean',
            'status' => 'nullable|string|in:active,inactive',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $jobLocation->update([
            'name' => $request->name,
            'address' => $request->address,
            'city' => $request->city,
            'state' => $request->state,
            'country' => $request->country,
            'postal_code' => $request->postal_code,
            'is_remote' => $request->boolean('is_remote'),
            'status' => $request->status ?? 'active',
        ]);

        return redirect()->back()->with('success', __('Job location updated successfully'));
    }

    public function destroy(JobLocation $jobLocation)
    {
        if (!in_array($jobLocation->created_by, getCompanyAndUsersId())) {
            return redirect()->back()->with('error', 'You do not have permission to delete this job location');
        }

        if ($jobLocation->jobPostings()->count() > 0) {
            return redirect()->back()->with('error', __('Cannot delete job location as it is being used in job postings'));
        }

        $jobLocation->delete();
        return redirect()->back()->with('success', __('Job location deleted successfully'));
    }

    public function toggleStatus(JobLocation $jobLocation)
    {
        if (!in_array($jobLocation->created_by, getCompanyAndUsersId())) {
            return redirect()->back()->with('error', 'You do not have permission to update this job location');
        }

        $jobLocation->update([
            'status' => $jobLocation->status === 'active' ? 'inactive' : 'active',
        ]);

        return redirect()->back()->with('success', __('Job location status updated successfully'));
    }
}