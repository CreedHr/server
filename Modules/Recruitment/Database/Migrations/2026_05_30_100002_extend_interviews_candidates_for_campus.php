<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Campus candidates are not tied to a job posting / source.
        Schema::table('candidates', function (Blueprint $table) {
            $table->unsignedBigInteger('job_id')->nullable()->change();
            $table->unsignedBigInteger('source_id')->nullable()->change();
        });

        if (! Schema::hasColumn('candidates', 'campus_drive_id')) {
            Schema::table('candidates', function (Blueprint $table) {
                $table->foreignId('campus_drive_id')->nullable()->after('job_id')
                    ->constrained('campus_drives')->nullOnDelete();
            });
        }

        // Campus interviews use ad-hoc rounds/modes and have no job posting.
        Schema::table('interviews', function (Blueprint $table) {
            $table->unsignedBigInteger('job_id')->nullable()->change();
            $table->unsignedBigInteger('round_id')->nullable()->change();
            $table->unsignedBigInteger('interview_type_id')->nullable()->change();
        });

        // Campus offers are not tied to a job posting.
        Schema::table('offers', function (Blueprint $table) {
            $table->unsignedBigInteger('job_id')->nullable()->change();
        });

        Schema::table('interviews', function (Blueprint $table) {
            if (! Schema::hasColumn('interviews', 'round_name')) {
                $table->string('round_name')->nullable()->after('round_id');
            }
            if (! Schema::hasColumn('interviews', 'round_sequence')) {
                $table->unsignedTinyInteger('round_sequence')->nullable()->after('round_name');
            }
            if (! Schema::hasColumn('interviews', 'mode')) {
                $table->string('mode', 30)->nullable()->after('round_sequence'); // online / offline / telephonic
            }
            if (! Schema::hasColumn('interviews', 'result')) {
                $table->string('result', 30)->nullable()->after('feedback_submitted'); // selected / rejected / on_hold / pending
            }
        });
    }

    public function down(): void
    {
        Schema::table('interviews', function (Blueprint $table) {
            foreach (['round_name', 'round_sequence', 'mode', 'result'] as $col) {
                if (Schema::hasColumn('interviews', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        if (Schema::hasColumn('candidates', 'campus_drive_id')) {
            Schema::table('candidates', function (Blueprint $table) {
                $table->dropConstrainedForeignId('campus_drive_id');
            });
        }
    }
};
