<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $withWfh = ['present', 'absent', 'half_day', 'on_leave', 'holiday', 'wfh'];
    private array $withoutWfh = ['present', 'absent', 'half_day', 'on_leave', 'holiday'];

    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->boolean('is_wfh')->default(false)->after('is_weekend');
        });

        $this->setStatusValues($this->withWfh);
    }

    public function down(): void
    {
        DB::table('attendance_records')->where('status', 'wfh')->update(['status' => 'present']);

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropColumn('is_wfh');
        });

        $this->setStatusValues($this->withoutWfh);
    }

    private function setStatusValues(array $values): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $quoted = implode(',', array_map(fn ($v) => "'{$v}'", $values));

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE attendance_records MODIFY COLUMN status ENUM({$quoted}) NOT NULL DEFAULT 'present'");
        } elseif ($driver === 'pgsql') {
            // Laravel enums on Postgres are varchar + CHECK constraint named {table}_{column}_check
            DB::statement('ALTER TABLE attendance_records DROP CONSTRAINT IF EXISTS attendance_records_status_check');
            DB::statement("ALTER TABLE attendance_records ADD CONSTRAINT attendance_records_status_check CHECK (status IN ({$quoted}))");
        }
    }
};
