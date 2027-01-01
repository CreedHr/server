<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bug fix (2026-12-23): approving a WFH request failed with "One of the values is not allowed."
 *
 * 2026_05_26_000002_add_wfh_support_to_attendance_records added `wfh` to the attendance status
 * values; 2026_12_07_000001_attendance_and_leave rebuilt the Postgres CHECK constraint with
 * present / absent / half_day / on_leave / holiday / weekend / on_duty and dropped `wfh` again.
 * WFHApplication (on approval) and AttendanceRecord (processing a WFH day) still write
 * status = 'wfh', so both failed. This puts `wfh` back and keeps `on_duty`.
 */
return new class extends Migration
{
    private const WITH_WFH = ['present', 'absent', 'half_day', 'on_leave', 'holiday', 'weekend', 'on_duty', 'wfh'];
    private const WITHOUT_WFH = ['present', 'absent', 'half_day', 'on_leave', 'holiday', 'weekend', 'on_duty'];

    public function up(): void
    {
        $this->setStatuses(self::WITH_WFH);
    }

    public function down(): void
    {
        // only safe when no row uses 'wfh'
        if (! DB::table('attendance_records')->where('status', 'wfh')->exists()) {
            $this->setStatuses(self::WITHOUT_WFH);
        }
    }

    private function setStatuses(array $values): void
    {
        $quoted = implode(',', array_map(fn ($v) => "'{$v}'", $values));
        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE attendance_records DROP CONSTRAINT IF EXISTS attendance_records_status_check');
            DB::statement("ALTER TABLE attendance_records ADD CONSTRAINT attendance_records_status_check CHECK (status IN ({$quoted}))");
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE attendance_records MODIFY COLUMN status ENUM({$quoted}) NOT NULL DEFAULT 'present'");
        }
        \Illuminate\Support\Facades\Cache::forget('api_schema_v2');
    }
};
