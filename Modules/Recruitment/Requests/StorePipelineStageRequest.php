<?php

namespace Modules\Recruitment\Requests;

use Modules\Recruitment\Enums\PipelineStageType;

class StorePipelineStageRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('manage-candidates');
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'stage_type' => ['nullable', 'in:'.implode(',', PipelineStageType::values())],
            'passing_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_mandatory' => ['nullable', 'boolean'],
            'is_terminal' => ['nullable', 'boolean'],
            'color' => ['nullable', 'string', 'max:20'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'interviewer_ids' => ['nullable', 'array'],
            'interviewer_ids.*' => ['integer', 'exists:users,id'],
            'auto_email_config' => ['nullable', 'array'],
        ];
    }
}
