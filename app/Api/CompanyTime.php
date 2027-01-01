<?php

namespace App\Api;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 #0002 — the company's time zone (Settings → System → Timezone) is the clock of its requests.
 *
 * Every API request runs in the time zone saved by the caller's company (the platform's for signed-out pages and the
 * super admin): PHP's default zone, config('app.timezone') and the database session zone. So "now", "today", clock-in
 * times, late marks, leave / holiday dates and new timestamps are the company's local time. Stored values are plain
 * local date-times, as before; companies left on UTC behave exactly as they did.
 */
class CompanyTime
{
    public const SETTING = 'defaultTimezone';

    /** The saved, valid time zone of an owner (company or super admin), else the server's. */
    public static function zoneFor(?int $ownerId): string
    {
        $fallback = (string) env('APP_TIMEZONE', 'UTC');
        if (! $ownerId) {
            return $fallback;
        }

        return Cache::remember("company-tz:{$ownerId}", 600, function () use ($ownerId, $fallback) {
            $zone = DB::table('settings')->where('user_id', $ownerId)->where('key', self::SETTING)->value('value');

            return self::valid($zone) ? $zone : $fallback;
        });
    }

    public static function valid(?string $zone): bool
    {
        return $zone !== null && $zone !== '' && in_array($zone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true);
    }

    /** The owner whose settings apply to a signed-in user: their company, or themselves (company / super admin). */
    public static function ownerOf(object $user): int
    {
        if (($user->type ?? null) === 'superadmin') {
            return (int) $user->id;
        }

        return (int) (companyId($user->id) ?? $user->id);
    }

    public static function platformOwner(): ?int
    {
        return Cache::remember('company-tz:platform-owner', 600, fn () => DB::table('users')->where('type', 'superadmin')->orderBy('id')->value('id'));
    }

    /** Makes $zone the clock for the rest of this request (PHP, Laravel and the database session). */
    public static function apply(string $zone): void
    {
        if (! self::valid($zone)) {
            return;
        }
        date_default_timezone_set($zone);
        config(['app.timezone' => $zone]);
        try {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'pgsql') {
                DB::statement("SET TIME ZONE '" . str_replace("'", '', $zone) . "'");
            } elseif ($driver === 'mysql' || $driver === 'mariadb') {
                DB::statement('SET time_zone = ?', [(new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('P')]);
            }
        } catch (\Throwable) {
            // the database zone only affects SQL current_date; PHP's clock is already set
        }
    }

    /** Applies the time zone of a company (e.g. a biometric device's company on the public punch endpoint). */
    public static function useCompany(int $companyId): void
    {
        self::apply(self::zoneFor($companyId));
    }

    public static function forget(int $ownerId): void
    {
        Cache::forget("company-tz:{$ownerId}");
    }

    /** "(GMT+05:30)" for a zone right now (daylight saving included). */
    public static function offset(string $zone): string
    {
        return '(GMT' . (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('P') . ')';
    }
}
