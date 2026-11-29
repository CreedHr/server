<?php

namespace Modules\Recruitment\Requests;

class StoreCampusOfferRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('create-offers') || $this->hasPermission('manage-candidates');
    }

    public function rules(): array
    {
        return [
            'candidate_id' => ['required', 'exists:candidates,id'],
            'position' => ['required', 'string', 'max:255'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'salary' => ['required', 'numeric', 'min:0'],
            'bonus' => ['nullable', 'numeric', 'min:0'],
            'benefits' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['required', 'date', 'after_or_equal:today'],
            'joining_date' => ['nullable', 'date'],
            'expiration_date' => ['required', 'date', 'after:today'],
        ];
    }
}
