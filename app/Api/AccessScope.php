<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Data access level: which employees' records an account may see and act on.
 *
 * Phase 2 row 146: the level is configured on the **role** (roles.access_scope / access_values) and
 * can be overridden per user (users.access_scope / access_values). A user with no level of their own
 * ("Same as role") follows their **active** role; a role with no level covers the whole company.
 *
 *   company        – every employee of the company
 *   legal_entity   – employees in branches of the chosen legal entities
 *   business_unit  – employees of the chosen business units (their own unit, their department's
 *                    unit, or a branch assigned to the unit)
 *   branch         – employees of the chosen branches
 *   department     – employees of the chosen departments
 *   location       – employees whose branch is in the chosen cities
 *   employees      – the chosen employees only
 *   self           – only their own records
 *
 * The account's own records are always included. Applies to the staff tier (HR, Manager, custom
 * roles); the company owner always sees the whole company and employees only their own records.
 * Enforced centrally through allowedUserIds() / covers(), which every module and report uses.
 */
class AccessScope
{
    public const LEVELS = [
        'company' => 'Company', 'legal_entity' => 'Legal entity', 'business_unit' => 'Business unit', 'branch' => 'Branch',
        'department' => 'Department', 'location' => 'Location', 'employees' => 'Selected employees', 'self' => 'Own records',
    ];

    /** Level → [form field key, label, source]. Location values are city names, the others ids. */
    public const TARGETS = [
        'legal_entity' => ['accessLegalEntities', 'Legal entities in scope', 'legal_entities'],
        'business_unit' => ['accessBusinessUnits', 'Business units in scope', 'business_units'],
        'branch' => ['accessBranches', 'Branches in scope', 'branches'],
        'department' => ['accessDepartments', 'Departments in scope', 'departments'],
        'location' => ['accessLocations', 'Locations in scope', 'location'],
        'employees' => ['accessEmployees', 'Employees in scope', 'employees'],
    ];

    public const SAME_AS_ROLE = 'Same as role';

    /** @var array<string, int[]|null> */
    private static array $cache = [];

    private static ?bool $ready = null;

