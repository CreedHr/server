<?php

namespace Modules\Recruitment\Requests;

class StoreOfferRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('create-offers');
    }

    public function rules(): array
    {
        return [
            'candidate_id' => ['required', 'exists:candidates,id'],
            'position' => ['required', 'string', 'max:255'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'salary' => ['required', 'numeric', 'min:0'],
            'bonus' => ['nullable', 'numeric', 'min:0'],
            'equity' => ['nullable', 'string', 'max:255'],
            'benefits' => ['nullable', 'string'],
            'compensation_breakup' => ['nullable', 'array'],
            'start_date' => ['required', 'date', 'after:today'],
            'joining_date' => ['nullable', 'date'],
            'expiration_date' => ['required', 'date', 'after:today'],
            'approved_by' => ['nullable', 'exists:users,id'],
        ];
    }
}
