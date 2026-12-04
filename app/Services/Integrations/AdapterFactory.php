<?php

namespace App\Services\Integrations;

use App\Models\IntegrationProvider;
use App\Services\Integrations\Contracts\IntegrationAdapter;
use App\Services\Integrations\Providers\HttpAdapter;
use App\Services\Integrations\Providers\S3Adapter;
use App\Services\Integrations\Providers\SesAdapter;
use App\Services\Integrations\Providers\SmtpAdapter;
use App\Services\Integrations\Providers\SocketAdapter;
use InvalidArgumentException;

/** Resolves the adapter declared by a provider (config/integrations.php → `adapter`). */
class AdapterFactory
{
    public static function make(IntegrationProvider|string $provider): IntegrationAdapter
    {
        $slug = is_string($provider) ? $provider : (string) $provider->slug;
        $adapter = (string) config("integrations.providers.{$slug}.adapter", 'http');

        return match ($adapter) {
            'http' => new HttpAdapter(self::manifest($slug)),
            'smtp' => new SmtpAdapter(),
            'ses' => new SesAdapter(),
            's3' => new S3Adapter(),
            'socket' => new SocketAdapter(),
            default => throw new InvalidArgumentException("Unknown integration adapter [{$adapter}]."),
        };
    }

    /** The declarative manifest (test/send request specs) of a provider. */
    public static function manifest(string $slug): array
    {
        return (array) config("integrations.providers.{$slug}", []);
    }
}
