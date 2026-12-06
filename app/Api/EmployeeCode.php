<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;

/**
 * Employee ID generation from the company's numbering series (Numbering Series page).
 *
 * The most specific active series wins: department → branch → company. Without any series the
 * previous format is kept (EMP{companyId}-0001), so existing companies see no change.
 * A manual ID (permission override-employee-code) is passed through `$manual`.
 */
class EmployeeCode
{
    /** One-shot manual code for the employee being created (set by EmployeeMaster). */
    public static ?string $manual = null;

    public static function next(ApiContext $ctx, ?int $branchId = null, ?int $departmentId = null): string
    {
        if (self::$manual !== null) {
            $code = self::$manual;
            self::$manual = null;

            return $code;
        }

        if (SchemaCache::hasTable('numbering_series') && $ctx->companyId) {
            $series = DB::table('numbering_series')->where('company_id', $ctx->companyId)->where('status', 'active')
                ->where(function ($q) use ($branchId, $departmentId) {
                    $q->where('scope', 'company')
                        ->orWhere(fn ($w) => $w->where('scope', 'branch')->where('branch_id', $branchId ?? 0))
                        ->orWhere(fn ($w) => $w->where('scope', 'department')->where('department_id', $departmentId ?? 0));
                })
                ->orderByRaw("case scope when 'department' then 0 when 'branch' then 1 else 2 end")
                ->lockForUpdate()->first();
            if ($series) {
                $number = (int) $series->next_number;
                do {
                    $code = $series->prefix . str_pad((string) $number++, (int) $series->padding, '0', STR_PAD_LEFT) . ($series->suffix ?? '');
                } while (DB::table('employees')->where('employee_id', $code)->exists());
                DB::table('numbering_series')->where('id', $series->id)->update(['next_number' => $number, 'updated_at' => now()]);

                return $code;
            }
        }

        // legacy format
        $next = (int) DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->count() + 1;
        $prefix = 'EMP' . ($ctx->companyId ?? 0) . '-';
        do {
            $code = $prefix . str_pad((string) $next++, 4, '0', STR_PAD_LEFT);
        } while (DB::table('employees')->where('employee_id', $code)->exists());

        return $code;
    }

    /** Preview of the next code of one series row (no number is consumed). */
    public static function preview(object $series): string
    {
        return $series->prefix . str_pad((string) $series->next_number, (int) $series->padding, '0', STR_PAD_LEFT) . ($series->suffix ?? '');
    }
}
