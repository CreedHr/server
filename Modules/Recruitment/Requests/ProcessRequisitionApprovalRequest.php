<?php

namespace Modules\Recruitment\Requests;

class ProcessRequisitionApprovalRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('approve-job-requisitions')
            && $this->belongsToTenant($this->route('jobRequisition'));
    }

    public function rules(): array
    {
        return [
            'step_order' => ['required', 'integer', 'min:1', 'max:10'],
            'decision' => ['required', 'in:approve,reject'],
            'comments' => ['nullable', 'string', 'max:2000'],
            'approver_id' => ['nullable', 'exists:users,id'],
        ];
    }
}
