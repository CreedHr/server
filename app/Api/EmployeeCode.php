<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;

/**
 * Employee ID generation from the company's numbering series (Numbering Series page).
 *
 * Phase 2 (client sheet "G. System Configuration › Automatic Sequential Numbering"):
 *   - a series applies to the whole company, a legal entity, a business unit, a branch, a department
 *     or an employee category (employment type); any series can additionally be limited to one
 *     employee category (e.g. "Mumbai branch · Contract");
 *   - the most specific matching active series wins (see SCORE): department 50 › business unit 40 ›
 *     branch 30 › legal entity 20 › company 0, +5 when the series also names the employee's category
 *     (so a category-only series beats the company-wide one, and "branch + category" beats "branch");
 *   - numbers run sequentially (001 → 002 …) and a code that was EVER used is never issued again,
 *     not even after its employee was deleted (employee_codes_used); every issued code is recorded.
 * Without any series the previous format is kept (EMP{companyId}-0001), so existing companies see
 * no change. A manual ID (permission override-employee-code) is passed through `$manual`.
 */
class EmployeeCode
{
    /** One-shot manual code for the employee being created (set by EmployeeMaster). */
    public static ?string $manual = null;

    /** Specificity of a series' main scope; +5 when it also filters on the employee category. */
    public const SCORE = ['department' => 50, 'business_unit' => 40, 'branch' => 30, 'legal_entity' => 20, 'employee_category' => 0, 'company' => 0];

    /**
     * Next code for a new employee of the caller's company.
     *
     * @param  array{business_unit_id?:?int, employment_type?:?string}  $more
     */
    public static function next(ApiContext $ctx, ?int $branchId = null, ?int $departmentId = null, array $more = []): string
    {
        if (self::$manual !== null) {
            $code = self::$manual;
            self::$manual = null;
            self::record($ctx->companyId, $code, null, 'manual');

            return $code;
        }

        if (SchemaCache::hasTable('numbering_series') && $ctx->companyId) {
            $series = self::seriesFor($ctx->companyId, $branchId, $departmentId, $more);
            if ($series) {
                $number = (int) $series->next_number;
                do {
                    $code = self::format($series, $number++);
                } while (self::isUsed($code));
                DB::table('numbering_series')->where('id', $series->id)->update(['next_number' => $number, 'updated_at' => now()]);
                self::record($ctx->companyId, $code, (int) $series->id, 'generated');

                return $code;
            }
        }

        // legacy format
        $next = (int) DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->count() + 1;
        $prefix = 'EMP' . ($ctx->companyId ?? 0) . '-';
        do {
            $code = $prefix . str_pad((string) $next++, 4, '0', STR_PAD_LEFT);
        } while (self::isUsed($code));
        self::record($ctx->companyId, $code, null, 'generated');

        return $code;
    }

    /**
     * The active series that applies to an employee with these attributes (most specific first), or
     * null. The row is locked for the rest of the transaction so two hires can't take one number.
     */
    public static function seriesFor(int $companyId, ?int $branchId, ?int $departmentId, array $more = []): ?object
    {
        $businessUnitId = $more['business_unit_id'] ?? null;
        if (! $businessUnitId && $departmentId && SchemaCache::hasColumn('departments', 'business_unit_id')) {
            $businessUnitId = DB::table('departments')->where('id', $departmentId)->value('business_unit_id');
        }
        $legalEntityId = $branchId && SchemaCache::hasColumn('branches', 'legal_entity_id')
            ? DB::table('branches')->where('id', $branchId)->value('legal_entity_id') : null;
        $category = trim((string) ($more['employment_type'] ?? ''));
        $hasNew = SchemaCache::hasColumn('numbering_series', 'employment_type');

        $q = DB::table('numbering_series')->where('company_id', $companyId)->where('status', 'active')
            ->where(function ($q) use ($branchId, $departmentId, $businessUnitId, $legalEntityId, $hasNew) {
                $q->whereIn('scope', ['company', 'employee_category'])
                    ->orWhere(fn ($w) => $w->where('scope', 'branch')->where('branch_id', $branchId ?? 0))
                    ->orWhere(fn ($w) => $w->where('scope', 'department')->where('department_id', $departmentId ?? 0));
                if ($hasNew) {
                    $q->orWhere(fn ($w) => $w->where('scope', 'business_unit')->where('business_unit_id', $businessUnitId ?? 0))
                        ->orWhere(fn ($w) => $w->where('scope', 'legal_entity')->where('legal_entity_id', $legalEntityId ?? 0));
                }
            });
        if ($hasNew) {
            // a category filter must match the employee's category; series without one match anyone
            $q->where(fn ($w) => $w->whereNull('employment_type')->orWhere('employment_type', '')
                ->orWhereRaw('lower(employment_type) = ?', [mb_strtolower($category)]));
            // a category-only series needs a category to match
            $q->where(fn ($w) => $w->where('scope', '!=', 'employee_category')->orWhere(fn ($x) => $x->whereNotNull('employment_type')->where('employment_type', '!=', '')));
        }
        $score = "case scope when 'department' then 50 when 'business_unit' then 40 when 'branch' then 30 when 'legal_entity' then 20 else 0 end";
        if ($hasNew) {
            $score .= " + case when coalesce(employment_type, '') <> '' then 5 else 0 end";
        }

        return $q->orderByRaw("({$score}) desc")->orderBy('id')->lockForUpdate()->first();
    }

    /** Has this code ever been used (by a current employee or one that was deleted)? */
    public static function isUsed(string $code, ?int $exceptEmployeeId = null): bool
    {
        $current = DB::table('employees')->where('employee_id', $code)
            ->when($exceptEmployeeId, fn ($q) => $q->where('id', '!=', $exceptEmployeeId))->exists();
        if ($current || ! SchemaCache::hasTable('employee_codes_used')) {
            return $current;
        }

        return DB::table('employee_codes_used')->where('code', $code)
            ->where(fn ($q) => $q->whereNull('employee_id')->orWhere('employee_id', '!=', $exceptEmployeeId ?? 0))
            ->exists();
    }

    /** Remember a code as used for good (idempotent). */
    public static function record(?int $companyId, string $code, ?int $seriesId, string $source, ?int $employeeId = null): void
    {
        if (! SchemaCache::hasTable('employee_codes_used') || $code === '') {
            return;
        }
        DB::table('employee_codes_used')->insertOrIgnore([
            'company_id' => $companyId, 'code' => $code, 'employee_id' => $employeeId,
            'numbering_series_id' => $seriesId, 'source' => $source, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** After the employee row exists: tie its code to it (so editing that employee keeps its own code). */
    public static function attach(string $code, int $employeeId): void
    {
        if (SchemaCache::hasTable('employee_codes_used')) {
            DB::table('employee_codes_used')->where('code', $code)->whereNull('employee_id')->update(['employee_id' => $employeeId, 'updated_at' => now()]);
        }
    }

    public static function format(object $series, int $number): string
    {
        return $series->prefix . str_pad((string) $number, (int) $series->padding, '0', STR_PAD_LEFT) . ($series->suffix ?? '');
    }

    /** Preview of the next code of one series row (no number is consumed; skips used codes). */
    public static function preview(object $series): string
    {
        $number = (int) $series->next_number;
        for ($i = 0; $i < 1000; $i++) {
            $code = self::format($series, $number++);
            if (! self::isUsed($code)) {
                return $code;
            }
        }

        return self::format($series, (int) $series->next_number);
    }
}
