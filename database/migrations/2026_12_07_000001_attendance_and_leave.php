<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance & Leave.
 *
 * branches              + geo_latitude, geo_longitude, geo_radius_m (geofence)
 * attendance_policies   + geofence_mode (off|warn|enforce), half_day_hours, full_day_hours, overtime_after_hours,
 *                         miss_punch_action (flag|half_day|absent), weekly_off (e.g. "sat,sun")
 * attendance_records    + punch_source, device_id, geo_distance_m, geo_status, is_miss_punch, late_minutes, early_minutes;
 *                         status also allows weekend and on_duty
 * attendance_devices    biometric devices pushing punches (token stored as a hash)
 * attendance_punches    raw punch log from devices / imports
 * shift_rosters         shift per employee per day (overrides the employee's default shift)
 * attendance_locks      a locked month cannot be changed (punches, imports, regularizations, processing)
 * on_duty_requests      OD (official work away from office) with approval
 * comp_off_requests     compensatory off for work on a weekend / holiday, credited with an expiry
 * leave_policies        + applicability (employment type, gender, branch, department), sandwich, negative limit,
 *                         encashment, carry-forward expiry, probation, notice days, effective date, proration
 * leave_ledger          every credit / debit of leave balance (accrual, carry forward, lapse, leave, comp off…)
 */
return new class extends Migration
{
    private const STATUSES = ['present', 'absent', 'half_day', 'on_leave', 'holiday', 'weekend', 'on_duty'];

    private function statusCheck(array $values): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $quoted = implode(',', array_map(fn ($v) => "'{$v}'", $values));
        DB::statement('ALTER TABLE attendance_records DROP CONSTRAINT IF EXISTS attendance_records_status_check');
        DB::statement("ALTER TABLE attendance_records ADD CONSTRAINT attendance_records_status_check CHECK (status IN ({$quoted}))");
    }

    private function tenant(Blueprint $t): void
    {
        $t->unsignedBigInteger('company_id')->nullable()->index();
        $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        $t->timestamps();
    }

    public function up(): void
    {
        Schema::table('branches', function (Blueprint $t) {
            if (! Schema::hasColumn('branches', 'geo_latitude')) {
                $t->decimal('geo_latitude', 10, 7)->nullable();
                $t->decimal('geo_longitude', 10, 7)->nullable();
                $t->integer('geo_radius_m')->nullable();
            }
        });
        Schema::table('attendance_policies', function (Blueprint $t) {
            if (! Schema::hasColumn('attendance_policies', 'geofence_mode')) {
                $t->string('geofence_mode', 10)->default('off');
                $t->decimal('half_day_hours', 4, 2)->default(4);
                $t->decimal('full_day_hours', 4, 2)->default(8);
                $t->decimal('overtime_after_hours', 4, 2)->nullable();
                $t->string('miss_punch_action', 10)->default('flag');
                $t->string('weekly_off', 40)->default('sat,sun');
            }
        });
        Schema::table('attendance_records', function (Blueprint $t) {
            if (! Schema::hasColumn('attendance_records', 'punch_source')) {
                $t->string('punch_source', 12)->nullable();
                $t->unsignedBigInteger('device_id')->nullable();
                $t->integer('geo_distance_m')->nullable();
                $t->string('geo_status', 10)->nullable();
                $t->boolean('is_miss_punch')->default(false);
                $t->integer('late_minutes')->nullable();
                $t->integer('early_minutes')->nullable();
            }
        });
        $this->statusCheck(self::STATUSES);

        if (! Schema::hasTable('attendance_devices')) {
            Schema::create('attendance_devices', function (Blueprint $t) {
                $t->id();
                $t->string('name', 100);
                $t->string('serial_number', 80)->nullable();
                $t->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $t->string('token_hash', 64)->nullable()->unique();
                $t->timestamp('last_seen_at')->nullable();
                $t->timestamp('last_punch_at')->nullable();
                $t->string('status', 20)->default('active');
                $this->tenant($t);
            });
        }
        if (! Schema::hasTable('attendance_punches')) {
            Schema::create('attendance_punches', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->nullable()->index();
                $t->foreignId('employee_id')->nullable()->constrained('users')->nullOnDelete();
                $t->string('employee_code', 60)->nullable();
                $t->foreignId('device_id')->nullable()->constrained('attendance_devices')->nullOnDelete();
                $t->timestamp('punched_at');
                $t->string('direction', 5)->default('auto');            // in, out, auto
                $t->string('source', 12)->default('biometric');
                $t->string('result', 20)->default('applied');          // applied, unknown_employee, locked, duplicate
                $t->timestamp('created_at')->nullable();
                $t->index(['employee_id', 'punched_at']);
            });
        }
        if (! Schema::hasTable('shift_rosters')) {
            Schema::create('shift_rosters', function (Blueprint $t) {
                $t->id();
                $t->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
                $t->date('roster_date');
                $t->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
                $t->string('note', 150)->nullable();
                $this->tenant($t);
                $t->unique(['employee_id', 'roster_date']);
            });
        }
        if (! Schema::hasTable('attendance_locks')) {
            Schema::create('attendance_locks', function (Blueprint $t) {
                $t->id();
                $t->string('period', 7);                               // YYYY-MM
                $t->string('note', 255)->nullable();
                $this->tenant($t);
                $t->unique(['company_id', 'period']);
            });
        }
        if (! Schema::hasTable('on_duty_requests')) {
            Schema::create('on_duty_requests', function (Blueprint $t) {
                $t->id();
                $t->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
                $t->date('start_date');
                $t->date('end_date');
                $t->string('purpose', 255);
                $t->string('location', 255)->nullable();
                $t->string('status', 20)->default('pending');
                $t->text('manager_comments')->nullable();
                $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('approved_at')->nullable();
                $this->tenant($t);
            });
        }
        if (! Schema::hasTable('comp_off_requests')) {
            Schema::create('comp_off_requests', function (Blueprint $t) {
                $t->id();
                $t->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
                $t->date('worked_date');
                $t->decimal('days', 3, 1)->default(1);
                $t->string('reason', 255)->nullable();
                $t->string('status', 20)->default('pending');          // pending, approved, rejected, lapsed
                $t->date('expires_on')->nullable();
                $t->text('manager_comments')->nullable();
                $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('approved_at')->nullable();
                $this->tenant($t);
            });
        }
        Schema::table('leave_policies', function (Blueprint $t) {
            if (! Schema::hasColumn('leave_policies', 'sandwich')) {
                $t->string('employment_type', 100)->nullable();
                $t->string('gender', 10)->nullable();                  // null = all, male, female
                $t->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $t->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
                $t->boolean('sandwich')->default(false);
                $t->decimal('negative_limit', 5, 1)->default(0);
                $t->boolean('encashable')->default(false);
                $t->decimal('max_encash_days', 5, 1)->nullable();
                $t->integer('carry_forward_expiry_months')->nullable();
                $t->boolean('probation_allowed')->default(true);
                $t->integer('notice_days')->default(0);
                $t->date('effective_from')->nullable();
                $t->boolean('prorate')->default(true);
            }
        });
        if (! Schema::hasTable('leave_ledger')) {
            Schema::create('leave_ledger', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->nullable()->index();
                $t->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
                $t->foreignId('leave_type_id')->constrained('leave_types')->cascadeOnDelete();
                $t->date('entry_date');
                $t->decimal('days', 6, 2);
                // accrual, carry_forward, lapse, leave, cancel, adjustment, comp_off, comp_off_lapse
                $t->string('kind', 20);
                $t->string('reference', 60)->nullable();
                $t->string('note', 255)->nullable();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('created_at')->nullable();
                $t->index(['employee_id', 'leave_type_id', 'entry_date']);
                $t->unique(['employee_id', 'leave_type_id', 'kind', 'reference'], 'leave_ledger_once');
            });
        }
        // comp-off and carried-forward balances can exist without a leave policy
        DB::statement('ALTER TABLE leave_balances ALTER COLUMN leave_policy_id DROP NOT NULL');
        Cache::forget('api_schema_v2');
        \App\Api\SchemaCache::flush();
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_ledger');
        Schema::table('leave_policies', function (Blueprint $t) {
            foreach (['branch_id', 'department_id'] as $c) {
                if (Schema::hasColumn('leave_policies', $c)) {
                    $t->dropConstrainedForeignId($c);
                }
            }
            $drop = array_values(array_filter(['employment_type', 'gender', 'sandwich', 'negative_limit', 'encashable', 'max_encash_days',
                'carry_forward_expiry_months', 'probation_allowed', 'notice_days', 'effective_from', 'prorate'], fn ($c) => Schema::hasColumn('leave_policies', $c)));
            if ($drop) {
                $t->dropColumn($drop);
            }
        });
        foreach (['comp_off_requests', 'on_duty_requests', 'attendance_locks', 'shift_rosters', 'attendance_punches', 'attendance_devices'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('attendance_records')->whereIn('status', ['weekend', 'on_duty'])->update(['status' => DB::raw("case status when 'on_duty' then 'present' else 'holiday' end")]);
        $this->statusCheck(['present', 'absent', 'half_day', 'on_leave', 'holiday']);
        Schema::table('attendance_records', function (Blueprint $t) {
            $drop = array_values(array_filter(['punch_source', 'device_id', 'geo_distance_m', 'geo_status', 'is_miss_punch', 'late_minutes', 'early_minutes'],
                fn ($c) => Schema::hasColumn('attendance_records', $c)));
            if ($drop) {
                $t->dropColumn($drop);
            }
        });
        Schema::table('attendance_policies', function (Blueprint $t) {
            $drop = array_values(array_filter(['geofence_mode', 'half_day_hours', 'full_day_hours', 'overtime_after_hours', 'miss_punch_action', 'weekly_off'],
                fn ($c) => Schema::hasColumn('attendance_policies', $c)));
            if ($drop) {
                $t->dropColumn($drop);
            }
        });
        Schema::table('branches', function (Blueprint $t) {
            $drop = array_values(array_filter(['geo_latitude', 'geo_longitude', 'geo_radius_m'], fn ($c) => Schema::hasColumn('branches', $c)));
            if ($drop) {
                $t->dropColumn($drop);
            }
        });
        Cache::forget('api_schema_v2');
    }
};
