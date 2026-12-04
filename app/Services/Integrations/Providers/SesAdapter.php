<?php

namespace App\Services\Integrations\Providers;

/** Amazon SES over its SMTP endpoint (IAM SMTP credentials, region-specific host). */
class SesAdapter extends SmtpAdapter
{
    protected function host(array $config): string
    {
        $region = (string) ($config['region'] ?? 'us-east-1');

        return (string) ($config['host'] ?? "email-smtp.{$region}.amazonaws.com");
    }

    protected function port(array $config): int
    {
        return (int) ($config['port'] ?? 587);
    }

    protected function encryption(array $config): ?string
    {
        return (string) ($config['encryption'] ?? 'tls') === 'none' ? null : (string) ($config['encryption'] ?? 'tls');
    }
}
