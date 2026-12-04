<?php

namespace App\Services\Integrations;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * Encryption-at-rest for integration credentials.
 *
 * Uses the application key (AES-256 via Laravel's encrypter). Ciphertext is stored in the
 * `integrations.credentials` / `webhook_endpoints.secret` columns and never returned by the API.
 */
class CredentialCipher
{
    public static function encrypt(array $values): string
    {
        return self::encryptString((string) json_encode($values));
    }

    /** Missing or undecryptable payloads (old key) read as an empty configuration, never a crash. */
    public static function decrypt(?string $payload): array
    {
        $plain = self::decryptString($payload);
        if ($plain === null || $plain === '') {
            return [];
        }
        $values = json_decode($plain, true);

        return is_array($values) ? $values : [];
    }

    public static function encryptString(string $plain): string
    {
        return Crypt::encryptString($plain);
    }

    public static function decryptString(?string $payload): ?string
    {
        if ($payload === null || $payload === '') {
            return null;
        }
        try {
            return Crypt::decryptString($payload);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * Strip secret values from provider responses/errors before they are stored or shown.
     * Only keys that name a credential are redacted, so hosts, URLs and IDs stay readable.
     */
    public static function redact(string $text, array $config): string
    {
        foreach ($config as $key => $value) {
            if (! is_string($value) || mb_strlen($value) < 6) {
                continue;
            }
            if (! preg_match('/(secret|token|password|api_key|authkey|private_key)/i', (string) $key)) {
                continue;
            }
            $text = str_replace($value, '••••••', $text);
        }

        return $text;
    }
}
