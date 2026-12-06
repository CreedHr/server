<?php

namespace Modules\Recruitment\Services;

use App\Services\MailConfigService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Modules\Recruitment\Jobs\SendRecruitmentNotificationJob;
use Modules\Recruitment\Models\RecruitmentNotification;

class RecruitmentNotificationService
{
    public function queue(
        Model $notifiable,
        string $event,
        string $recipient,
        ?string $recipientName = null,
        array $payload = [],
        string $channel = 'mail'
    ): ?RecruitmentNotification {
        if (! $this->isDeliverable($recipient)) {
            Log::info('Recruitment notification skipped (undeliverable)', [
                'event' => $event,
                'recipient' => $recipient,
            ]);

            return null;
        }

        $message = $this->buildMessage($event, $payload, $recipientName);

        $notification = RecruitmentNotification::create([
            'company_id' => $notifiable->company_id ?? companyId(),
            'notifiable_type' => $notifiable->getMorphClass(),
            'notifiable_id' => $notifiable->getKey(),
            'channel' => $channel,
            'event' => $event,
            'recipient' => $recipient,
            'subject' => $message['subject'],
            'body' => $message['body'],
            'payload' => $payload ?: null,
            'status' => 'pending',
            'created_by' => auth()->id(),
        ]);

        SendRecruitmentNotificationJob::dispatch($notification->id);

        return $notification;
    }

