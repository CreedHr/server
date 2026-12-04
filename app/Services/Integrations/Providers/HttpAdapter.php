<?php

namespace App\Services\Integrations\Providers;

use App\Services\Integrations\AdapterFactory;
use App\Services\Integrations\Contracts\IntegrationAdapter;
use App\Services\Integrations\CredentialCipher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Declarative REST adapter. Provider manifests (config/integrations.php) describe the URLs,
 * headers, auth style and bodies; this class interpolates saved config + message values,
 * signs webhooks, executes the request and normalises the outcome.
 */
class HttpAdapter implements IntegrationAdapter
{
    private array $config = [];

    private array $manifest = [];

    public function __construct(?array $manifest = null)
    {
        $this->manifest = $manifest ?? [];
    }

    public function test(array $config, array $context = []): array
    {
        $this->config = $config;
        $spec = $this->manifest['test'] ?? null;
        if (! is_array($spec)) {
            return $this->result(true, 'Configuration saved. This provider has no connection test.');
        }

        return $this->execute($spec, $this->vars($config, ['event' => 'integration.test']), 'Connection test');
    }

    public function send(array $config, array $message): array
    {
        $this->config = $config;
        $spec = $this->manifest['send'] ?? null;
        if (! is_array($spec)) {
            return $this->result(false, 'This provider cannot send messages through the HRMS.');
        }

        $vars = $this->vars($config, $message);
        $vars['from'] = $config['from_address'] ?? $config['from'] ?? null;
        $vars['from_name'] = $config['from_name'] ?? config('app.name');

        return $this->execute($spec, $vars, (string) ($message['subject'] ?? $message['event'] ?? 'send'));
    }

    /** Values available to `{placeholder}` interpolation. */
    private function vars(array $config, array $message): array
    {
        $vars = $config + $message;
        $vars['from'] = $message['from'] ?? $config['from_address'] ?? $config['from'] ?? null;
        $vars['from_name'] = $message['from_name'] ?? $config['from_name'] ?? config('app.name');
        $vars['reply_to'] = $message['reply_to'] ?? $vars['from'];

        return $vars;
    }

    private function execute(array $spec, array $vars, string $label): array
    {
        $start = microtime(true);
        $method = strtoupper((string) $this->interpolate($spec['method'] ?? 'GET', $vars));
        $url = (string) $this->interpolate($spec['url'] ?? '', $vars);
        $headers = (array) $this->interpolate($spec['headers'] ?? [], $vars);
        $json = isset($spec['json']) ? $this->interpolate($spec['json'], $vars) : null;
        $form = isset($spec['form']) ? $this->interpolate($spec['form'], $vars) : null;
        $query = (array) $this->interpolate($spec['query'] ?? [], $vars);

        if (empty($url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return $this->result(false, 'The provider URL is missing or invalid. Save the connection again.', null, null, $start);
        }
        if (in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) && $this->isPrivateTarget($url)) {
            return $this->result(false, 'This URL points to a private network address. Set INTEGRATIONS_ALLOW_PRIVATE_HOSTS=true only if the provider is genuinely on your internal network.', null, null, $start);
        }

        // extra JSON/headers blobs some custom providers store as free text
        if (! empty($spec['extra_json']) && is_string($this->interpolate($spec['extra_json'], $vars))) {
            $extra = json_decode((string) $this->interpolate($spec['extra_json'], $vars), true);
            if (is_array($extra)) {
                $json = array_merge(is_array($json) ? $json : [], $extra);
                $form = array_merge(is_array($form) ? $form : [], $extra);
            }
        }
        $extraHeaders = $spec['extra_headers'] ?? null;
        if ($extraHeaders !== null) {
            $decoded = json_decode((string) $this->interpolate($extraHeaders, $vars), true);
            if (is_array($decoded)) {
                $headers = array_merge($headers, $decoded);
            }
        }

        // authentication
        $basic = null;
        $auth = (array) $this->interpolate($spec['auth'] ?? [], $vars);
        $type = (string) ($auth['type'] ?? 'none');
        $token = $auth['token'] ?? $auth['value'] ?? null;
        if ($type === 'bearer' && $token) {
            $headers['Authorization'] = 'Bearer ' . $token;
        } elseif ($type === 'basic') {
            $user = $auth['username_literal'] ?? ($auth['username'] ?? null);
            if (is_string($user) && isset($vars[$user])) {
                $user = $vars[$user];
            }
            $pass = $auth['password'] ?? null;
            if (is_string($pass) && isset($vars[$pass])) {
                $pass = $vars[$pass];
            }
            $basic = [$user, $pass];
        } elseif ($type === 'header' && $token) {
            $headers[(string) ($auth['header'] ?? 'Authorization')] = (string) ($auth['value'] ?? $token);
        } elseif ($type === 'query' && $token) {
            $query[(string) ($auth['token_param'] ?? 'api_key')] = $token;
        }

        $options = [];
        if ($query) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        if (is_array($form) && $form) {
            $form = array_filter($form, fn ($v) => $v !== null && $v !== '');
            if ($method === 'GET') {
                $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($form);
            } else {
                $options['form_params'] = $form;
            }
        } elseif (is_array($json)) {
            $options['json'] = $json;
        }

        if (isset($spec['signature']) && is_array($spec['signature'])) {
            $secret = $vars[(string) ($spec['signature']['secret'] ?? 'secret')] ?? null;
            $payload = json_encode($options['json'] ?? $form ?? []);
            if ($secret) {
                $headers[(string) ($spec['signature']['header'] ?? 'X-HRMS-Signature')] = 'sha256=' . hash_hmac('sha256', (string) $payload, (string) $secret);
            }
        }

        try {
            $pending = Http::timeout(20)->connectTimeout(8)->withHeaders($headers);
            if ($basic !== null) {
                $pending = $pending->withBasicAuth((string) $basic[0], (string) $basic[1]);
            }
            $response = $pending->send($method, $url, $options);
        } catch (ConnectionException $e) {
            return $this->result(false, 'Could not reach the provider: ' . $this->safe($e->getMessage()), null, null, $start);
        } catch (\Throwable $e) {
            return $this->result(false, 'Provider call failed: ' . $this->safe($e->getMessage()), null, null, $start);
        }

        $body = CredentialCipher::redact($response->body(), $this->config);
        $decoded = json_decode($response->body(), true);
        $okStatuses = (array) ($spec['ok_statuses'] ?? []);
        $ok = $okStatuses ? in_array($response->status(), $okStatuses, true) : $response->successful();

        if ($ok && isset($spec['expect']) && is_array($spec['expect'])) {
            $actual = $this->path($decoded, (string) ($spec['expect']['path'] ?? ''));
            $ok = in_array($actual, (array) ($spec['expect']['in'] ?? []), true);
        }

        $messageId = null;
        if (isset($spec['response_id'])) {
            $messageId = $this->path($decoded, (string) $spec['response_id']);
            if ($messageId === null && $response->header($spec['response_id'])) {
                $messageId = $response->header($spec['response_id']);
            }
            $messageId = is_scalar($messageId) ? (string) $messageId : null;
        }
        $text = isset($spec['response_text']) ? $this->path($decoded, (string) $spec['response_text']) : null;
        $usage = isset($spec['usage_path']) ? $this->path($decoded, (string) $spec['usage_path']) : null;

        $detail = $ok
            ? trim($label . ' succeeded' . ($messageId ? " (id {$messageId})" : ''))
            : $this->errorFrom($decoded, $body, $response->status());

        $result = $this->result($ok, $detail, $body, $response->status(), $start);
        $result['message_id'] = $messageId;
        $result['text'] = is_string($text) ? $text : null;
        $result['usage'] = is_numeric($usage) ? (int) $usage : null;

        return $result;
    }

