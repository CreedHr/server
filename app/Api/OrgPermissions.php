<?php

namespace App\Api;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permissions of the Organization Setup masters (view / manage / manage-any / manage-own / create /
 * edit / delete). Every role keeps the same reach on the new masters as it has on branches.
 * Idempotent: run by the organization-setup migration and by OrgSetupPermissionSeeder (fresh
 * installs, where the roles are seeded after the migrations).
 */
class OrgPermissions
{
    public const TABLES = [
        'legal_entities' => 'Legal Entities', 'business_units' => 'Business Units', 'cost_centers' => 'Cost Centres',
        'job_families' => 'Job Families', 'job_levels' => 'Job Levels', 'grades' => 'Grades',
        'employment_types' => 'Employment Types', 'positions' => 'Positions', 'employment_rules' => 'Probation & Notice Rules',
    ];

    public const ACTIONS = ['manage', 'manage-any', 'manage-own', 'view', 'create', 'edit', 'delete'];

    public static function sync(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $now = now();
        foreach (self::TABLES as $table => $title) {
            $slug = str_replace('_', '-', $table);
            foreach (self::ACTIONS as $action) {
                $name = "{$action}-{$slug}";
                if (DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                    continue;
                }
                $label = ucwords(str_replace('-', ' ', $action)) . ' ' . $title;
                DB::table('permissions')->insert([
                    'name' => $name, 'module' => $table, 'label' => $label, 'description' => $label,
                    'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        // roles keep the same reach on the new masters as they have on branches
        $pivot = 'role_has_permissions';
        $byName = DB::table('permissions')->where('guard_name', 'web')->pluck('id', 'name');
        foreach (self::ACTIONS as $action) {
            $source = $byName["{$action}-branches"] ?? null;
            if (! $source) {
                continue;
            }
            $roleIds = DB::table($pivot)->where('permission_id', $source)->pluck('role_id');
            foreach (array_keys(self::TABLES) as $table) {
                $target = $byName["{$action}-" . str_replace('_', '-', $table)] ?? null;
                if (! $target) {
                    continue;
                }
                foreach ($roleIds as $roleId) {
                    DB::table($pivot)->insertOrIgnore(['permission_id' => $target, 'role_id' => $roleId]);
                }
            }
        }
        $super = DB::table('roles')->where('name', 'superadmin')->value('id');
        if ($super) {
            foreach (DB::table('permissions')->whereIn('module', array_keys(self::TABLES))->pluck('id') as $id) {
                DB::table($pivot)->insertOrIgnore(['permission_id' => $id, 'role_id' => $super]);
            }
        }
        Cache::forget('spatie.permission.cache');
    }
}
