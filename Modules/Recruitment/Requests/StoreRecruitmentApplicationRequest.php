<?php

namespace Modules\Recruitment\Requests;

class StoreRecruitmentApplicationRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('create-candidates') || $this->routeIs('careers.*');
    }

    public function rules(): array
    {
        return array_merge((new StoreCandidateProfileRequest())->rules(), [
            'job_posting_id' => ['required', 'exists:job_postings,id'],
            'source_id' => ['nullable', 'exists:candidate_sources,id'],
            'referral_employee_id' => ['nullable', 'exists:users,id'],
            'vendor_id' => ['nullable', 'exists:recruitment_vendors,id'],
            'cover_letter' => ['nullable', 'string', 'max:5000'],
            'applied_at' => ['nullable', 'date'],
        ]);
    }
}
