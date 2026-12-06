<?php

namespace App\Api;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Roles of one company. Role names are unique per company only, so a role must never be looked up
 * by name alone (that returned another company's "hr" role and its permissions).
 */
class TenantRoles
{
    /** Default company roles that are created on demand for companies that lack them. */
    public const DEFAULTS = ['hr' => 'HR', 'manager' => 'Manager', 'employee' => 'Employee'];

    /** Roles a company can hand out (its own roles; system roles never). */
    public static function all(ApiContext $ctx): Collection
    {
        if ($ctx->isSuperAdmin()) {
            return Role::query()->whereNotIn('name', ['superadmin'])->orderBy('id')->get();
        }

        return Role::query()
            ->whereIn('created_by', $ctx->companyUserIds ?: [0])
            ->whereNotIn('name', ['superadmin', 'company'])
            ->orderBy('id')->get();
    }

    public static function label(Role $role): string
    {
        return ActiveRole::label($role->name, $role->label);
    }

    /** Labels for a role picker; the defaults are always offered (created when first used). */
    public static function labels(ApiContext $ctx): array
    {
        $labels = self::all($ctx)->map(fn (Role $r) => self::label($r))->all();
        foreach (self::DEFAULTS as $label) {
            if (! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return array_values(array_unique($labels));
    }

    /** The company's role with this exact name (defaults are created on demand), or null. */
    public static function find(ApiContext $ctx, string $name): ?Role
    {
        if ($ctx->isSuperAdmin() || ! $ctx->companyId) {
            return Role::where('name', $name)->whereNull('created_by')->first();
        }
        $role = Role::where('name', $name)->whereIn('created_by', $ctx->companyUserIds ?: [0])->first();
        if (! $role && isset(self::DEFAULTS[$name])) {
            $role = self::ensureDefault($ctx->companyId, $name);
        }

        return $role;
    }

    /** Company role by name or label; default roles are created for the company when missing. */
    public static function resolve(ApiContext $ctx, string $value, string $key = 'role'): Role
    {
        $value = trim($value);
        $legacy = ['company admin' => 'company', 'super admin' => 'superadmin'];
        if (isset($legacy[strtolower($value)]) || in_array(strtolower($value), ['company', 'superadmin'], true)) {
            throw ValidationException::withMessages([$key => 'System roles cannot be assigned here.']);
        }
        $role = self::all($ctx)->first(fn (Role $r) => strcasecmp($r->name, $value) === 0 || strcasecmp(self::label($r), $value) === 0);
        if ($role) {
            return $role;
        }
        $default = collect(self::DEFAULTS)->search(fn ($label, $name) => strcasecmp($label, $value) === 0 || strcasecmp($name, $value) === 0);
        if ($default !== false && $ctx->companyId) {
            return self::ensureDefault($ctx->companyId, (string) $default);
        }

        throw ValidationException::withMessages([$key => "No role named '{$value}' exists in your company."]);
    }

    /**
     * Create the company's own copy of a default role. Permissions are copied from the platform's
     * template (the oldest role with that name), so new companies start like the demo company.
     */
    public static function ensureDefault(int $companyId, string $name): Role
    {
        $ids = array_merge([$companyId], DB::table('users')->where('created_by', $companyId)->pluck('id')->all());
        $existing = Role::where('name', $name)->whereIn('created_by', $ids)->first();
        if ($existing) {
            return $existing;
        }
        $template = Role::where('name', $name)->orderBy('id')->first();
        $role = new Role();
        $role->name = $name;
        $role->label = self::DEFAULTS[$name] ?? Str::headline($name);
        $role->guard_name = 'web';
        $role->created_by = $companyId;
        $role->save();
        if ($template) {
            $role->syncPermissions($template->permissions()->pluck('name')->all());
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return $role;
    }

    /** Staff may only hand out roles whose permissions they hold themselves. */
    public static function assertGrantable(ApiContext $ctx, Role $role, string $key = 'role'): void
    {
        // handing out the default Employee role is ordinary HR work (Employees page)
        if (! $ctx->isStaff() || $role->name === 'employee') {
            return;
        }
        $missing = $role->permissions()->pluck('name')->filter(fn ($p) => ! $ctx->can($p));
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([$key => "You cannot assign the role '" . self::label($role) . "' because it has permissions you do not have."]);
        }
    }
}
