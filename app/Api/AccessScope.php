<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data scope of an account inside its company (users.access_scope):
 *   company (or NULL) – every employee of the company (legacy behaviour)
 *   branch            – employees of the branches in users.access_branch_ids
 *   department        – employees of the departments in users.access_department_ids
 *   self              – only their own records
 *
 * Only applies to the staff tier (HR, Manager, custom roles). The company owner always sees the
 * whole company, employees are already limited to their own records.
 */
class AccessScope
{
    public const LEVELS = ['company' => 'Company', 'branch' => 'Branch', 'department' => 'Department', 'self' => 'Own records'];

    /** @var array<int, int[]|null> */
    private static array $cache = [];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasColumn('users', 'access_scope');
    }

    /** @return array{level:string,branches:int[],departments:int[]} */
    public static function of(int $userId): array
    {
        $row = self::ready() ? DB::table('users')->where('id', $userId)->first(['access_scope', 'access_branch_ids', 'access_department_ids']) : null;

        return [
            'level' => isset(self::LEVELS[$row->access_scope ?? '']) ? $row->access_scope : 'company',
            'branches' => self::ids($row->access_branch_ids ?? null),
            'departments' => self::ids($row->access_department_ids ?? null),
        ];
    }

    /** @return int[] */
    public static function ids(?string $json): array
    {
        $list = $json ? json_decode($json, true) : [];

        return is_array($list) ? array_values(array_unique(array_map('intval', array_filter($list, 'is_numeric')))) : [];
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
        if (array_key_exists($uid, self::$cache)) {
            return self::$cache[$uid];
        }
        $scope = self::of($uid);
        $ids = match ($scope['level']) {
            'branch' => DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)
                ->whereIn('branch_id', $scope['branches'] ?: [0])->pluck('user_id')->all(),
            'department' => DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)
                ->whereIn('department_id', $scope['departments'] ?: [0])->pluck('user_id')->all(),
            'self' => [],
            default => null,
        };
        if ($ids !== null) {
            $ids = array_values(array_unique(array_merge(array_map('intval', $ids), [$uid])));
        }

        return self::$cache[$uid] = $ids;
    }

    /** Forget cached scopes (after a scope change in the same request, and in tests). */
    public static function flush(): void
    {
        self::$cache = [];
    }

    /** Human summary ("Branch: Mumbai, Pune") for tables. */
    public static function label(?string $level, ?string $branches, ?string $departments): string
    {
        $level = isset(self::LEVELS[$level ?? '']) ? $level : 'company';
        $names = fn (string $table, array $ids) => $ids ? DB::table($table)->whereIn('id', $ids)->orderBy('name')->pluck('name')->implode(', ') : '';

        return match ($level) {
            'branch' => 'Branch: ' . ($names('branches', self::ids($branches)) ?: '—'),
            'department' => 'Department: ' . ($names('departments', self::ids($departments)) ?: '—'),
            default => self::LEVELS[$level],
        };
    }

    /** Is this user (record owner) inside the caller's scope? */
    public static function covers(ApiContext $ctx, int $userId): bool
    {
        $allowed = self::allowedUserIds($ctx);

        return $allowed === null || in_array($userId, $allowed, true);
    }
}
