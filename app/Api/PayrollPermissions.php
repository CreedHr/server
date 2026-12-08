<?php

namespace App\Api;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll control permissions (maker-checker). Idempotent; run by the payroll migration and by
 * OrgSetupPermissionSeeder (fresh installs seed roles after the migrations). Every role that may
 * process payroll runs receives them; maker-checker still requires a second person to approve.
 * The new payroll masters reuse the existing salary / payroll permissions (see PermissionMap).
 */
class PayrollPermissions
{
    public const SPECIAL = [
        'approve-payroll-runs' => ['payroll_runs', 'Approve Payroll Runs', 'Approve or reject a submitted payroll (checker)'],
        'reopen-payroll-runs' => ['payroll_runs', 'Reopen Payroll Runs', 'Reopen an approved or locked payroll with a reason'],
        'rollback-payroll-runs' => ['payroll_runs', 'Roll Back Payroll Runs', 'Request or approve rolling a payroll back to draft'],
    ];

    public static function sync(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $now = now();
        foreach (self::SPECIAL as $name => [$module, $label, $description]) {
            if (! DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name' => $name, 'module' => $module, 'label' => $label, 'description' => $description,
                    'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        $byName = DB::table('permissions')->where('guard_name', 'web')->pluck('id', 'name');
        $source = $byName['process-payroll-runs'] ?? null;
        if ($source) {
            foreach (DB::table('role_has_permissions')->where('permission_id', $source)->pluck('role_id') as $roleId) {
                foreach (array_keys(self::SPECIAL) as $name) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $byName[$name], 'role_id' => $roleId]);
                }
            }
        }
        Cache::forget('spatie.permission.cache');
    }
}
