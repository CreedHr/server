<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2, row 141 (employee audit trail): a cancelled request is kept as history instead of
 * being deleted. Adds a 'cancelled' status plus who / when / why to the five request tables.
 */
return new class extends Migration
{
    private const TABLES = ['leave_applications', 'attendance_regularizations', 'on_duty_requests', 'wfh_application', 'comp_off_requests'];

    /** tables whose status has a CHECK constraint (the others are free text) */
    private const CHECKED = ['leave_applications', 'attendance_regularizations', 'wfh_application'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (! Schema::hasColumn($table, 'cancelled_at')) {
                    $t->timestamp('cancelled_at')->nullable();
                }
                if (! Schema::hasColumn($table, 'cancelled_by')) {
                    $t->unsignedBigInteger('cancelled_by')->nullable();
                }
                if (! Schema::hasColumn($table, 'cancel_reason')) {
                    $t->text('cancel_reason')->nullable();
                }
            });
        }
        $this->statuses(['pending', 'approved', 'rejected', 'cancelled']);
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('status', 'cancelled')->update(['status' => 'rejected']);
            }
        }
        $this->statuses(['pending', 'approved', 'rejected']);
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table)) {
                Schema::table($table, function (Blueprint $t) use ($table) {
                    foreach (['cancelled_at', 'cancelled_by', 'cancel_reason'] as $c) {
                        if (Schema::hasColumn($table, $c)) {
                            $t->dropColumn($c);
                        }
                    }
                });
            }
        }
    }

    private function statuses(array $values): void
    {
        $driver = DB::getDriverName();
        foreach (self::CHECKED as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if ($driver === 'pgsql') {
                $list = implode(', ', array_map(fn ($v) => "'{$v}'::character varying", $values));
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_status_check");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_status_check CHECK (status::text = ANY (ARRAY[{$list}]::text[]))");
            } elseif ($driver === 'mysql') {
                $list = implode(', ', array_map(fn ($v) => "'{$v}'", $values));
                DB::statement("ALTER TABLE {$table} MODIFY status ENUM({$list}) NOT NULL DEFAULT 'pending'");
            }
        }
    }
};
