<?php

namespace Modules\Recruitment\Requests;

class UpdateJobPostingRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('edit-job-postings')
            && $this->belongsToTenant($this->route('jobPosting'));
    }

    public function rules(): array
    {
        return (new StoreJobPostingRequest())->rules();
    }
}
