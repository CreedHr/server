<?php

namespace Modules\Recruitment\Requests;

use Illuminate\Validation\Rule;

class ScheduleCampusInterviewRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('create-interviews') || $this->hasPermission('manage-candidates');
    }

    public function rules(): array
    {
        return [
            'candidate_id' => ['required', 'exists:candidates,id'],
            'round_name' => ['required', 'string', 'max:150'],
            'round_sequence' => ['nullable', 'integer', 'min:1', 'max:50'],
            'mode' => ['required', Rule::in(['online', 'offline', 'telephonic'])],
            'interview_type_id' => ['nullable', 'exists:interview_types,id'],
            'pipeline_stage_id' => ['nullable', 'exists:pipeline_stages,id'],
            'scheduled_date' => ['required', 'date', 'after_or_equal:today'],
            'scheduled_time' => ['required', 'date_format:H:i'],
            'duration' => ['required', 'integer', 'min:15', 'max:480'],
            'location' => ['nullable', 'string', 'max:255'],
            'meeting_link' => ['nullable', 'url', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'interviewers' => ['required', 'array', 'min:1'],
            'interviewers.*' => ['integer', 'exists:users,id'],
        ];
    }
}
