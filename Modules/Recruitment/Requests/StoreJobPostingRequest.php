<?php

namespace Modules\Recruitment\Requests;

use Modules\Recruitment\Enums\WorkMode;

class StoreJobPostingRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('create-job-postings');
    }

    public function rules(): array
    {
        return [
            'requisition_id' => ['required', 'exists:job_requisitions,id'],
            'title' => ['required', 'string', 'max:255'],
            'job_type_id' => ['required', 'exists:job_types,id'],
            'location_id' => ['required', 'exists:job_locations,id'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'hiring_pipeline_id' => ['nullable', 'exists:hiring_pipelines,id'],
            'work_mode' => ['nullable', 'in:'.implode(',', WorkMode::values())],
            'is_internal' => ['nullable', 'boolean'],
            'openings_count' => ['nullable', 'integer', 'min:1'],
            'min_experience' => ['required', 'integer', 'min:0'],
            'max_experience' => ['nullable', 'integer', 'min:0', 'gte:min_experience'],
            'min_salary' => ['nullable', 'numeric', 'min:0'],
            'max_salary' => ['nullable', 'numeric', 'min:0', 'gte:min_salary'],
            'description' => ['nullable', 'string'],
            'requirements' => ['nullable', 'string'],
            'benefits' => ['nullable', 'string'],
            'application_deadline' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after_or_equal:today'],
            'is_featured' => ['nullable', 'boolean'],
            'skills' => ['nullable', 'array'],
            'skills.*.skill_name' => ['required_with:skills', 'string', 'max:100'],
            'skills.*.skill_level' => ['nullable', 'string', 'max:30'],
            'skills.*.is_required' => ['nullable', 'boolean'],
        ];
    }
}
