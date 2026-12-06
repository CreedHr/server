<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Field-level security (role_field_permissions): per role, module and field the access is
 *   edit   – default, no row stored
 *   read   – shown, never written
 *   hidden – removed from reads and writes
 * Company owners and the super admin are never restricted.
 */
class FieldAccess
{
    public const LEVELS = ['edit', 'read', 'hidden'];

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('role_field_permissions');
    }

    /** Role ids of the caller's active role (inside their company). */
    public static function activeRoleIds(ApiContext $ctx): array
    {
        return DB::table('model_has_roles as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.model_id', $ctx->user->id)->where('m.model_type', 'like', '%User')
            ->where('r.name', $ctx->activeRole)
            ->where(fn ($w) => $w->whereNull('r.created_by')->orWhereIn('r.created_by', $ctx->companyUserIds ?: [0]))
            ->pluck('r.id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<string, string> field => read|hidden for the caller on a module */
    public static function forContext(ApiContext $ctx, string $module): array
    {
        if (! self::ready() || in_array($ctx->tier, ['company', 'superadmin'], true)) {
            return [];
        }
        $cacheKey = $ctx->user->id . '|' . $ctx->activeRole . '|' . $module;
        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }
        $roleIds = self::activeRoleIds($ctx);
        $out = [];
        if ($roleIds) {
            $rows = DB::table('role_field_permissions')->whereIn('role_id', $roleIds)->where('module', $module)->get(['field_key', 'access']);
            foreach ($rows as $row) {
                // most restrictive wins when legacy data gives one name several role rows
                if (($out[$row->field_key] ?? null) !== 'hidden') {
                    $out[$row->field_key] = $row->access;
                }
            }
        }

        return self::$cache[$cacheKey] = $out;
    }

    /** @return array<string, array<string, string>> module => field => access for one role */
    public static function forRole(int $roleId): array
    {
        if (! self::ready()) {
            return [];
        }
        $out = [];
        foreach (DB::table('role_field_permissions')->where('role_id', $roleId)->get() as $row) {
            $out[$row->module][$row->field_key] = $row->access;
        }

        return $out;
    }

    /** Replace one role's restrictions for one module. */
    public static function saveForRole(int $roleId, int $companyId, string $module, array $fields): void
    {
        DB::table('role_field_permissions')->where('role_id', $roleId)->where('module', $module)->delete();
        $rows = [];
        foreach ($fields as $key => $access) {
            if (in_array($access, ['read', 'hidden'], true)) {
                $rows[] = ['company_id' => $companyId, 'role_id' => $roleId, 'module' => $module, 'field_key' => (string) $key,
                    'access' => $access, 'created_at' => now(), 'updated_at' => now()];
            }
        }
        if ($rows) {
            DB::table('role_field_permissions')->insert($rows);
        }
        self::$cache = [];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
