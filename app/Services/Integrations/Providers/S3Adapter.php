<?php

namespace App\Services\Integrations\Providers;

use App\Services\Integrations\Contracts\IntegrationAdapter;

/** S3 / S3-compatible storage: verifies the bucket with the company's own keys. */
class S3Adapter implements IntegrationAdapter
{
    public function test(array $config, array $context = []): array
    {
        $start = microtime(true);
        if (! class_exists(\Aws\S3\S3Client::class)) {
            return $this->result(false, 'The AWS SDK is not installed on the server.', $start);
        }
        $bucket = (string) ($config['bucket'] ?? '');
        if ($bucket === '') {
            return $this->result(false, 'Bucket name is required.', $start);
        }

        try {
            $client = new \Aws\S3\S3Client(array_filter([
                'version' => 'latest',
                'region' => $config['region'] ?? 'us-east-1',
                'endpoint' => $config['endpoint'] ?? null,
                'use_path_style_endpoint' => filter_var($config['path_style'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'credentials' => [
                    'key' => $config['access_key'] ?? '',
                    'secret' => $config['secret_key'] ?? '',
                ],
            ]));
            $client->headBucket(['Bucket' => $bucket]);
        } catch (\Throwable $e) {
            $message = $e instanceof \Aws\Exception\AwsException
                ? ($e->getAwsErrorCode() ?: $e->getMessage())
                : $e->getMessage();

            return $this->result(false, 'Bucket check failed: ' . mb_substr((string) $message, 0, 300), $start);
        }

        return $this->result(true, "Bucket \"{$bucket}\" is reachable with these credentials.", $start);
    }

    public function send(array $config, array $message): array
    {
        return $this->result(false, 'Storage providers are used by the media module, not for message delivery.');
    }

    private function result(bool $ok, string $message, ?float $start = null): array
    {
        return [
            'ok' => $ok, 'message' => $message, 'response' => null, 'http_status' => null, 'message_id' => null,
            'duration_ms' => $start ? (int) round((microtime(true) - $start) * 1000) : 0, 'usage' => null,
        ];
    }
}
