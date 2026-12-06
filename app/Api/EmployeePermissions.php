<?php

namespace App\Api;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Core Employee Master permissions. Idempotent; run by the migration and by
 * OrgSetupPermissionSeeder (fresh installs seed roles after the migrations).
 *
 *   numbering_series CRUD           mirrored from the role's *-branches permissions (admin setup)
 *   view-sensitive-employee-data    unmasked Aadhaar / PAN / bank account / UAN / passport of others
 *   view-employee-medical           blood group, disability and medical notes of others
 *   override-employee-code          type an employee ID by hand instead of the numbering series
 * The three special permissions go to every tenant HR role (and the super admin role); company
 * owners always have them. Profile sections and job changes use the employees permissions.
 */
class EmployeePermissions
{
    public const SPECIAL = [
        'view-sensitive-employee-data' => ['employees', 'View Sensitive Employee Data', 'See unmasked Aadhaar, PAN, bank, UAN and passport numbers'],
        'view-employee-medical' => ['employees', 'View Employee Medical Data', 'See blood group, disability and medical notes'],
        'override-employee-code' => ['employees', 'Override Employee Code', 'Enter employee IDs manually instead of the numbering series'],
    ];

    private const ACTIONS = ['manage', 'manage-any', 'manage-own', 'view', 'create', 'edit', 'delete'];

    public static function sync(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $now = now();
        $insert = function (string $name, string $module, string $label, string $description) use ($now) {
            if (! DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name' => $name, 'module' => $module, 'label' => $label, 'description' => $description,
                    'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            }
        };
        foreach (self::ACTIONS as $action) {
            $label = ucwords(str_replace('-', ' ', $action)) . ' Numbering Series';
            $insert("{$action}-numbering-series", 'numbering_series', $label, $label);
        }
        foreach (self::SPECIAL as $name => [$module, $label, $description]) {
            $insert($name, $module, $label, $description);
        }

        $pivot = 'role_has_permissions';
        $byName = DB::table('permissions')->where('guard_name', 'web')->pluck('id', 'name');
        foreach (self::ACTIONS as $action) {
            $source = $byName["{$action}-branches"] ?? null;
            $target = $byName["{$action}-numbering-series"] ?? null;
            if ($source && $target) {
                foreach (DB::table($pivot)->where('permission_id', $source)->pluck('role_id') as $roleId) {
                    DB::table($pivot)->insertOrIgnore(['permission_id' => $target, 'role_id' => $roleId]);
                }
            }
        }
        $roles = DB::table('roles')->whereIn('name', ['hr', 'superadmin'])->pluck('id');
        foreach (array_keys(self::SPECIAL) as $name) {
            foreach ($roles as $roleId) {
                DB::table($pivot)->insertOrIgnore(['permission_id' => $byName[$name], 'role_id' => $roleId]);
            }
        }
        $super = DB::table('roles')->where('name', 'superadmin')->value('id');
        if ($super) {
            foreach (DB::table('permissions')->where('module', 'numbering_series')->pluck('id') as $id) {
                DB::table($pivot)->insertOrIgnore(['permission_id' => $id, 'role_id' => $super]);
            }
        }
        Cache::forget('spatie.permission.cache');
    }

    public static function remove(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $ids = DB::table('permissions')->where('module', 'numbering_series')
            ->orWhereIn('name', array_keys(self::SPECIAL))->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        Cache::forget('spatie.permission.cache');
    }
}
