<?php

namespace App\Services\Integrations\Providers;

use App\Services\Integrations\Contracts\IntegrationAdapter;
use Illuminate\Support\Facades\Mail;

/**
 * SMTP adapter: reachability check (no message) or a real test email, and delivery through a
 * runtime mailer built from the company's own configuration — never the platform's .env.
 */
class SmtpAdapter implements IntegrationAdapter
{
    /** Amazon SES uses the same protocol on a region-specific host. */
    protected function host(array $config): string
    {
        return (string) ($config['host'] ?? '');
    }

    protected function port(array $config): int
    {
        return (int) ($config['port'] ?? 587);
    }

    protected function encryption(array $config): ?string
    {
        $encryption = (string) ($config['encryption'] ?? 'tls');

        return $encryption === 'none' ? null : $encryption;
    }

    public function test(array $config, array $context = []): array
    {
        $start = microtime(true);
        $host = $this->host($config);
        $port = $this->port($config);
        if ($host === '') {
            return $this->result(false, 'SMTP host is missing.', $start);
        }

        $to = $context['to'] ?? null;
        if ($to) {
            return $this->send($config, [
                'to' => $to,
                'subject' => config('app.name') . ' SMTP test',
                'body' => 'This is a test email from ' . config('app.name') . '. Your SMTP settings work.',
                'event' => 'integration.test',
            ]);
        }

        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 8);
        if (! $socket) {
            return $this->result(false, "Could not connect to {$host}:{$port} — " . ($errstr ?: 'connection refused') . '.', $start);
        }
        stream_set_timeout($socket, 5);
        $banner = trim((string) fgets($socket, 512));
        fclose($socket);

        return $this->result(true, "SMTP server {$host}:{$port} is reachable" . ($banner ? " ({$banner})" : '') . '. Add a recipient to send a test email and verify the credentials.', $start);
    }

    public function send(array $config, array $message): array
    {
        $start = microtime(true);
        $to = (string) ($message['to'] ?? '');
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return $this->result(false, 'A valid recipient email is required.', $start);
        }
        $from = (string) ($config['from_address'] ?? '');
        if (! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return $this->result(false, 'A valid from address is required.', $start);
        }

        $mailer = 'integration_' . substr(md5($this->host($config) . $this->port($config)), 0, 10);
        config([
            "mail.mailers.{$mailer}" => [
                'transport' => 'smtp',
                'host' => $this->host($config),
                'port' => $this->port($config),
                'username' => $config['username'] ?? null,
                'password' => $config['password'] ?? null,
                'encryption' => $this->encryption($config),
                'timeout' => 15,
            ],
            'mail.from.address' => $from,
            'mail.from.name' => $config['from_name'] ?? config('app.name'),
        ]);

        try {
            Mail::mailer($mailer)->raw((string) ($message['body'] ?? ''), function ($mail) use ($to, $message, $from, $config) {
                $mail->to($to)->subject((string) ($message['subject'] ?? 'Notification'))
                    ->from($from, (string) ($config['from_name'] ?? config('app.name')));
            });
        } catch (\Throwable $e) {
            return $this->result(false, 'SMTP send failed: ' . mb_substr($e->getMessage(), 0, 300), $start);
        }

        return $this->result(true, "Email sent to {$to}", $start);
    }

    private function result(bool $ok, string $message, ?float $start = null): array
    {
        return [
            'ok' => $ok, 'message' => $message, 'response' => null, 'http_status' => null, 'message_id' => null,
            'duration_ms' => $start ? (int) round((microtime(true) - $start) * 1000) : 0, 'usage' => null,
        ];
    }
}
