<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * One account, several assigned roles, one *active* role at a time.
 *
 *  - Roles are assigned with Spatie's assignRole()/removeRole() (never syncRoles), so a person can
 *    hold HR *and* Employee without one replacing the other.
 *  - The active role is stored per user (survives re-login) and per access token (a switch on one
 *    device does not move another open session).
 *  - Everything authorisation-related (ApiContext::can, ModuleEngine, ModuleController) reads the
 *    active role, so permissions of the other assigned roles are not combined while it is active.
 */
class ActiveRole
{
    /** Role names that must never be handed out by switching. */
    public const EMPLOYEE = 'employee';

    /** The role name that decides access: session token → saved preference → users.type. */
    public static function effective(User $user): string
    {
        $role = self::current($user);

        return $role ?: (string) $user->type;
    }

    /** The role saved for this session/user, or null when the legacy users.type should decide. */
    public static function current(User $user): ?string
    {
        $saved = null;
        if (Schema::hasColumn('users', 'active_role')) {
            $saved = $user->getAttribute('active_role') ?: null;
        }

        if (Schema::hasColumn('personal_access_tokens', 'active_role')) {
            try {
                $token = $user->currentAccessToken();
            } catch (\Throwable) {
                $token = null;
            }
            if ($token && method_exists($token, 'getAttribute')) {
                $session = $token->getAttribute('active_role');
                if ($session) {
                    // Phase 2 row 142: a role the administrator has since removed (or a primary
                    // role that changed) must stop working at once, not at the next sign-in.
                    return self::stillHeld($user, (string) $session) ? (string) $session : null;
                }
            }
        }

        return $saved !== null && self::stillHeld($user, (string) $saved) ? (string) $saved : null;
    }

    /** @var \WeakMap<User, array<string, bool>>|null per-request memo of stillHeld() */
    private static ?\WeakMap $held = null;

    /**
     * Is this role still one the account may act as? Its home role (users.type) always is; any
     * other role needs a current model_has_roles row in the user's own company, and the Employee
     * role also needs an employee profile. Company / super admin are never borrowed.
     */
    public static function stillHeld(User $user, string $role): bool
    {
        $role = trim($role);
        $type = (string) $user->type;
        if ($role === '' || $role === $type) {
            return $role !== '';
        }
        if (in_array($role, ['company', 'superadmin', 'super admin'], true)) {
            return false;
        }

        self::$held ??= new \WeakMap();
        $memo = self::$held[$user] ?? [];
        if (! array_key_exists($role, $memo)) {
            $ok = self::assigned($user)->contains(fn ($r) => (string) $r->name === $role);
            if ($ok && $role === self::EMPLOYEE) {
                $ok = self::hasEmployeeProfile($user);
            }
            $memo[$role] = $ok;
            self::$held[$user] = $memo;
        }

        return $memo[$role];
    }

    /** Forget memoised role checks for a user (after their roles were changed in this request). */
    public static function forget(User $user): void
    {
        if (self::$held !== null) {
            unset(self::$held[$user]);
        }
    }

    /** API tier for a role name (same mapping the API used for users.type). */
    public static function tier(string $role): string
    {
        return match (strtolower(trim($role))) {
            'superadmin', 'super admin' => 'superadmin',
            'company' => 'company',
            'employee' => 'employee',
            default => 'staff', // hr, manager and every company-defined role
        };
    }

    /** Company id the user belongs to (the company owner's own row counts as the company). */
    public static function companyId(User $user): ?int
    {
        if (in_array((string) $user->type, ['superadmin', 'super admin'], true)) {
            return null;
        }

        return companyId($user->id) ?? $user->id;
    }

    /** @return int[] the company owner id plus every user it created */
    public static function companyUserIds(User $user): array
    {
        $company = self::companyId($user);
        if ($company === null) {
            return [];
        }

        return array_map('intval', array_merge(
            [$company],
            DB::table('users')->where('created_by', $company)->pluck('id')->all()
        ));
    }

    /**
     * Spatie roles actually assigned to this user, limited to roles of their own company.
     *
     * A role created by another tenant is ignored even if a stale model_has_roles row points at it,
     * so switching can never hand out cross-company permissions.
     */
    public static function assigned(User $user): Collection
    {
        $ids = self::companyUserIds($user);

        return DB::table('model_has_roles as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.model_id', $user->id)
            ->where('m.model_type', 'like', '%User')
            ->where(function ($w) use ($ids) {
                $w->whereNull('r.created_by')->orWhere('r.created_by', 0)->orWhereIn('r.created_by', $ids);
            })
            ->orderBy('r.name')
            ->get(['r.name', 'r.label'])
            ->unique('name')
            ->values();
    }

    /** Human label of a role row (falls back to a prettified name). */
    public static function label(string $name, ?string $label = null): string
    {
        return match ($name) {
            'superadmin', 'super admin' => 'Super Admin',
            'company' => 'Company Admin',
            default => $label ?: ucwords(str_replace(['-', '_'], ' ', $name)),
        };
    }

