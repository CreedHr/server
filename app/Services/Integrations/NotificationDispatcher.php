<?php

namespace App\Services\Integrations;

use App\Models\Integration;
use App\Models\NotificationLog;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Models\WebhookLog;
use App\Services\Integrations\Providers\HttpAdapter;
use Illuminate\Support\Facades\DB;

/**
 * Channel-agnostic notification service.
 *
 *   HRMS module → notify()/notifyUser() → company integration resolver → provider adapter
 *               → notification_logs + integration_logs (delivery, errors, retries)
 *
 * A module never references a vendor: changing the company's SMS/WhatsApp/email provider keeps
 * dependent modules working. Failures are logged and retried; they never break the business action.
 */
class NotificationDispatcher
{
    public const DEFAULT_CHANNELS = ['email', 'sms', 'whatsapp'];

    /** Notify one user by id (email + phone resolved server-side). */
    public function notifyUser(int $userId, string $event, array $vars = [], array $channels = self::DEFAULT_CHANNELS): array
    {
        $user = User::find($userId);
        if (! $user) {
            return [];
        }
        $phone = DB::table('employees')->where('user_id', $userId)->value('phone');
        $company = \companyId($userId);

        return $this->notify($event, $company, [
            'user_id' => $userId,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $phone,
        ], $vars, $channels);
    }

    /**
     * Send a templated notification on every available channel.
     *
     * @param  array{user_id?:int,name?:string,email?:?string,phone?:?string}  $recipient
     * @return array<int, array{channel:string,status:string,message:string}>
     */
    public function notify(string $event, ?int $companyId, array $recipient, array $vars = [], array $channels = self::DEFAULT_CHANNELS): array
    {
        $out = [];
        foreach ($channels as $channel) {
            try {
                $out[] = $this->deliver($event, $companyId, $recipient, $vars, $channel);
            } catch (\Throwable $e) {
                report($e);
                $out[] = ['channel' => $channel, 'status' => 'failed', 'message' => 'Notification could not be dispatched.'];
            }
        }

        return $out;
    }

    private function deliver(string $event, ?int $companyId, array $recipient, array $vars, string $channel): array
    {
        $to = $channel === 'email' ? ($recipient['email'] ?? null) : ($recipient['phone'] ?? null);
        $companyId = $companyId ?: null;

        if (! $to) {
            $reason = 'No ' . ($channel === 'email' ? 'email address' : 'phone number') . ' on file.';
            $this->recordSkipped($companyId, $event, $channel, '—', $reason);

            return ['channel' => $channel, 'status' => 'skipped', 'message' => $reason];
        }

        $integration = $companyId ? IntegrationManager::resolveForChannel($companyId, $channel) : null;
        $template = $this->template($companyId, $event, $channel);
        $vars = $vars + [
            'company' => $companyId ? (User::where('id', $companyId)->value('name') ?? config('app.name')) : config('app.name'),
            'employee' => $recipient['name'] ?? '',
        ];

        if (! $integration) {
            $this->recordSkipped($companyId, $event, $channel, $to, 'No active ' . $channel . ' integration is configured.');

            return ['channel' => $channel, 'status' => 'skipped', 'message' => "No active {$channel} provider is configured."];
        }

        $body = $this->render($template['body'] ?? ($vars['message'] ?? $event), $vars);
        $subject = $this->render($template['subject'] ?? ($vars['subject'] ?? ucfirst(str_replace(['.', '_'], ' ', $event))), $vars);

        $log = NotificationLog::create([
            'company_id' => $companyId,
            'integration_id' => $integration->id,
            'template_key' => $template['key'] ?? $event,
            'channel' => $channel,
            'recipient' => $to,
            'subject' => $subject,
            'body' => $body,
            'status' => 'queued',
            'attempts' => 0,
            'payload' => ['vars' => $vars, 'event' => $event],
        ]);

        $result = $this->attempt($log, $integration);

        return ['channel' => $channel, 'status' => $log->status, 'message' => $result['message']];
    }

    /** Send (or re-send) one notification log row through its provider. */
    public function attempt(NotificationLog $log, ?Integration $integration = null): array
    {
        $integration ??= $log->integration_id
            ? Integration::with('provider')->find($log->integration_id)
            : IntegrationManager::resolveForChannel((int) $log->company_id, $log->channel);

        if (! $integration || $integration->status !== 'active') {
            $log->forceFill([
                'status' => 'failed',
                'error' => 'The ' . $log->channel . ' integration is no longer active.',
                'next_retry_at' => null,
            ])->save();
            $this->logAttempt($log, $integration, ['ok' => false, 'message' => $log->error], 'failed');

            return ['ok' => false, 'message' => $log->error];
        }

        $payload = (array) ($log->payload ?? []);
        $result = AdapterFactory::make($integration->provider)->send($integration->config(), [
            'to' => $log->recipient,
            'subject' => $log->subject,
            'body' => $log->body,
            'event' => $payload['event'] ?? $log->template_key,
            'messages' => $payload['messages'] ?? null,
            'prompt' => $payload['prompt'] ?? $log->body,
            'system' => $payload['system'] ?? null,
        ]);

        $attempts = (int) $log->attempts + 1;
        $ok = (bool) ($result['ok'] ?? false);
        $log->forceFill([
            'status' => $ok ? 'sent' : 'failed',
            'attempts' => $attempts,
            'error' => $ok ? null : mb_substr((string) ($result['message'] ?? 'Send failed'), 0, 2000),
            'next_retry_at' => $ok || $attempts >= 3 ? null : now()->addMinutes(10 * $attempts),
        ])->save();

        if ($ok) {
            $integration->increment('usage_count');
        }
        $this->logAttempt($log, $integration, $result, $ok ? 'success' : 'failed');

        return $result;
    }

