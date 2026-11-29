<?php

namespace Modules\Recruitment\Requests;

class ConvertCandidateToEmployeeRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('recruitment.convert_employee')
            || $this->hasPermission('create-employees')
            || $this->hasPermission('manage-candidates');
    }

    public function rules(): array
    {
        return [
            'candidate_id' => ['required', 'exists:candidates,id'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'employee_id' => ['nullable', 'string', 'max:255', 'unique:employees,employee_id'],
            'phone' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date'],
            'gender' => ['nullable', 'in:male,female,other'],
            'branch_id' => ['required', 'exists:branches,id'],
            'department_id' => ['required', 'exists:departments,id'],
            'designation_id' => ['required', 'exists:designations,id'],
            'shift_id' => ['nullable', 'exists:shifts,id'],
            'attendance_policy_id' => ['nullable', 'exists:attendance_policies,id'],
            'date_of_joining' => ['required', 'date'],
            'employment_type' => ['required', 'string', 'max:50'],
        ];
    }
}
