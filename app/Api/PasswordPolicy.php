<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Per-company password and sign-in rules, stored in `settings` under the company owner's user id.
 * Defaults equal the rules the app enforced before (8+ characters, 5 failed logins per minute).
 */
class PasswordPolicy
{
    public const DEFAULTS = [
        'passwordMinLength' => 8,
        'passwordRequireUpper' => false,
        'passwordRequireLower' => false,
        'passwordRequireNumber' => false,
        'passwordRequireSymbol' => false,
        'loginMaxAttempts' => 5,
        'logoutOnPasswordChange' => true,
    ];

    public static function get(?int $companyId): array
    {
        $out = self::DEFAULTS;
        if (! $companyId) {
            return $out;
        }
        $rows = DB::table('settings')->where('user_id', $companyId)->whereIn('key', array_keys(self::DEFAULTS))->pluck('value', 'key');
        foreach ($rows as $key => $value) {
            $out[$key] = is_bool(self::DEFAULTS[$key])
                ? in_array(strtolower((string) $value), ['1', 'true', 'on', 'yes'], true)
                : (int) $value;
        }

        return $out;
    }

    /** Validate + store; returns the saved policy. */
    public static function save(int $companyId, array $input): array
    {
        $policy = self::get($companyId);
        foreach (self::DEFAULTS as $key => $default) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if (is_bool($default)) {
                $policy[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } else {
                if (! is_numeric($value)) {
                    throw ValidationException::withMessages([$key => 'Must be a number.']);
                }
                $policy[$key] = (int) $value;
            }
        }
        if ($policy['passwordMinLength'] < 8 || $policy['passwordMinLength'] > 64) {
            throw ValidationException::withMessages(['passwordMinLength' => 'Minimum length must be between 8 and 64.']);
        }
        if ($policy['loginMaxAttempts'] < 3 || $policy['loginMaxAttempts'] > 20) {
            throw ValidationException::withMessages(['loginMaxAttempts' => 'Allowed failed attempts must be between 3 and 20.']);
        }
        foreach ($policy as $key => $value) {
            DB::table('settings')->updateOrInsert(
                ['user_id' => $companyId, 'key' => $key],
                ['value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value, 'updated_at' => now(), 'created_at' => now()],
            );
        }

        return $policy;
    }

    /** Throws a validation error (under $key) when the password breaks the company's policy. */
    public static function assert(string $password, ?int $companyId, string $key = 'password'): void
    {
        $p = self::get($companyId);
        $problems = [];
        if (mb_strlen($password) < $p['passwordMinLength']) {
            $problems[] = "at least {$p['passwordMinLength']} characters";
        }
        if ($p['passwordRequireUpper'] && ! preg_match('/\p{Lu}/u', $password)) {
            $problems[] = 'an uppercase letter';
        }
        if ($p['passwordRequireLower'] && ! preg_match('/\p{Ll}/u', $password)) {
            $problems[] = 'a lowercase letter';
        }
        if ($p['passwordRequireNumber'] && ! preg_match('/\d/', $password)) {
            $problems[] = 'a number';
        }
        if ($p['passwordRequireSymbol'] && ! preg_match('/[^\p{L}\d]/u', $password)) {
            $problems[] = 'a symbol';
        }
        if ($problems) {
            throw ValidationException::withMessages([$key => 'Password must contain ' . implode(', ', $problems) . '.']);
        }
    }

    /** Human description for help texts. */
    public static function describe(?int $companyId): string
    {
        $p = self::get($companyId);
        $parts = ["At least {$p['passwordMinLength']} characters"];
        foreach (['passwordRequireUpper' => 'an uppercase letter', 'passwordRequireLower' => 'a lowercase letter',
            'passwordRequireNumber' => 'a number', 'passwordRequireSymbol' => 'a symbol'] as $key => $text) {
            if ($p[$key]) {
                $parts[] = $text;
            }
        }

        return implode(', ', $parts) . '.';
    }
}