    private static ?bool $roleReady = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasColumn('users', 'access_scope');
    }

    /** Role-level access + the generic value list (migration 2026_12_29_000001). */
    public static function roleReady(): bool
    {
        return self::$roleReady ??= Schema::hasColumn('roles', 'access_scope') && Schema::hasColumn('users', 'access_values');
    }

    /** @return int[] */
    public static function ids(?string $json): array
    {
        $list = $json ? json_decode($json, true) : [];

        return is_array($list) ? array_values(array_unique(array_map('intval', array_filter($list, 'is_numeric')))) : [];
    }

    /** @return string[] */
    private static function strings(?string $json): array
    {
        $list = $json ? json_decode($json, true) : [];

        return is_array($list) ? array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $list), 'strlen'))) : [];
    }

    /** Values of a level from a stored row (generic list first, then the legacy branch / department columns). */
    private static function valuesOf(string $level, ?object $row): array
    {
        if (! $row) {
            return [];
        }
        $generic = property_exists($row, 'access_values') ? $row->access_values : null;
        if ($level === 'location') {
            return self::strings($generic);
        }
        $ids = self::ids($generic);
        if (! $ids && $level === 'branch') {
            $ids = self::ids($row->access_branch_ids ?? null);
        }
        if (! $ids && $level === 'department') {
            $ids = self::ids($row->access_department_ids ?? null);
        }

        return $ids;
    }

    /** The role the account currently acts as (its spatie row in the account's company). */
    public static function activeRoleRow(User $user, ?string $roleName = null): ?object
    {
        $name = $roleName ?? ActiveRole::effective($user);

        return DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.model_id', $user->id)->where('m.model_type', 'like', '%User')->where('r.name', $name)
            ->first(self::roleReady() ? ['r.id', 'r.name', 'r.access_scope', 'r.access_values'] : ['r.id', 'r.name']);
    }

    /**
     * Effective level of an account.
     *
     * @return array{level:string,values:array,source:string,branches:int[],departments:int[]}
     */
    public static function of(int $userId, ?string $roleName = null): array
    {
        $cols = array_merge(['access_scope', 'access_branch_ids', 'access_department_ids'], self::roleReady() ? ['access_values'] : []);
        $row = self::ready() ? DB::table('users')->where('id', $userId)->first($cols) : null;
        $level = $row->access_scope ?? null;
        $source = 'user';
        $holder = $row;
        if (! isset(self::LEVELS[$level ?? ''])) {
            $level = null;
            $source = 'role';
            if (self::roleReady() && ($user = User::find($userId)) && ($role = self::activeRoleRow($user, $roleName))) {
                $level = isset(self::LEVELS[$role->access_scope ?? '']) ? $role->access_scope : null;
                $holder = $role;
            }
            $level ??= 'company';
        }
        $values = $level === 'company' || $level === 'self' ? [] : self::valuesOf($level, $holder);

        return [
            'level' => $level, 'values' => $values, 'source' => $source,
            'branches' => $level === 'branch' ? $values : [], 'departments' => $level === 'department' ? $values : [],
        ];
    }

    /**
     * users.id values the caller may see, or null when not restricted.
     *
     * @return int[]|null
     */
    public static function allowedUserIds(ApiContext $ctx): ?array
    {
        if (! $ctx->isStaff() || ! self::ready()) {
            return null;
        }
        $uid = $ctx->user->id;
        $key = $uid . '|' . ($ctx->activeRole ?? '');
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        $scope = self::of($uid, $ctx->activeRole ?? null);
        $ids = $scope['level'] === 'company' ? null : self::employeesFor($ctx->companyUserIds, $scope['level'], $scope['values']);
        if ($ids !== null) {
            $ids = array_values(array_unique(array_merge(array_map('intval', $ids), [$uid])));
        }

        return self::$cache[$key] = $ids;
    }

    /** users.id of the company's employees covered by a level. */
    public static function employeesFor(array $companyUserIds, string $level, array $values): array
    {
        if ($level === 'self') {
            return [];
        }
        $vals = $values ?: [0];
        $q = DB::table('employees as e')->whereIn('e.created_by', $companyUserIds);
        switch ($level) {
            case 'branch':
                $q->whereIn('e.branch_id', $vals);
                break;
            case 'department':
                $q->whereIn('e.department_id', $vals);
                break;
            case 'legal_entity':
                $q->where(function ($w) use ($vals) {
                    $w->whereIn('e.branch_id', DB::table('branches')->whereIn('legal_entity_id', $vals)->select('id'));
                    if (SchemaCache::hasColumn('employees', 'legal_entity_id')) {
                        $w->orWhereIn('e.legal_entity_id', $vals);
                    }
                });
                break;
            case 'business_unit':
                $q->where(function ($w) use ($vals) {
                    if (SchemaCache::hasColumn('employees', 'business_unit_id')) {
                        $w->whereIn('e.business_unit_id', $vals);
                    }
                    if (SchemaCache::hasColumn('departments', 'business_unit_id')) {
                        $w->orWhereIn('e.department_id', DB::table('departments')->whereIn('business_unit_id', $vals)->select('id'));
                    }
                    if (Schema::hasTable('business_unit_branch')) {
                        $w->orWhereIn('e.branch_id', DB::table('business_unit_branch')->whereIn('business_unit_id', $vals)->select('branch_id'));
                    }
                });
                break;
            case 'location':
                $cities = array_map('mb_strtolower', array_map('strval', $values)) ?: ['-'];
                $q->whereIn('e.branch_id', DB::table('branches')->whereNotNull('city')
                    ->whereIn(DB::raw('lower(trim(city))'), $cities)->select('id'));
                break;
            case 'employees':
                $q->whereIn('e.user_id', $vals);
                break;
            default:
                return [];
        }

        return $q->pluck('e.user_id')->map(fn ($v) => (int) $v)->all();
    }

    /** Forget cached scopes (after a scope change in the same request, and in tests). */
    public static function flush(): void
    {
        self::$cache = [];
    }

    /** Names of a level's values, for tables and forms. */
    public static function names(string $level, array $values): array
    {
        if (! $values) {
            return [];
        }
        $source = self::TARGETS[$level][2] ?? null;

        return match ($source) {
            null => [],
            'location' => array_values($values),
            'employees' => DB::table('users')->whereIn('id', $values)->orderBy('name')->pluck('name')->all(),
            default => DB::table($source)->whereIn('id', $values)->orderBy('name')->pluck('name')->all(),
        };
    }

    /** Human summary ("Branch: Mumbai, Pune"). */
    public static function describe(string $level, array $values): string
    {
        $label = self::LEVELS[$level] ?? 'Company';
        if (! isset(self::TARGETS[$level])) {
            return $label;
        }

        return $label . ': ' . (implode(', ', self::names($level, $values)) ?: '—');
    }

    /** Legacy table summary from stored user columns. */
    public static function label(?string $level, ?string $branches, ?string $departments): string
    {
        $level = isset(self::LEVELS[$level ?? '']) ? $level : 'company';

        return self::describe($level, match ($level) {
            'branch' => self::ids($branches), 'department' => self::ids($departments), default => [],
        });
    }

    /** Is this user (record owner) inside the caller's scope? */
    public static function covers(ApiContext $ctx, int $userId): bool
    {
        $allowed = self::allowedUserIds($ctx);

        return $allowed === null || in_array($userId, $allowed, true);
    }

    /** Choices for a level's target picker (names), tenant-scoped. */
    public static function options(ApiContext $ctx, string $level): array
    {
        $source = self::TARGETS[$level][2] ?? null;
        $ids = $ctx->companyUserIds;

        return match ($source) {
            null => [],
            'location' => DB::table('branches')->whereIn('created_by', $ids)->whereNotNull('city')->where('city', '!=', '')
                ->selectRaw('min(trim(city)) as city')->groupByRaw('lower(trim(city))')->orderBy('city')->pluck('city')->all(),
            'employees' => DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.created_by', $ids)
                ->orderBy('u.name')->pluck('u.name')->unique()->values()->all(),
            default => SchemaCache::hasColumn($source, 'created_by')
                ? DB::table($source)->whereIn('created_by', $ids)->orderBy('name')->pluck('name')->unique()->values()->all() : [],
        };
    }

    /**
     * Level label + target names (comma list or array) → [level|null, values]. null level = "Same as role"
     * (users only). Unknown names → 422 on $field.
     *
     * @return array{0:?string,1:array}
     */
    public static function parse(ApiContext $ctx, ?string $levelInput, $targets, string $field, bool $allowRole): array
    {
        $value = F::normalize((string) ($levelInput ?? ''));
        if ($value === '' || $value === F::normalize(self::SAME_AS_ROLE) || $value === 'role') {
            if ($allowRole) {
                return [null, []];
            }
            $value = 'company';
        }
        $level = null;
        foreach (self::LEVELS as $key => $label) {
            if ($value === $key || $value === F::normalize($label) || $value === F::normalize(str_replace('_', ' ', $key))) {
                $level = $key;
            }
        }
        if ($level === null) {
            $choices = $allowRole ? [self::SAME_AS_ROLE] : [];
            throw ValidationException::withMessages([$field => 'Data access level must be one of: ' . implode(', ', array_merge($choices, array_values(self::LEVELS))) . '.']);
        }
        if (! isset(self::TARGETS[$level])) {
            return [$level, []];
        }
        [$targetField, $targetLabel, $source] = self::TARGETS[$level];
        $names = is_array($targets) ? $targets : explode(',', (string) $targets);
        $names = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $names)), 'strlen')));
        if (! $names) {
            throw ValidationException::withMessages([$targetField => 'Choose at least one ' . strtolower(rtrim(str_replace(' in scope', '', $targetLabel), 's')) . '.']);
        }
        $values = [];
        $unknown = [];
        foreach ($names as $name) {
            if ($source === 'location') {
                $match = collect(self::options($ctx, 'location'))->first(fn ($c) => mb_strtolower($c) === mb_strtolower($name));
                $match !== null ? $values[] = $match : $unknown[] = $name;

                continue;
            }
            $id = $source === 'employees'
                ? DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.created_by', $ctx->companyUserIds)
                    ->where(fn ($w) => $w->whereRaw('lower(u.name) = lower(?)', [$name])->orWhereRaw('lower(e.employee_id) = lower(?)', [$name])->orWhere('u.id', is_numeric($name) ? (int) $name : 0))->value('u.id')
                : DB::table($source)->whereIn('created_by', $ctx->companyUserIds)
                    ->where(fn ($w) => $w->whereRaw('lower(name) = lower(?)', [$name])->orWhere('id', is_numeric($name) ? (int) $name : 0))->value('id');
            $id ? $values[] = (int) $id : $unknown[] = $name;
        }
        if ($unknown) {
            throw ValidationException::withMessages([$targetField => 'Not found: ' . implode(', ', $unknown) . '.']);
        }

        return [$level, array_values(array_unique($values))];
    }
}