    /** `{key}` → config value. A string that is exactly one placeholder keeps the value's type. */
    private function interpolate(mixed $value, array $vars): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$this->interpolate($key, $vars)] = $this->interpolate($item, $vars);
            }

            return $out;
        }
        if (! is_string($value)) {
            return $value;
        }
        if (preg_match('/^\{([a-zA-Z0-9_]+)\}$/', $value, $m) && array_key_exists($m[1], $vars)) {
            return $vars[$m[1]];
        }

        return preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function ($m) use ($vars) {
            $replacement = $vars[$m[1]] ?? '';

            return is_scalar($replacement) ? (string) $replacement : '';
        }, $value);
    }

    /**
     * SSRF guard: outbound calls to loopback/link-local/private ranges are refused in production
     * unless explicitly allowed (on-premise gateways, internal webhooks). DNS rebinding remains a
     * residual risk — host allow-listing is recommended for high-security deployments.
     */
    private function isPrivateTarget(string $url): bool
    {
        if (! app()->isProduction() || config('integrations.allow_private_hosts', false)) {
            return false;
        }
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return true;
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : @gethostbyname($host);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private function path(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $segment) {
            if (is_array($data) && array_key_exists($segment, $data)) {
                $data = $data[$segment];
            } elseif (is_array($data) && array_key_exists((int) $segment, $data)) {
                $data = $data[(int) $segment];
            } else {
                return null;
            }
        }

        return $data;
    }

    private function errorFrom(mixed $decoded, string $body, int $status): string
    {
        if (is_array($decoded)) {
            $message = $decoded['error']['message'] ?? $decoded['message'] ?? $decoded['error'] ?? $decoded['detail'] ?? null;
            if (is_array($message)) {
                $message = json_encode($message);
            }
            if (is_string($message) && $message !== '') {
                return "Provider rejected the request (HTTP {$status}): " . mb_substr($message, 0, 300);
            }
        }

        return "Provider returned HTTP {$status}." . ($body !== '' ? ' ' . mb_substr($body, 0, 200) : '');
    }

    private function safe(string $message): string
    {
        return CredentialCipher::redact(mb_substr($message, 0, 300), $this->config);
    }

    private function result(bool $ok, string $message, ?string $response = null, ?int $status = null, ?float $start = null): array
    {
        return [
            'ok' => $ok,
            'message' => $message,
            'response' => $response,
            'http_status' => $status,
            'message_id' => null,
            'duration_ms' => $start ? (int) round((microtime(true) - $start) * 1000) : 0,
            'usage' => null,
        ];
    }
}
