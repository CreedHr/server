<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who is calling the API and which tenant (company) they belong to.
 *
 * Role tiers used by the API:
 *   superadmin – platform owner: platform modules only; no access to client (tenant) data
 *   company    – company owner ("Company Admin" in the SPA)
 *   staff      – hr / manager / any custom company role ("HR" in the SPA): everything is
 *                checked against the role's spatie permissions (PermissionMap)
 *   employee   – self-service only (own records)
 *
 * Multi-role: the tier is derived from the user's *active* role (ActiveRole), not directly from
 * users.type. When no active role is stored the legacy users.type decides, so existing accounts
 * behave exactly as before. Permissions are read from that one role only — the permissions of the
 * other roles the person also holds are not combined while another role is active.
 */
class ApiContext
{
    public readonly User $user;
    /** The role name currently in use (users.active_role, this session's token, or users.type). */
    public readonly string $activeRole;
    public readonly string $tier;
    public readonly ?int $companyId;
    /** @var int[] the company user id plus every user it created */
    public readonly array $companyUserIds;
    /** True while platform support works in this account through a client-granted support session. */
    public readonly bool $support;

    public function __construct(User $user)
    {
        $this->user = $user;
        $this->activeRole = ActiveRole::effective($user);
        $this->tier = ActiveRole::tier($this->activeRole);
        $this->companyId = $this->tier === 'superadmin' ? null : (companyId($user->id) ?? $user->id);
        $this->companyUserIds = $this->companyId === null
            ? []
            : array_map('intval', array_merge(
                [$this->companyId],
                DB::table('users')->where('created_by', $this->companyId)->pluck('id')->all()
            ));
        $this->support = $this->tier !== 'superadmin' && SupportAccess::session($user) !== null;
    }

    public static function tierOf(User $user): string
    {
        return ActiveRole::tier(ActiveRole::effective($user));
    }

    /** Role label used by the React SPA's permission matrix. */
    public function spaRole(): string
    {
        return match ($this->tier) {
            'superadmin' => 'Super Admin',
            'company' => 'Company Admin',
            'staff' => 'HR',
            default => 'Employee',
        };
    }

    /** The user's *active* role label (e.g. "Manager", "HR", "Accountant") for display. */
    public function roleLabel(): string
    {
        if ($this->tier === 'superadmin') {
            return 'Super Admin';
        }
        if ($this->tier === 'company') {
            return 'Company Admin';
        }

        $role = DB::table('roles as r')
            ->join('model_has_roles as m', 'm.role_id', '=', 'r.id')
            ->where('m.model_id', $this->user->id)
            ->where('m.model_type', 'like', '%User')
            ->where('r.name', $this->activeRole)
            ->first(['r.label', 'r.name']);

        if (! $role) {
            return $this->tier === 'employee' ? 'Employee' : $this->spaRole();
        }
        if (in_array($role->name, ['company', 'superadmin'], true)) {
            return $this->spaRole();
        }

        return $role->label ?: ucwords(str_replace(['-', '_'], ' ', $role->name));
    }

    /** @var array<string, true>|null */
    private ?array $permissionNames = null;

    /** Does the *active* role hold any of these spatie permissions? Company owners and super admins always do. */
    public function can(string|array $permissions): bool
    {
        if ($this->tier === 'company' || $this->tier === 'superadmin') {
            return true;
        }
        if ($this->permissionNames === null) {
            $uid = $this->user->id;
            $viaRoles = DB::table('model_has_roles as m')
                ->join('role_has_permissions as rp', 'rp.role_id', '=', 'm.role_id')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('m.model_id', $uid)->where('m.model_type', 'like', '%User');

            // Only the active role counts. If it has no spatie row (legacy data) keep the old
            // union of assigned roles so no existing account loses access.
            $activeRoleIds = DB::table('model_has_roles as m')
                ->join('roles as r', 'r.id', '=', 'm.role_id')
                ->where('m.model_id', $uid)->where('m.model_type', 'like', '%User')
                ->where('r.name', $this->activeRole)
                ->pluck('r.id');
            if ($activeRoleIds->isNotEmpty()) {
                $viaRoles->whereIn('m.role_id', $activeRoleIds);
            }

            $direct = DB::table('model_has_permissions as m')->join('permissions as p', 'p.id', '=', 'm.permission_id')
                ->where('m.model_id', $uid)->where('m.model_type', 'like', '%User')->pluck('p.name');
            $this->permissionNames = array_fill_keys($viaRoles->pluck('p.name')->merge($direct)->unique()->all(), true);
        }
        foreach ((array) $permissions as $permission) {
            if ($permission !== null && isset($this->permissionNames[$permission])) {
                return true;
            }
        }

        return false;
    }

    public function isStaff(): bool
    {
        return $this->tier === 'staff';
    }

    public function isSuperAdmin(): bool
    {
        return $this->tier === 'superadmin';
    }

    public function isEmployee(): bool
    {
        return $this->tier === 'employee';
    }

    /** company owner or hr/manager */
    public function isTenantAdmin(): bool
    {
        return $this->tier === 'company' || $this->tier === 'staff';
    }

    /** Attendance is only recorded for accounts that actually have an employee profile. */
    public function hasEmployeeProfile(): bool
    {
        return ActiveRole::hasEmployeeProfile($this->user);
    }
}
