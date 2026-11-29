<?php

namespace Modules\Recruitment\Requests;

class UpdateJobRequisitionRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('edit-job-requisitions')
            && $this->belongsToTenant($this->route('jobRequisition'));
    }

    public function rules(): array
    {
        return (new StoreJobRequisitionRequest())->rules();
    }
}
