<?php

namespace Modules\Recruitment\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PublicCampusApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // public form
    }

    public function rules(): array
    {
        return [
            // Personal
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'mobile' => ['required', 'string', 'max:20'],
            'gender' => ['nullable', 'in:male,female,other'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'address' => ['nullable', 'string', 'max:1000'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'pincode' => ['nullable', 'string', 'max:20'],
            'linkedin_url' => ['nullable', 'url', 'max:255'],
            'github_url' => ['nullable', 'url', 'max:255'],
            'portfolio_url' => ['nullable', 'url', 'max:255'],

            // Education
            'qualification' => ['required', 'string', 'max:150'],
            'stream' => ['nullable', 'string', 'max:150'],
            'college_name' => ['nullable', 'string', 'max:255'],
            'university' => ['nullable', 'string', 'max:255'],
            'passing_year' => ['nullable', 'integer', 'min:1980', 'max:'.(date('Y') + 6)],
            'percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'cgpa' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'active_backlogs' => ['nullable', 'integer', 'min:0', 'max:50'],

            // Skills / other
            'technical_skills' => ['nullable', 'string', 'max:2000'],
            'soft_skills' => ['nullable', 'string', 'max:2000'],
            'certifications' => ['nullable', 'string', 'max:2000'],
            'preferred_role' => ['nullable', 'string', 'max:150'],
            'expected_salary' => ['nullable', 'numeric', 'min:0'],
            'relocate_ready' => ['nullable', 'boolean'],
            'declaration' => ['accepted'],

            // Files
            'resume' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:5120'],
            'photo' => ['nullable', 'image', 'max:2048'],
        ];
    }

    public function messages(): array
    {
        return [
            'declaration.accepted' => __('You must accept the declaration to submit.'),
            'resume.required' => __('Please upload your resume.'),
        ];
    }
}
