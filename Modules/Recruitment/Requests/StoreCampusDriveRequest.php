<?php

namespace Modules\Recruitment\Requests;

use Illuminate\Validation\Rule;
use Modules\Recruitment\Enums\CampusDriveStatus;

class StoreCampusDriveRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('manage-candidates');
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'college_id' => ['nullable', 'integer', 'exists:recruitment_colleges,id'],
            'pipeline_id' => ['nullable', 'integer', 'exists:hiring_pipelines,id'],
            'campus_type' => ['required', Rule::in(['online', 'offline', 'hybrid'])],
            'hiring_type' => ['required', Rule::in(['internship', 'fulltime', 'trainee'])],
            'description' => ['nullable', 'string', 'max:5000'],
            'eligibility_criteria' => ['nullable', 'string', 'max:5000'],
            'registration_start_date' => ['nullable', 'date'],
            'registration_end_date' => ['nullable', 'date', 'after_or_equal:registration_start_date'],
            'drive_date' => ['nullable', 'date'],
            'venue' => ['nullable', 'string', 'max:255'],
            'coordinator_name' => ['nullable', 'string', 'max:255'],
            'coordinator_email' => ['nullable', 'email', 'max:255'],
            'coordinator_mobile' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', Rule::in(CampusDriveStatus::values())],
            'country' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'zone' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
        ];
    }
}