    /** Retry due failed notifications (scheduled every ten minutes). */
    public function retryDue(int $limit = 100): array
    {
        $rows = NotificationLog::where('status', 'failed')->where('attempts', '<', 3)
            ->whereNotNull('next_retry_at')->where('next_retry_at', '<=', now())
            ->orderBy('id')->limit($limit)->get();

        $sent = 0;
        foreach ($rows as $row) {
            $result = $this->attempt($row);
            if ($result['ok'] ?? false) {
                $sent++;
            }
        }

        return ['retried' => $rows->count(), 'sent' => $sent];
    }

    /** Deliver a signed webhook for every company endpoint subscribed to the event. */
    public function fireWebhooks(int $companyId, string $event, array $payload): int
    {
        $endpoints = WebhookEndpoint::where('company_id', $companyId)->where('status', 'active')->get();
        $adapter = new HttpAdapter(AdapterFactory::manifest('webhook'));
        $delivered = 0;

        foreach ($endpoints as $endpoint) {
            $events = (array) ($endpoint->events ?? []);
            if ($events && ! in_array($event, $events, true) && ! in_array('*', $events, true)) {
                continue;
            }
            $start = microtime(true);
            $result = $adapter->send(['url' => $endpoint->url, 'secret' => $endpoint->secretValue()], [
                'event' => $event,
                'to' => null,
                'subject' => $event,
                'body' => json_encode($payload),
            ]);
            $ok = (bool) ($result['ok'] ?? false);
            WebhookLog::create([
                'company_id' => $companyId, 'endpoint_id' => $endpoint->id, 'event' => $event,
                'status' => $ok ? 'success' : 'failed', 'attempts' => 1,
                'http_status' => $result['http_status'] ?? null,
                'error' => $ok ? null : mb_substr((string) ($result['message'] ?? ''), 0, 2000),
                'response' => $result['response'] ?? null,
                'duration_ms' => $result['duration_ms'] ?? (int) round((microtime(true) - $start) * 1000),
            ]);
            $endpoint->forceFill([
                'last_called_at' => now(),
                'failure_count' => $ok ? 0 : ((int) $endpoint->failure_count + 1),
                'status' => $ok ? 'active' : ($endpoint->failure_count >= 9 ? 'disabled' : 'active'),
            ])->save();
            if ($ok) {
                $delivered++;
            }
        }

        return $delivered;
    }

    private function template(?int $companyId, string $key, string $channel): ?array
    {
        $query = NotificationTemplate::where('key', $key)->where('channel', $channel)->where('is_active', true);
        $row = $companyId ? (clone $query)->where('company_id', $companyId)->first() : null;
        $row ??= (clone $query)->whereNull('company_id')->first();

        return $row ? ['key' => $row->key, 'subject' => $row->subject, 'body' => $row->body] : null;
    }

    private function render(string $template, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', function ($m) use ($vars) {
            $value = $vars[$m[1]] ?? '';

            return is_scalar($value) ? (string) $value : '';
        }, $template) ?? $template;
    }

    private function recordSkipped(?int $companyId, string $event, string $channel, string $to, string $reason): void
    {
        NotificationLog::create([
            'company_id' => $companyId, 'integration_id' => null, 'template_key' => $event,
            'channel' => $channel, 'recipient' => $to, 'status' => 'skipped', 'attempts' => 0,
            'error' => $reason, 'payload' => ['event' => $event],
        ]);
        IntegrationManager::log([
            'company_id' => $companyId, 'category' => IntegrationManager::categoryForChannel($channel),
            'channel' => $channel, 'event' => $event, 'recipient' => $to, 'status' => 'skipped',
            'error' => $reason, 'meta' => [],
        ]);
    }

    private function logAttempt(NotificationLog $log, ?Integration $integration, array $result, string $status): void
    {
        IntegrationManager::log([
            'company_id' => $log->company_id,
            'integration_id' => $integration?->id,
            'category' => $integration?->provider?->category,
            'provider' => $integration?->provider?->slug,
            'channel' => $log->channel,
            'event' => $log->template_key,
            'recipient' => $log->recipient,
            'status' => $status,
            'attempt' => max(1, (int) $log->attempts),
            'http_status' => $result['http_status'] ?? null,
            'error' => $status === 'success' ? null : mb_substr((string) ($result['message'] ?? ''), 0, 2000),
            'response' => isset($result['response']) ? mb_substr((string) $result['response'], 0, 4000) : null,
            'duration_ms' => $result['duration_ms'] ?? null,
            'meta' => ['message_id' => $result['message_id'] ?? null],
        ]);
    }
}
