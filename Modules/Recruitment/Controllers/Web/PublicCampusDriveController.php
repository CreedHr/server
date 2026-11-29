<?php

namespace Modules\Recruitment\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Modules\Recruitment\Models\CampusDrive;
use Modules\Recruitment\Requests\PublicCampusApplicationRequest;
use Modules\Recruitment\Services\CampusHiringService;

/**
 * Public, no-login campus application form.
 */
class PublicCampusDriveController extends Controller
{
    public function __construct(protected CampusHiringService $service) {}

    public function show(string $token)
    {
        $drive = $this->resolveDrive($token);

        return Inertia::render('campus/apply', [
            'drive' => [
                'title' => $drive->title,
                'token' => $drive->public_token,
                'campus_type' => $drive->campus_type,
                'hiring_type' => $drive->hiring_type,
                'description' => $drive->description,
                'eligibility_criteria' => $drive->eligibility_criteria,
                'drive_date' => $drive->drive_date,
                'registration_end_date' => $drive->registration_end_date,
                'venue' => $drive->venue,
                'college_name' => $drive->college?->name,
                'accepting' => $drive->acceptsApplications(),
            ],
        ]);
    }

    public function apply(PublicCampusApplicationRequest $request, string $token)
    {
        $drive = $this->resolveDrive($token);

        abort_unless($drive->acceptsApplications(), 403, __('This drive is not accepting applications.'));

        $data = $request->validated();

        if ($request->hasFile('resume')) {
            $data['resume_path'] = $request->file('resume')->store("campus/{$drive->id}/resumes", 'public');
        }

        if ($request->hasFile('photo')) {
            $data['photo_path'] = $request->file('photo')->store("campus/{$drive->id}/photos", 'public');
        }

        $application = $this->service->submitPublicApplication($drive, $data);

        return redirect()->route('campus.apply.success', $token)
            ->with('success', __('Your application has been submitted successfully.'))
            ->with('application_code', $application->application_code)
            ->with('application_email', $application->candidateProfile?->email);
    }

    public function success(string $token)
    {
        $drive = $this->resolveDrive($token);

        return Inertia::render('campus/success', [
            'drive' => ['title' => $drive->title],
            'applicationCode' => session('application_code'),
            'trackUrl' => route('careers.track', array_filter([
                'code' => session('application_code'),
                'email' => session('application_email'),
            ])),
        ]);
    }

    protected function resolveDrive(string $token): CampusDrive
    {
        return CampusDrive::query()
            ->with('college')
            ->where('public_token', $token)
            ->firstOrFail();
    }
}
