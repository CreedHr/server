<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 2 row 146 — one permission matrix per module: View / Add / Edit / Delete / Approve / Reject / Export.
 *
 * - View / Add / Edit / Delete are the existing view- / create- / edit- / delete-{slug} permissions.
 * - Approve / Reject: every approval-type row action ("approve", or "verify" next to "reject"; "reject",
 *   "sendBack") is checked against approve-{slug} / reject-{slug} for the staff tier, so ticking or
 *   unticking them on the role is what decides (before, several approvals checked only the edit right).
 * - Export: export-{slug} unlocks GET /modules/{key}/export (CSV of the list the account can see).
 *
 * install() creates the missing approve- / reject- / export- permissions and grants them to every role
 * that could already do the same thing, so nobody loses or gains access when it runs.
 */
class RoleAccess
{
    public const COLUMNS = ['view' => 'View', 'add' => 'Add', 'edit' => 'Edit', 'delete' => 'Delete', 'approve' => 'Approve', 'reject' => 'Reject', 'export' => 'Export'];

    private static ?array $existing = null;

    /** Permission slug of a module (leave → leave-applications), or null when it has no such set. */
    public static function slug(string $key, array $def): ?string
    {
        if (! empty($def['platform'])) {
            return null;
        }
        $create = PermissionMap::for($key, (string) ($def['table'] ?? ''))['create'][0] ?? null;
        if ($create === 'manage-trip-expenses') {
            return 'trip-expenses';
        }

        return $create && str_starts_with($create, 'create-') ? substr($create, 7) : null;
    }

    /** approve | reject | null for a row action. */
    public static function kind(array $def, string $actionKey): ?string
    {
        $actions = $def['rowActions'] ?? [];
        if ($actionKey === 'approve' || ($actionKey === 'verify' && isset($actions['reject']))) {
            return 'approve';
        }
        if ($actionKey === 'reject' || $actionKey === 'sendBack') {
            return 'reject';
        }

        return null;
    }

    public static function exists(string $permission): bool
    {
        self::$existing ??= array_fill_keys(DB::table('permissions')->where('guard_name', 'web')->pluck('name')->all(), true);

        return isset(self::$existing[$permission]);
    }

    public static function flush(): void
    {
        self::$existing = null;
    }

    /** The matrix permission an approval-type action needs, or null to keep the action's own rule. */
    public static function actionPermission(string $key, array $def, string $actionKey): ?string
    {
        $kind = self::kind($def, $actionKey);
        $slug = $kind ? self::slug($key, $def) : null;
        $perm = $slug ? "{$kind}-{$slug}" : null;

        return $perm && self::exists($perm) ? $perm : null;
    }

    public static function exportPermission(string $key, array $def): ?string
    {
        $slug = self::slug($key, $def);

        return $slug && self::exists("export-{$slug}") ? "export-{$slug}" : null;
    }

    /** Matrix column of a permission name inside its group, or null ("other actions"). */
    public static function column(string $name): ?string
    {
        if (str_starts_with($name, 'recruitment.')) {
            return match (substr($name, 12)) { 'view' => 'view', 'create' => 'add', 'edit' => 'edit', 'delete' => 'delete', default => null };
        }
        foreach (['view-' => 'view', 'create-' => 'add', 'edit-' => 'edit', 'delete-' => 'delete', 'approve-' => 'approve', 'reject-' => 'reject', 'export-' => 'export'] as $prefix => $col) {
            if (str_starts_with($name, $prefix)) {
                return $col;
            }
        }

        return null;
    }

    /**
     * Create approve- / reject- / export- permissions where modules need them and grant them to the roles
     * that can already do the same. Safe to run again.
     *
     * @return array{created:int, granted:int}
     */
    public static function install(): array
    {
        $created = 0;
        $granted = 0;
        $roles = DB::table('roles')->where('guard_name', 'web')->whereNotIn('name', ['superadmin', 'company'])->get(['id', 'name']);
        $roleHas = function (int $roleId, array $names): bool {
            return $names && DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('rp.role_id', $roleId)->whereIn('p.name', $names)->exists();
        };
        $ensure = function (string $name, string $slug) use (&$created): ?int {
            $id = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
            if ($id) {
                return (int) $id;
            }
            $module = DB::table('permissions')->where('guard_name', 'web')
                ->whereIn('name', ["view-{$slug}", "create-{$slug}", "edit-{$slug}", "manage-{$slug}"])->value('module');
            if (! $module) {
                return null; // no permission group to attach it to
            }
            [$verb] = explode('-', $name, 2);
            $created++;

            return (int) DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'web', 'module' => $module,
                'label' => ucfirst($verb) . ' ' . Str::headline($slug), 'created_at' => now(), 'updated_at' => now()]);
        };
        $grant = function (int $roleId, int $permId) use (&$granted) {
            $granted += DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permId]);
        };

        $exportDone = [];
        foreach (ModuleRegistry::all() as $key => $def) {
            $slug = self::slug($key, $def);
            if (! $slug) {
                continue;
            }
            $map = PermissionMap::for($key, (string) ($def['table'] ?? ''));
            // approval-type actions: whoever passed the old check keeps the right
            foreach (($def['rowActions'] ?? []) as $actionKey => $spec) {
                $kind = self::kind($def, (string) $actionKey);
                if (! $kind) {
                    continue;
                }
                $permId = $ensure("{$kind}-{$slug}", $slug);
                if (! $permId) {
                    continue;
                }
                $old = array_values(array_filter((array) ($spec['permission'] ?? []))) ?: $map['update'];
                foreach ($roles as $role) {
                    // employees approve nothing (the employee tier never runs admin actions)
                    if (! self::isEmployeeRole((string) $role->name) && $roleHas((int) $role->id, $old)) {
                        $grant((int) $role->id, $permId);
                    }
                }
            }
            // export: roles that can read the module (employee roles excluded)
            if (! isset($exportDone[$slug]) && self::existsFresh("view-{$slug}")) {
                $exportDone[$slug] = true;
                $permId = $ensure("export-{$slug}", $slug);
                if ($permId) {
                    foreach ($roles as $role) {
                        if (! self::isEmployeeRole((string) $role->name) && $roleHas((int) $role->id, $map['read'])) {
                            $grant((int) $role->id, $permId);
                        }
                    }
                }
            }
        }
        self::flush();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return ['created' => $created, 'granted' => $granted];
    }

    private static function existsFresh(string $name): bool
    {
        return DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists();
    }

    public static function isEmployeeRole(string $name): bool
    {
        return $name === 'employee' || (bool) preg_match('/^c\d+-employee$/', $name);
    }
}
