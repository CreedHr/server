<?php

namespace Modules\Recruitment\Requests;

use Modules\Recruitment\Enums\RequisitionStatus;

class StoreJobRequisitionRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('create-job-requisitions');
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'job_category_id' => ['required', 'exists:job_categories,id'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'requested_by' => ['nullable', 'exists:users,id'],
            'positions_count' => ['required', 'integer', 'min:1'],
            'budget_min' => ['nullable', 'numeric', 'min:0'],
            'budget_max' => ['nullable', 'numeric', 'min:0', 'gte:budget_min'],
            'skills_required' => ['nullable', 'string'],
            'education_required' => ['nullable', 'string'],
            'experience_required' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'responsibilities' => ['nullable', 'string'],
            'priority' => ['required', 'in:Low,Medium,High'],
        ];
    }
}
