<?php

namespace Modules\Recruitment\Requests;

class ProcessOfferApprovalRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return ($this->hasPermission('approve-offers') || $this->hasPermission('edit-offers'))
            && $this->belongsToTenant($this->route('offer'));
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
