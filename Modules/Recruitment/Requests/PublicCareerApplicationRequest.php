<?php

namespace Modules\Recruitment\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PublicCareerApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'experience_years' => ['nullable', 'integer', 'min:0'],
            'cover_letter' => ['nullable', 'string', 'max:5000'],
            'resume' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:5120'],
            'source_id' => ['nullable', 'exists:candidate_sources,id'],
        ];
    }
}
