<?php

namespace App\Services\Integrations\Providers;

use App\Services\Integrations\Contracts\IntegrationAdapter;

/** TCP reachability for on-premise devices (biometric terminals, local gateways). */
class SocketAdapter implements IntegrationAdapter
{
    public function test(array $config, array $context = []): array
    {
        $start = microtime(true);
        $host = (string) ($config['host'] ?? '');
        $port = (int) ($config['port'] ?? 4370);
        if ($host === '') {
            return $this->result(false, 'Device host is required.', $start);
        }
        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 8);
        if (! $socket) {
            return $this->result(false, "Device {$host}:{$port} is unreachable — " . ($errstr ?: 'connection refused') . '.', $start);
        }
        fclose($socket);

        return $this->result(true, "Device {$host}:{$port} accepted a TCP connection.", $start);
    }

    public function send(array $config, array $message): array
    {
        return $this->result(false, 'This device integration only supports connection tests.');
    }

    private function result(bool $ok, string $message, ?float $start = null): array
    {
        return [
            'ok' => $ok, 'message' => $message, 'response' => null, 'http_status' => null, 'message_id' => null,
            'duration_ms' => $start ? (int) round((microtime(true) - $start) * 1000) : 0, 'usage' => null,
        ];
    }
}
