<?php

namespace Modules\Recruitment\Services;

use Illuminate\Support\Facades\DB;
use Modules\Recruitment\Enums\InterviewStatus;
use Modules\Recruitment\Events\InterviewRescheduled;
use Modules\Recruitment\Events\InterviewScheduled;
use Modules\Recruitment\Helpers\RecruitmentActivityLogger;
use Modules\Recruitment\Interfaces\InterviewRepositoryInterface;
use Modules\Recruitment\Models\Interview;
use Modules\Recruitment\Models\InterviewPanel;

class InterviewService
{
    public function __construct(
        protected InterviewRepositoryInterface $interviews
    ) {}

    public function schedule(array $data): Interview
    {
        return DB::transaction(function () use ($data) {
            $interviewerIds = $data['interviewers'] ?? [];
            unset($data['interviewers']);

            $interview = $this->interviews->create(array_merge($data, [
                'interviewers' => $interviewerIds,
                'status' => InterviewStatus::Scheduled->value,
                'feedback_submitted' => false,
            ]));

            foreach ($interviewerIds as $index => $interviewerId) {
                InterviewPanel::create([
                    'company_id' => $interview->company_id,
                    'interview_id' => $interview->id,
                    'interviewer_id' => $interviewerId,
                    'is_lead' => $index === 0,
                    'feedback_required' => true,
                    'created_by' => creatorId(),
                ]);
            }

            RecruitmentActivityLogger::log($interview, 'interview.scheduled', 'Interview scheduled');

            $fresh = $interview->fresh(['panels.interviewer', 'candidate', 'job']);

            if (empty($data['rescheduled_from_id'])) {
                InterviewScheduled::dispatch($fresh);
            }

            return $fresh;
        });
    }

    public function reschedule(Interview $interview, array $data): Interview
    {
        return DB::transaction(function () use ($interview, $data) {
            $interview->update(['status' => InterviewStatus::Rescheduled->value]);

            $newData = array_merge($interview->only([
                'company_id', 'candidate_id', 'job_id', 'round_id',
                'pipeline_stage_id', 'interview_type_id', 'duration',
            ]), $data, [
                'rescheduled_from_id' => $interview->id,
                'status' => InterviewStatus::Scheduled->value,
                'feedback_submitted' => false,
            ]);

            $newInterview = $this->schedule($newData);

            RecruitmentActivityLogger::log($interview, 'interview.rescheduled', 'Interview rescheduled', [
                'new_interview_id' => $newInterview->id,
            ]);

            InterviewRescheduled::dispatch($newInterview);

            return $newInterview;
        });
    }

    public function complete(Interview $interview): Interview
    {
        $interview->update(['status' => InterviewStatus::Completed->value]);
        RecruitmentActivityLogger::log($interview, 'interview.completed', 'Interview marked completed');

        return $interview->fresh();
    }

    public function cancel(Interview $interview, ?string $reason = null): Interview
    {
        $interview->update(['status' => InterviewStatus::Cancelled->value]);
        RecruitmentActivityLogger::log($interview, 'interview.cancelled', $reason ?? 'Interview cancelled');

        return $interview->fresh();
    }

    public function markReminderSent(Interview $interview): Interview
    {
        $interview->update(['reminder_sent_at' => now()]);

        return $interview;
    }
}
