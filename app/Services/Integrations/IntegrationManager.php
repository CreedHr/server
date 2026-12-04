<?php

namespace App\Services\Integrations;

use App\Api\ApiContext;
use App\Models\Integration;
use App\Models\IntegrationLog;
use App\Models\IntegrationProvider;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tenant-aware orchestration for provider configurations: plan gating, limits, masked reads,
 * validated saves, connection tests and resolution of the provider a channel should use.
 */
class IntegrationManager
{
    public const MASK = '••••••••';

    /** The tenant whose configurations these are (company owner; the super admin's own id for platform rows). */
    public static function ownerId(ApiContext $ctx): int
    {
        return (int) ($ctx->companyId ?? $ctx->user->id);
    }

    public static function platformOwnerId(): ?int
    {
        return User::where('type', 'superadmin')->value('id');
    }

    /** @return array{name:?string, categories:string[], max_integrations:int}|null */
    public static function planFor(int $ownerId): ?array
    {
        $plan = DB::table('users as c')->join('plans as p', 'p.id', '=', 'c.plan_id')
            ->where('c.id', $ownerId)
            ->first(['p.name', 'p.integration_categories', 'p.max_integrations', 'p.enable_chatgpt']);

        if (! $plan) {
            return null;
        }

        $stored = json_decode((string) ($plan->integration_categories ?? ''), true);
        if (is_array($stored)) {
            $allowed = array_values(array_intersect($stored, IntegrationRegistry::categoryKeys()));
        } else {
            // backward compatible with plans created before integration gating existed
            $allowed = array_values(array_diff(IntegrationRegistry::categoryKeys(), ['ai']));
            if (in_array(strtolower((string) $plan->enable_chatgpt), ['on', '1', 'true', 'yes'], true)) {
                $allowed[] = 'ai';
            }
        }

        return [
            'name' => $plan->name,
            'categories' => $allowed,
            'max_integrations' => (int) ($plan->max_integrations ?? 0),
        ];
    }

    /** @return string[] categories the tenant may connect */
    public static function allowedCategories(ApiContext $ctx): array
    {
        if ($ctx->isSuperAdmin()) {
            return IntegrationRegistry::categoryKeys();
        }

        return self::planFor(self::ownerId($ctx))['categories'] ?? [];
    }

    public static function canUseCategory(ApiContext $ctx, string $category): bool
    {
        return in_array($category, self::allowedCategories($ctx), true);
    }

    public static function planSummary(ApiContext $ctx): array
    {
        $plan = $ctx->isSuperAdmin() ? null : self::planFor(self::ownerId($ctx));
        $used = Integration::where('company_id', self::ownerId($ctx))->where('is_platform', false)->count();

        return [
            'name' => $ctx->isSuperAdmin() ? 'Platform' : ($plan['name'] ?? null),
            'categories' => self::allowedCategories($ctx),
            'max_integrations' => $plan['max_integrations'] ?? 0,
            'used' => $used,
        ];
    }

    public static function assertCategoryAllowed(ApiContext $ctx, string $category): void
    {
        if (self::canUseCategory($ctx, $category)) {
            return;
        }
        $label = IntegrationRegistry::categories()[$category]['label'] ?? $category;
        throw ValidationException::withMessages([
            'category' => "{$label} integrations are not included in your plan. Upgrade the plan to connect one.",
        ]);
    }

    public static function connections(ApiContext $ctx)
    {
        return Integration::with('provider')
            ->where('company_id', self::ownerId($ctx))
            ->where('is_platform', $ctx->isSuperAdmin())
            ->orderByDesc('id')
            ->get();
    }

    /** The active connection for a channel, falling back to a platform-wide provider. */
    public static function resolveForChannel(int $companyId, string $channel, ?int $preferId = null): ?Integration
    {
        // a downgraded/expired plan immediately stops use of categories it no longer includes
        $category = self::categoryForChannel($channel);
        $plan = self::planFor($companyId);
        if ($plan !== null && ! in_array($category, $plan['categories'], true)) {
            return null;
        }

        $base = Integration::with('provider')
            ->where('status', 'active')
            ->whereHas('provider', fn ($q) => $q->where('category', self::categoryForChannel($channel)));

        if ($preferId) {
            $chosen = (clone $base)->where('id', $preferId)->where('company_id', $companyId)->first();
            if ($chosen) {
                return $chosen;
            }
        }

        $own = (clone $base)->where('company_id', $companyId)->where('is_platform', false)->orderByDesc('id')->first();
        if ($own) {
            return $own;
        }

        return (clone $base)->where('is_platform', true)->orderByDesc('id')->first();
    }

    public static function categoryForChannel(string $channel): string
    {
        foreach (IntegrationRegistry::categories() as $key => $meta) {
            if (($meta['channel'] ?? null) === $channel) {
                return $key;
            }
        }

        return $channel;
    }

