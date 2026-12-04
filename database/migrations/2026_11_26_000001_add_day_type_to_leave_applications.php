<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Half-day and short leave.
 *
 *   day_type   full | first_half | second_half | short
 *   start_time / end_time   the window of a short leave (a few hours out of the day)
 *   total_days becomes numeric so a half day can be stored as 0.5
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('leave_applications', 'day_type')) {
                $table->string('day_type', 20)->default('full')->after('end_date');
            }
            if (! Schema::hasColumn('leave_applications', 'start_time')) {
                $table->time('start_time')->nullable()->after('day_type');
            }
            if (! Schema::hasColumn('leave_applications', 'end_time')) {
                $table->time('end_time')->nullable()->after('start_time');
            }
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE leave_applications ALTER COLUMN total_days TYPE numeric(6,2) USING total_days::numeric');
        } else {
            Schema::table('leave_applications', fn (Blueprint $table) => $table->decimal('total_days', 6, 2)->change());
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE leave_applications ALTER COLUMN total_days TYPE integer USING ceil(total_days)::integer');
        } else {
            Schema::table('leave_applications', fn (Blueprint $table) => $table->integer('total_days')->change());
        }
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropColumn(['day_type', 'start_time', 'end_time']);
        });
    }
};
