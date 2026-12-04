<?php

namespace App\Services\Integrations;

use App\Models\IntegrationProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read access to the provider catalog. Definitions live in config/integrations.php; rows in
 * `integration_providers` make them queryable and let the catalog be re-synced on upgrade.
 */
class IntegrationRegistry
{
    public static function categories(): array
    {
        return (array) config('integrations.categories', []);
    }

    public static function categoryKeys(): array
    {
        return array_keys(self::categories());
    }

    public static function definition(string $slug): array
    {
        return (array) config("integrations.providers.{$slug}", []);
    }

    /** @return Collection<int, IntegrationProvider> */
    public static function providers(?string $category = null): Collection
    {
        $query = IntegrationProvider::query()->where('is_active', true);
        if ($category !== null) {
            $query->where('category', $category);
        }

        return $query->orderBy('sort')->orderBy('name')->get();
    }

    public static function provider(string $slug): ?IntegrationProvider
    {
        return IntegrationProvider::where('slug', $slug)->where('is_active', true)->first();
    }

    /** The channel a provider's category delivers on (sms, whatsapp, email, ai, payment…). */
    public static function channelOf(IntegrationProvider $provider): string
    {
        return (string) (self::categories()[$provider->category]['channel'] ?? $provider->category);
    }

    /** Upsert the catalog from config (used by `php artisan integrations:sync`). */
    public static function sync(): int
    {
        $providers = (array) config('integrations.providers', []);
        $count = 0;
        foreach (array_values($providers) as $sort => $provider) {
            IntegrationProvider::updateOrCreate(
                ['slug' => $provider['slug']],
                [
                    'category' => $provider['category'],
                    'name' => $provider['name'],
                    'vendor' => $provider['vendor'] ?? null,
                    'description' => $provider['description'] ?? null,
                    'fields' => $provider['fields'] ?? [],
                    'capabilities' => $provider['capabilities'] ?? [],
                    'docs_url' => $provider['docs_url'] ?? null,
                    'is_active' => true,
                    'sort' => $sort,
                ]
            );
            $count++;
        }

        $now = now();
        foreach ((array) config('integrations.templates', []) as $key => $channels) {
            foreach ($channels as $channel => $template) {
                $exists = DB::table('notification_templates')->whereNull('company_id')
                    ->where('key', $key)->where('channel', $channel)->exists();
                if (! $exists) {
                    DB::table('notification_templates')->insert([
                        'company_id' => null, 'key' => $key, 'channel' => $channel,
                        'subject' => $template['subject'] ?? null, 'body' => $template['body'],
                        'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }

        return $count;
    }
}
