<?php

namespace Modules\Recruitment\Requests;

class ReorderPipelineStagesRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('manage-candidates')
            && $this->belongsToTenant($this->route('pipeline'));
    }

    public function rules(): array
    {
        return [
            'stage_ids' => ['required', 'array', 'min:1'],
            'stage_ids.*' => ['integer', 'exists:pipeline_stages,id'],
        ];
    }
}
