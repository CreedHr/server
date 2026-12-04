<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who is calling the API and which tenant (company) they belong to.
 *
 * Role tiers used by the API:
 *   superadmin – platform owner: full access to platform modules, read-only on tenant data
 *   company    – company owner ("Company Admin" in the SPA)
 *   staff      – hr / manager / any custom company role ("HR" in the SPA): everything is
 *                checked against the role's spatie permissions (PermissionMap)
 *   employee   – users of type `employee`: self-service only (own records)
 */
class ApiContext
{
    public readonly User $user;
    public readonly string $tier;
    public readonly ?int $companyId;
    /** @var int[] the company user id plus every user it created */
    public readonly array $companyUserIds;

    public function __construct(User $user)
    {
        $this->user = $user;
        $this->tier = self::tierOf($user);
        $this->companyId = $this->tier === 'superadmin' ? null : (companyId($user->id) ?? $user->id);
        $this->companyUserIds = $this->companyId === null
            ? []
            : array_map('intval', array_merge(
                [$this->companyId],
                DB::table('users')->where('created_by', $this->companyId)->pluck('id')->all()
            ));
    }

    public static function tierOf(User $user): string
    {
        return match ($user->type) {
            'superadmin' => 'superadmin',
            'company' => 'company',
            'employee' => 'employee',
            default => 'staff', // hr, manager, custom roles (users.type = role name)
        };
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

    /** The user's real role label (e.g. "Manager", "HR", "Accountant") for display. */
    public function roleLabel(): string
    {
        // tier labels are authoritative for the built-in accounts; only custom roles and
        // staff roles carry a meaningful row in model_has_roles
        if ($this->tier === 'superadmin') {
            return 'Super Admin';
        }
        if ($this->tier === 'company') {
            return 'Company Admin';
        }

        $role = DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.model_id', $this->user->id)->where('m.model_type', 'like', '%User')->first(['r.label', 'r.name']);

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

    /** Does the user hold any of these spatie permissions? Company owners and super admins always do. */
    public function can(string|array $permissions): bool
    {
        if ($this->tier === 'company' || $this->tier === 'superadmin') {
            return true;
        }
        if ($this->permissionNames === null) {
            // One query for the names (via roles + direct); getAllPermissions() hydrated every
            // permission model onto the user on each request.
            $uid = $this->user->id;
            $viaRoles = DB::table('model_has_roles as m')->join('role_has_permissions as rp', 'rp.role_id', '=', 'm.role_id')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('m.model_id', $uid)->where('m.model_type', 'like', '%User')->pluck('p.name');
            $direct = DB::table('model_has_permissions as m')->join('permissions as p', 'p.id', '=', 'm.permission_id')
                ->where('m.model_id', $uid)->where('m.model_type', 'like', '%User')->pluck('p.name');
            $this->permissionNames = array_fill_keys($viaRoles->merge($direct)->all(), true);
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
}