    public function send(RecruitmentNotification $notification): bool
    {
        if ($notification->status === 'sent') {
            return true;
        }

        if (! $this->isDeliverable($notification->recipient)) {
            $notification->update([
                'status' => 'skipped',
                'failure_reason' => 'Undeliverable email address',
                'failed_at' => now(),
            ]);

            return false;
        }

        try {
            MailConfigService::setDynamicConfig();

            Mail::html($notification->body ?? '', function ($message) use ($notification) {
                $message->to($notification->recipient)
                    ->subject($notification->subject ?? config('app.name'));
            });

            $notification->update([
                'status' => 'sent',
                'sent_at' => now(),
                'attempts' => $notification->attempts + 1,
                'failure_reason' => null,
                'failed_at' => null,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('Recruitment notification failed', [
                'id' => $notification->id,
                'event' => $notification->event,
                'error' => $e->getMessage(),
            ]);

            $notification->update([
                'status' => 'failed',
                'attempts' => $notification->attempts + 1,
                'failure_reason' => $e->getMessage(),
                'failed_at' => now(),
            ]);

            return false;
        }
    }

    /**
     * Public tracking link. The marketing careers portal was replaced by the public API, so the
     * link now points at the API endpoint that returns the application status as JSON.
     */
    private function trackUrl(array $payload): string
    {
        $params = array_filter([
            'code' => $payload['application_code'] ?? null,
            'email' => $payload['candidate_email'] ?? null,
        ]);

        if (Route::has('api.careers.track')) {
            return route('api.careers.track', $params);
        }

        return url('/api/v1/public/careers/track' . ($params ? '?' . http_build_query($params) : ''));
    }

    /**
     * @return array{subject: string, body: string}
     */
    public function buildMessage(string $event, array $payload, ?string $recipientName = null): array
    {
        $appName = config('app.name');
        $greeting = $recipientName ? "Hello {$recipientName}," : 'Hello,';

        return match ($event) {
            'application.submitted.candidate' => [
                'subject' => __('Application received — :job', ['job' => $payload['job_title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Thank you for applying for :job. Your application code is :code. Track your status at :url.', [
                        'job' => e($payload['job_title'] ?? ''),
                        'code' => e($payload['application_code'] ?? ''),
                        'url' => e($payload['track_url'] ?? $this->trackUrl($payload)),
                    ])
                ),
            ],
            'application.submitted.hr' => [
                'subject' => __('New application — :job', ['job' => $payload['job_title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __(':candidate applied for :job (code: :code).', [
                        'candidate' => e($payload['candidate_name'] ?? ''),
                        'job' => e($payload['job_title'] ?? ''),
                        'code' => e($payload['application_code'] ?? ''),
                    ])
                ),
            ],
            'application.stage_changed' => [
                'subject' => __('Application update — :job', ['job' => $payload['job_title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Your application for :job has moved to stage: :stage.', [
                        'job' => e($payload['job_title'] ?? ''),
                        'stage' => e($payload['stage_name'] ?? ''),
                    ])
                ),
            ],
            'application.rejected' => [
                'subject' => __('Application update — :job', ['job' => $payload['job_title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Thank you for your interest in :job. After careful review we will not be moving forward at this time.', [
                        'job' => e($payload['job_title'] ?? ''),
                    ])
                ),
            ],
            'requisition.submitted' => [
                'subject' => __('Requisition pending approval — :title', ['title' => $payload['title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Job requisition :code requires your approval.', [
                        'code' => e($payload['requisition_code'] ?? ''),
                    ])
                ),
            ],
            'requisition.approved' => [
                'subject' => __('Requisition approved — :title', ['title' => $payload['title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Requisition :code has been fully approved and is ready for posting.', [
                        'code' => e($payload['requisition_code'] ?? ''),
                    ])
                ),
            ],
            'requisition.rejected' => [
                'subject' => __('Requisition rejected — :title', ['title' => $payload['title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Requisition :code was rejected.', [
                        'code' => e($payload['requisition_code'] ?? ''),
                    ])
                ),
            ],
            'interview.scheduled', 'interview.rescheduled', 'interview.reminder' => [
                'subject' => __('Interview :action — :job', [
                    'action' => $event === 'interview.reminder' ? __('reminder') : ($event === 'interview.rescheduled' ? __('rescheduled') : __('scheduled')),
                    'job' => $payload['job_title'] ?? '',
                ]),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Interview for :job on :date at :time. :link', [
                        'job' => e($payload['job_title'] ?? ''),
                        'date' => e($payload['scheduled_date'] ?? ''),
                        'time' => e($payload['scheduled_time'] ?? ''),
                        'link' => ! empty($payload['meeting_link'])
                            ? __('Meeting link: :url', ['url' => e($payload['meeting_link'])])
                            : '',
                    ])
                ),
            ],
            'offer.submitted' => [
                'subject' => __('Offer pending approval'),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('An offer for :candidate (:job) requires approval.', [
                        'candidate' => e($payload['candidate_name'] ?? ''),
                        'job' => e($payload['job_title'] ?? ''),
                    ])
                ),
            ],
            'offer.released' => [
                'subject' => __('Offer letter — :job', ['job' => $payload['job_title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Congratulations! We are pleased to extend an offer for the position of :job.', [
                        'job' => e($payload['job_title'] ?? ''),
                    ])
                ),
            ],
            'offer.response' => [
                'subject' => __('Offer :decision — :candidate', [
                    'decision' => e($payload['decision'] ?? ''),
                    'candidate' => e($payload['candidate_name'] ?? ''),
                ]),
                'body' => $this->wrapHtml(
                    $greeting,
                    __(':candidate has :decision the offer for :job.', [
                        'candidate' => e($payload['candidate_name'] ?? ''),
                        'decision' => e($payload['decision'] ?? ''),
                        'job' => e($payload['job_title'] ?? ''),
                    ])
                ),
            ],
            'campus.application.candidate' => [
                'subject' => __('Application received — :drive', ['drive' => $payload['drive_title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Thank you for applying to the :drive campus drive. Your application code is :code. We will reach out about the next steps.', [
                        'drive' => e($payload['drive_title'] ?? ''),
                        'code' => e($payload['application_code'] ?? ''),
                    ])
                ),
            ],
            'campus.application.hr' => [
                'subject' => __('New campus application — :drive', ['drive' => $payload['drive_title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __(':candidate applied to the :drive campus drive (code: :code).', [
                        'candidate' => e($payload['candidate_name'] ?? ''),
                        'drive' => e($payload['drive_title'] ?? ''),
                        'code' => e($payload['application_code'] ?? ''),
                    ])
                ),
            ],
            'campus.converted.candidate' => [
                'subject' => __('Welcome aboard! — :drive', ['drive' => $payload['drive_title'] ?? '']),
                'body' => $this->wrapHtml(
                    $greeting,
                    __('Congratulations and welcome! Your employee ID is :eid and your joining date is :doj. We look forward to having you on the team.', [
                        'eid' => e($payload['employee_id'] ?? ''),
                        'doj' => e($payload['date_of_joining'] ?? ''),
                    ])
                ),
            ],
            default => [
                'subject' => __(':app recruitment notification', ['app' => $appName]),
                'body' => $this->wrapHtml($greeting, __('You have a new recruitment notification.')),
            ],
        };
    }

    protected function wrapHtml(string $greeting, string $message): string
    {
        $appName = e(config('app.name'));

        return <<<HTML
        <div style="font-family:Arial,sans-serif;background:#f9f9f9;padding:30px;">
            <div style="max-width:520px;background:#fff;border-radius:8px;margin:0 auto;padding:24px;">
                <p style="color:#333;">{$greeting}</p>
                <p style="color:#555;line-height:1.6;">{$message}</p>
                <p style="color:#999;font-size:12px;margin-top:24px;">{$appName}</p>
            </div>
        </div>
        HTML;
    }

    protected function isDeliverable(string $email): bool
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $lower = strtolower($email);
        foreach (config('recruitment.notifications.blocked_email_domains', []) as $domain) {
            if (str_ends_with($lower, strtolower($domain))) {
                return false;
            }
        }

        return true;
    }
}