    /** Values for the settings UI: every field, with secret values masked. */
    public static function maskedValues(Integration $integration): array
    {
        $config = $integration->config();
        $values = [];
        foreach ((array) $integration->provider?->fields as $field) {
            $key = $field['key'] ?? null;
            if (! $key) {
                continue;
            }
            $value = $config[$key] ?? null;
            if (! empty($field['secret']) && $value !== null && $value !== '') {
                $value = self::MASK;
            }
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * Create or update a connection. Secret fields left masked/blank keep their stored value,
     * so editing a provider never requires re-typing credentials.
     */
    public static function save(ApiContext $ctx, array $data, ?Integration $existing = null): Integration
    {
        $slug = (string) ($data['provider_slug'] ?? $existing?->provider?->slug ?? '');
        $provider = IntegrationRegistry::provider($slug);
        if (! $provider) {
            throw ValidationException::withMessages(['provider_slug' => 'Choose a supported provider.']);
        }
        self::assertCategoryAllowed($ctx, $provider->category);

        $owner = self::ownerId($ctx);
        $isPlatform = $ctx->isSuperAdmin();

        if ($existing === null) {
            $found = Integration::withTrashed()->where('company_id', $owner)->where('provider_id', $provider->id)->first();
            if ($found && $found->trashed()) {
                $found->restore();
                $existing = $found;
            } elseif ($found) {
                throw ValidationException::withMessages(['provider_slug' => "{$provider->name} is already configured. Edit the existing connection instead."]);
            }
        }
        if ($existing === null) {
            $plan = $isPlatform ? null : self::planFor($owner);
            $max = (int) ($plan['max_integrations'] ?? 0);
            $used = Integration::where('company_id', $owner)->where('is_platform', false)->count();
            if ($max > 0 && $used >= $max) {
                throw ValidationException::withMessages(['provider_slug' => "Your plan allows {$max} integration(s). Remove one or upgrade the plan."]);
            }
            $existing = new Integration([
                'company_id' => $owner,
                'provider_id' => $provider->id,
                'is_platform' => $isPlatform,
                'created_by' => $ctx->user->id,
                'usage_count' => 0,
                'limits' => [],
            ]);
        } elseif ((int) $existing->company_id !== $owner) {
            abort(404, 'Integration not found.');
        }

        $input = (array) ($data['values'] ?? []);
        $current = $existing->config();
        $values = [];
        $errors = [];

        foreach ((array) $provider->fields as $field) {
            $key = (string) ($field['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $incoming = $input[$key] ?? null;
            $isSecret = ! empty($field['secret']);
            if ($isSecret && ($incoming === null || $incoming === '' || $incoming === self::MASK)) {
                if (isset($current[$key])) {
                    $values[$key] = $current[$key];
                } elseif (! empty($field['required'])) {
                    $errors[$key] = ($field['label'] ?? $key) . ' is required.';
                }
                continue;
            }
            if ($incoming === null || $incoming === '') {
                if (isset($current[$key]) && $current[$key] !== '' && $current[$key] !== null) {
                    // partial updates keep values the client did not resend
                    $values[$key] = $current[$key];
                } elseif (! empty($field['required'])) {
                    $errors[$key] = ($field['label'] ?? $key) . ' is required.';
                } elseif (isset($field['default'])) {
                    $values[$key] = self::cast($field, $field['default']);
                }
                continue;
            }
            $casted = self::cast($field, $incoming);
            if (($field['type'] ?? 'text') === 'number' && ! is_numeric($casted)) {
                $errors[$key] = ($field['label'] ?? $key) . ' must be a number.';
                continue;
            }
            if (($field['type'] ?? 'text') === 'select' && ! in_array((string) $casted, (array) ($field['options'] ?? []), true)) {
                $errors[$key] = 'Choose a valid ' . strtolower((string) ($field['label'] ?? $key)) . '.';
                continue;
            }
            $values[$key] = $casted;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $status = in_array(($data['status'] ?? null), ['active', 'inactive'], true)
            ? $data['status']
            : ($existing->status ?: 'inactive');
        if ($status === 'active') {
            self::assertCategoryAllowed($ctx, $provider->category);
        }

        $existing->name = trim((string) ($data['name'] ?? $existing->name ?? $provider->name)) ?: $provider->name;
        $existing->status = $status;
        $existing->last_error = null;
        $existing->putConfig($values);
        $existing->save();

        return $existing->fresh(['provider']);
    }

    private static function cast(array $field, mixed $value): mixed
    {
        return match ($field['type'] ?? 'text') {
            'number' => is_numeric($value) ? (str_contains((string) $value, '.') ? (float) $value : (int) $value) : $value,
            'switch' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => is_scalar($value) ? trim((string) $value) : $value,
        };
    }

    /** Run the provider's connection test (optionally delivering one real test message). */
    public static function test(ApiContext $ctx, Integration $integration, ?string $to = null): array
    {
        if ((int) $integration->company_id !== self::ownerId($ctx)) {
            abort(404, 'Integration not found.');
        }
        $channel = IntegrationRegistry::channelOf($integration->provider);
        $adapter = AdapterFactory::make($integration->provider);
        $config = $integration->config();
        // a recipient means "deliver one real test message", which also verifies credentials
        $result = ($to && in_array($channel, ['sms', 'whatsapp', 'email'], true))
            ? $adapter->send($config, [
                'to' => $to, 'subject' => config('app.name') . ' integration test',
                'body' => 'This is a test message from ' . config('app.name') . '. Your ' . $integration->provider->name . ' integration works.',
                'event' => 'integration.test',
            ])
            : $adapter->test($config, ['to' => $to, 'channel' => $channel]);

        $integration->forceFill([
            'last_tested_at' => now(),
            'last_test_status' => $result['ok'] ? 'success' : 'failed',
            'last_error' => $result['ok'] ? null : mb_substr($result['message'], 0, 1000),
        ])->save();

        IntegrationLog::create([
            'company_id' => $integration->company_id,
            'integration_id' => $integration->id,
            'category' => $integration->provider->category,
            'provider' => $integration->provider->slug,
            'channel' => $channel,
            'event' => 'integration.test',
            'recipient' => $to,
            'status' => $result['ok'] ? 'success' : 'failed',
            'http_status' => $result['http_status'] ?? null,
            'error' => $result['ok'] ? null : mb_substr($result['message'], 0, 2000),
            'response' => $result['response'] ?? null,
            'duration_ms' => $result['duration_ms'] ?? null,
            'meta' => ['test' => true],
        ]);

        return $result;
    }

    public static function log(array $attributes): void
    {
        try {
            IntegrationLog::create($attributes);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
