<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Company audit trail (audit_logs). Writing a log line must never break the action being logged,
 * so every failure is reported and swallowed.
 */
class AuditLog
{
    /** Keys whose values are never stored. */
    private const SECRET = ['password', 'password_confirmation', 'current_password', 'token', 'secret', 'google2fa_secret'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('audit_logs');
    }

    /**
     * @param array<string, array{0:mixed,1:mixed}|mixed> $changes field => [old, new] (or a plain value)
     */
    public static function record(
        string $event,
        ?string $module = null,
        string|int|null $recordId = null,
        ?string $description = null,
        array $changes = [],
        ?User $actor = null,
        ?int $companyId = null,
    ): void {
        try {
            if (! self::ready()) {
                return;
            }
            $actor ??= auth()->user();
            if ($companyId === null && $actor) {
                $companyId = ActiveRole::companyId($actor);
            }
            $request = request();
            // actions in a platform support session are labelled for the client
            $support = $actor && SupportAccess::ready() ? SupportAccess::session($actor) : null;
            $userName = $support ? (($support['agent']->name ?? 'Platform') . ' (platform support)') : $actor?->name;
            DB::table('audit_logs')->insert([
                'company_id' => $companyId,
                'user_id' => $actor?->id,
                'user_name' => $userName,
                'event' => mb_substr($event, 0, 40),
                'module' => $module ? mb_substr($module, 0, 60) : null,
                'record_id' => $recordId === null ? null : mb_substr((string) $recordId, 0, 40),
                'description' => $description ? mb_substr($description, 0, 500) : null,
                'changes' => $changes ? json_encode(self::mask($changes), JSON_UNESCAPED_UNICODE) : null,
                'ip' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
                'created_at' => now(),
            ] + (SchemaCache::hasColumn('audit_logs', 'via_support') ? ['via_support' => $support !== null] : []));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** field => [old, new] for every key whose value changed (both flat SPA rows). */
    public static function diff(array $before, array $after): array
    {
        $out = [];
        foreach ($after as $key => $value) {
            if (str_starts_with((string) $key, '_')) {
                continue;
            }
            $old = $before[$key] ?? null;
            if ((string) $old !== (string) $value) {
                $out[$key] = [$old, $value];
            }
        }

        return $out;
    }

    private static function mask(array $changes): array
    {
        foreach ($changes as $key => $value) {
            if (in_array(strtolower((string) $key), self::SECRET, true)) {
                $changes[$key] = '***';
            }
        }

        return $changes;
    }
}
