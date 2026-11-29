<?php

namespace Modules\Recruitment\Requests;

class MoveApplicationStageRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('edit-candidates')
            && $this->belongsToTenant($this->route('application'));
    }

    public function rules(): array
    {
        return [
            'stage_id' => ['required', 'exists:pipeline_stages,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'stage_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
