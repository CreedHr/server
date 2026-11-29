<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidate_profiles', function (Blueprint $table) {
            if (! Schema::hasColumn('candidate_profiles', 'gender')) {
                $table->string('gender', 20)->nullable()->after('phone');
            }
            if (! Schema::hasColumn('candidate_profiles', 'date_of_birth')) {
                $table->date('date_of_birth')->nullable()->after('gender');
            }
            if (! Schema::hasColumn('candidate_profiles', 'address')) {
                $table->text('address')->nullable()->after('city');
            }
            if (! Schema::hasColumn('candidate_profiles', 'state')) {
                $table->string('state', 100)->nullable()->after('city');
            }
            if (! Schema::hasColumn('candidate_profiles', 'zone')) {
                $table->string('zone', 100)->nullable()->after('state');
            }
            if (! Schema::hasColumn('candidate_profiles', 'pincode')) {
                $table->string('pincode', 20)->nullable()->after('zone');
            }
            if (! Schema::hasColumn('candidate_profiles', 'github_url')) {
                $table->string('github_url')->nullable()->after('linkedin_url');
            }
            if (! Schema::hasColumn('candidate_profiles', 'preferred_role')) {
                $table->string('preferred_role')->nullable()->after('github_url');
            }
            if (! Schema::hasColumn('candidate_profiles', 'relocate_ready')) {
                $table->boolean('relocate_ready')->default(false)->after('preferred_role');
            }
            if (! Schema::hasColumn('candidate_profiles', 'photo_path')) {
                $table->string('photo_path')->nullable()->after('resume_path');
            }
            if (! Schema::hasColumn('candidate_profiles', 'declaration_accepted_at')) {
                $table->timestamp('declaration_accepted_at')->nullable();
            }
        });

        Schema::table('candidate_profiles', function (Blueprint $table) {
            $table->index(['company_id', 'state'], 'cand_profiles_company_state_idx');
            $table->index(['company_id', 'zone'], 'cand_profiles_company_zone_idx');
        });

        // Campus applications may not be tied to a job posting, so allow null.
        Schema::table('recruitment_applications', function (Blueprint $table) {
            $table->unsignedBigInteger('job_posting_id')->nullable()->change();
        });

        Schema::table('recruitment_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('recruitment_applications', 'campus_drive_id')) {
                $table->foreignId('campus_drive_id')->nullable()->after('job_posting_id')
                    ->constrained('campus_drives')->nullOnDelete();
            }
            // Denormalized location for fast state/zone-wise filtering on the board & analytics.
            if (! Schema::hasColumn('recruitment_applications', 'country')) {
                $table->string('country', 100)->nullable();
            }
            if (! Schema::hasColumn('recruitment_applications', 'state')) {
                $table->string('state', 100)->nullable();
            }
            if (! Schema::hasColumn('recruitment_applications', 'zone')) {
                $table->string('zone', 100)->nullable();
            }
            if (! Schema::hasColumn('recruitment_applications', 'city')) {
                $table->string('city', 100)->nullable();
            }
        });

        Schema::table('recruitment_applications', function (Blueprint $table) {
            $table->index(['company_id', 'campus_drive_id'], 'recruit_apps_company_drive_idx');
            $table->index(['company_id', 'state'], 'recruit_apps_company_state_idx');
            $table->index(['company_id', 'zone'], 'recruit_apps_company_zone_idx');
        });

        Schema::table('interviews', function (Blueprint $table) {
            if (! Schema::hasColumn('interviews', 'campus_drive_id')) {
                $table->foreignId('campus_drive_id')->nullable()->after('company_id')
                    ->constrained('campus_drives')->nullOnDelete();
            }
        });

        Schema::table('offers', function (Blueprint $table) {
            if (! Schema::hasColumn('offers', 'campus_drive_id')) {
                $table->foreignId('campus_drive_id')->nullable()->after('company_id')
                    ->constrained('campus_drives')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            if (Schema::hasColumn('offers', 'campus_drive_id')) {
                $table->dropForeign(['campus_drive_id']);
                $table->dropColumn('campus_drive_id');
            }
        });

        Schema::table('interviews', function (Blueprint $table) {
            if (Schema::hasColumn('interviews', 'campus_drive_id')) {
                $table->dropForeign(['campus_drive_id']);
                $table->dropColumn('campus_drive_id');
            }
        });

        Schema::table('recruitment_applications', function (Blueprint $table) {
            $table->dropIndex('recruit_apps_company_drive_idx');
            $table->dropIndex('recruit_apps_company_state_idx');
            $table->dropIndex('recruit_apps_company_zone_idx');
            if (Schema::hasColumn('recruitment_applications', 'campus_drive_id')) {
                $table->dropForeign(['campus_drive_id']);
                $table->dropColumn('campus_drive_id');
            }
            $table->dropColumn(['country', 'state', 'zone', 'city']);
        });

        Schema::table('candidate_profiles', function (Blueprint $table) {
            $table->dropIndex('cand_profiles_company_state_idx');
            $table->dropIndex('cand_profiles_company_zone_idx');
            $table->dropColumn([
                'gender', 'date_of_birth', 'address', 'state', 'zone', 'pincode',
                'github_url', 'preferred_role', 'relocate_ready', 'photo_path', 'declaration_accepted_at',
            ]);
        });
    }
};