    /**
     * Roles offered by the switcher for this user.
     *
     * @return array<int, array{name:string,label:string,tier:string,active:bool,default:bool}>
     */
    public static function available(User $user): array
    {
        $default = (string) $user->type;
        $active = self::effective($user);
        $hasProfile = self::hasEmployeeProfile($user);

        $out = [];
        $add = function (string $name, ?string $label = null) use (&$out, $default, $active, $user): void {
            if (isset($out[$name]) || $name === '') {
                return;
            }
            // system roles are not switch targets for a different account type
            if (in_array($name, ['superadmin', 'super admin'], true) && $default !== 'superadmin') {
                return;
            }
            if ($name === 'company' && $default !== 'company') {
                return;
            }
            $out[$name] = [
                'name' => $name,
                'label' => self::label($name, $label),
                'tier' => self::tier($name),
                'active' => $name === $active,
                'default' => $name === $default,
            ];
        };

        // the home role always stays selectable, even if its spatie row is missing
        $add($default, self::assigned($user)->firstWhere('name', $default)->label ?? null);

        foreach (self::assigned($user) as $role) {
            $add((string) $role->name, $role->label ?? null);
        }

        if (! $hasProfile) {
            unset($out[self::EMPLOYEE]);
        }

        return array_values($out);
    }

    /** A role is switchable only when it is one of the user's available roles. */
    public static function resolve(User $user, string $role): array
    {
        $role = trim($role);
        foreach (self::available($user) as $candidate) {
            if ($candidate['name'] === $role || strcasecmp($candidate['label'], $role) === 0) {
                return $candidate;
            }
        }

        throw ValidationException::withMessages([
            'role' => "The role '{$role}' is not assigned to this account.",
        ]);
    }

    /** Validate the account and switch the active role for this user and this session. */
    public static function apply(User $user, string $role): void
    {
        // read the account state from the database: a role switch must not rely on a token's
        // (possibly stale) user snapshot for the active / login-enabled checks
        $fresh = User::query()->find($user->id) ?? $user;

        if (in_array((string) $fresh->type, ['superadmin', 'super admin'], true)) {
            throw new HttpException(403, 'The platform super admin account has a single role.');
        }
        if (in_array(strtolower((string) ($fresh->status ?? 'active')), ['inactive', 'suspended', 'disabled'], true)) {
            throw new HttpException(403, 'This account is not active. Contact your administrator.');
        }
        if ((int) ($fresh->is_enable_login ?? 1) === 0 && (string) $fresh->type !== 'company') {
            throw new HttpException(403, 'Login is disabled for this account.');
        }

        $target = self::resolve($fresh, $role);
        $user->setAttribute('status', $fresh->status);
        if ($target['name'] === self::EMPLOYEE && ! self::hasEmployeeProfile($user)) {
            throw ValidationException::withMessages([
                'role' => 'This account has no employee profile yet, so Employee mode is not available.',
            ]);
        }

        if (Schema::hasColumn('users', 'active_role')) {
            DB::table('users')->where('id', $user->id)->update(['active_role' => $target['name'], 'updated_at' => now()]);
            $user->setAttribute('active_role', $target['name']);
        }

        if (Schema::hasColumn('personal_access_tokens', 'active_role')) {
            try {
                $token = $user->currentAccessToken();
            } catch (\Throwable) {
                $token = null;
            }
            if ($token && method_exists($token, 'getKey') && $token->getKey()) {
                DB::table('personal_access_tokens')->where('id', $token->getKey())->update(['active_role' => $target['name']]);
                $token->setAttribute('active_role', $target['name']);
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Copy the saved preference onto a freshly issued token (normal login). */
    public static function primeSession(User $user, ?object $token): void
    {
        if (! $token || ! Schema::hasColumn('personal_access_tokens', 'active_role')) {
            return;
        }
        if (! Schema::hasColumn('users', 'active_role')) {
            return;
        }

        $saved = $user->getAttribute('active_role') ?: (string) $user->type;
        // only restore a role the account still holds (and still may use)
        try {
            $role = self::resolve($user, (string) $saved)['name'];
        } catch (ValidationException) {
            return;
        }

        DB::table('personal_access_tokens')->where('id', $token->getKey())->update(['active_role' => $role]);
        $token->setAttribute('active_role', $role);
    }

    /** True when there is an employees row for this account (the attendance gate). */
    public static function hasEmployeeProfile(User $user): bool
    {
        if (in_array((string) $user->type, ['superadmin', 'super admin'], true)) {
            return false;
        }
        if ((string) $user->type === self::EMPLOYEE) {
            return true;
        }

        return DB::table('employees')->where('user_id', $user->id)->exists();
    }

    /** The company role row for a name, if one exists in this tenant. */
    public static function roleRow(string $name): ?Role
    {
        return Role::where('name', $name)->first();
    }
}
