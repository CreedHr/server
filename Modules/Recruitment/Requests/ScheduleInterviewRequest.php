<?php

namespace Modules\Recruitment\Requests;

class ScheduleInterviewRequest extends RecruitmentFormRequest
{
    public function authorize(): bool
    {
        return $this->hasPermission('create-interviews');
    }

    public function rules(): array
    {
        return [
            'candidate_id' => ['required', 'exists:candidates,id'],
            'round_id' => ['required', 'exists:interview_rounds,id'],
            'pipeline_stage_id' => ['nullable', 'exists:pipeline_stages,id'],
            'interview_type_id' => ['required', 'exists:interview_types,id'],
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
