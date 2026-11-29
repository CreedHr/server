<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            if (! Schema::hasColumn('attendance_records', 'clock_in_latitude')) {
                $table->decimal('clock_in_latitude', 10, 8)->nullable()->after('clock_in');
            }
            if (! Schema::hasColumn('attendance_records', 'clock_in_longitude')) {
                $table->decimal('clock_in_longitude', 11, 8)->nullable()->after('clock_in_latitude');
            }
            if (! Schema::hasColumn('attendance_records', 'clock_in_location')) {
                $table->text('clock_in_location')->nullable()->after('clock_in_longitude');
            }
            if (! Schema::hasColumn('attendance_records', 'clock_out_latitude')) {
                $table->decimal('clock_out_latitude', 10, 8)->nullable()->after('clock_out');
            }
            if (! Schema::hasColumn('attendance_records', 'clock_out_longitude')) {
                $table->decimal('clock_out_longitude', 11, 8)->nullable()->after('clock_out_latitude');
            }
            if (! Schema::hasColumn('attendance_records', 'clock_out_location')) {
                $table->text('clock_out_location')->nullable()->after('clock_out_longitude');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $columns = [
                'clock_in_latitude',
                'clock_in_longitude',
                'clock_in_location',
                'clock_out_latitude',
                'clock_out_longitude',
                'clock_out_location',
            ];

            foreach ($columns as $column) {
                if (Schema::hasColumn('attendance_records', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
