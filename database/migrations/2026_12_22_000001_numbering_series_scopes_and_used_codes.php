<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 — "Automatic Sequential Numbering" (client observation sheet, G. System Configuration).
 *
 * numbering_series      + legal_entity_id, business_unit_id (new "Applies to" scopes) and
 *                       employment_type (optional employee-category filter, or a scope of its own)
 * employee_codes_used   every employee code ever issued or typed. Codes are never handed out again,
 *                       even after the employee is deleted (employees rows are hard-deleted, so the
 *                       employees table alone can't remember them). Backfilled from employees.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('numbering_series')) {
            Schema::table('numbering_series', function (Blueprint $table) {
                if (! Schema::hasColumn('numbering_series', 'legal_entity_id')) {
                    $table->foreignId('legal_entity_id')->nullable()->after('scope')->constrained('legal_entities')->cascadeOnDelete();
                }
                if (! Schema::hasColumn('numbering_series', 'business_unit_id')) {
                    $table->foreignId('business_unit_id')->nullable()->after('legal_entity_id')->constrained('business_units')->cascadeOnDelete();
                }
                if (! Schema::hasColumn('numbering_series', 'employment_type')) {
                    $table->string('employment_type', 60)->nullable()->after('department_id');
                }
            });
        }

        if (! Schema::hasTable('employee_codes_used')) {
            Schema::create('employee_codes_used', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('code', 60)->unique();             // employees.employee_id is unique platform-wide
                $table->unsignedBigInteger('employee_id')->nullable()->index(); // no FK: the employee may be deleted
                $table->unsignedBigInteger('numbering_series_id')->nullable();
                $table->string('source', 20)->default('generated'); // generated | manual | existing
                $table->timestamps();
            });
        }

        // backfill: every code currently held by an employee is "used"
        $now = now();
        DB::table('employees as e')->leftJoin('users as u', 'u.id', '=', 'e.created_by')
            ->whereNotNull('e.employee_id')->where('e.employee_id', '!=', '')
            ->orderBy('e.id')
            ->select(['e.id', 'e.employee_id', 'e.created_by', 'u.type', 'u.created_by as owner'])
            ->chunk(500, function ($rows) use ($now) {
                $insert = [];
                foreach ($rows as $r) {
                    $insert[] = [
                        'company_id' => $r->type === 'company' ? $r->created_by : ($r->owner ?: $r->created_by),
                        'code' => $r->employee_id, 'employee_id' => $r->id, 'source' => 'existing',
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                DB::table('employee_codes_used')->insertOrIgnore($insert);
            });

        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_codes_used');
        if (Schema::hasTable('numbering_series')) {
            Schema::table('numbering_series', function (Blueprint $table) {
                foreach (['legal_entity_id', 'business_unit_id'] as $col) {
                    if (Schema::hasColumn('numbering_series', $col)) {
                        $table->dropConstrainedForeignId($col);
                    }
                }
                if (Schema::hasColumn('numbering_series', 'employment_type')) {
                    $table->dropColumn('employment_type');
                }
            });
        }
        Cache::forget('api_schema_v2');
    }
};
