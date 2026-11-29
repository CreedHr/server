<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Colleges / institutions — carries the geographic hierarchy:
        // country -> state -> zone -> hq_name -> campus(college).
        Schema::create('recruitment_colleges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('code', 40)->nullable();
            $table->string('college_type', 40)->nullable(); // university / college / institute
            $table->string('country', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('zone', 100)->nullable();        // e.g. North / South / East / West / regional zone
            $table->string('hq_name')->nullable();          // regional HQ / office owning this campus
            $table->string('city', 100)->nullable();
            $table->string('pincode', 20)->nullable();
            $table->text('address')->nullable();
            $table->string('website')->nullable();
            $table->string('tier', 10)->nullable();         // A / B / C ranking
            $table->string('contact_person')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'state'], 'colleges_company_state_idx');
            $table->index(['company_id', 'zone'], 'colleges_company_zone_idx');
            $table->index(['company_id', 'country'], 'colleges_company_country_idx');
            $table->index(['company_id', 'is_active'], 'colleges_company_active_idx');
        });

        // Campus hiring drives — a hiring event, optionally tied to a college.
        Schema::create('campus_drives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('college_id')->nullable()->constrained('recruitment_colleges')->nullOnDelete();
            $table->foreignId('pipeline_id')->nullable()->constrained('hiring_pipelines')->nullOnDelete();
            $table->string('drive_code', 40)->nullable();
            $table->string('title');
            $table->string('campus_type', 20)->default('offline'); // online / offline / hybrid
            $table->string('hiring_type', 30)->default('fulltime'); // internship / fulltime / trainee
            $table->text('description')->nullable();
            $table->text('eligibility_criteria')->nullable();
            $table->date('registration_start_date')->nullable();
            $table->date('registration_end_date')->nullable();
            $table->date('drive_date')->nullable();
            $table->string('venue')->nullable();
            $table->string('coordinator_name')->nullable();
            $table->string('coordinator_email')->nullable();
            $table->string('coordinator_mobile', 30)->nullable();
            $table->string('public_token', 64)->nullable();      // public application form link token
            $table->string('status', 30)->default('draft');      // CampusDriveStatus enum
            // Denormalized location (copied from college) for fast area-wise filtering.
            $table->string('country', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('zone', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'drive_code'], 'campus_drives_company_code_uniq');
            $table->unique('public_token', 'campus_drives_public_token_uniq');
            $table->index(['company_id', 'status'], 'campus_drives_company_status_idx');
            $table->index(['company_id', 'state'], 'campus_drives_company_state_idx');
            $table->index(['company_id', 'zone'], 'campus_drives_company_zone_idx');
            $table->index(['college_id', 'status'], 'campus_drives_college_status_idx');
        });

        // Normalized candidate education records.
        Schema::create('candidate_educations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('candidate_profile_id')->constrained('candidate_profiles')->cascadeOnDelete();
            $table->string('qualification')->nullable(); // e.g. B.Tech, MBA
            $table->string('stream')->nullable();         // e.g. Computer Science
            $table->string('college_name')->nullable();
            $table->string('university')->nullable();
            $table->unsignedSmallInteger('passing_year')->nullable();
            $table->decimal('percentage', 5, 2)->nullable();
            $table->decimal('cgpa', 4, 2)->nullable();
            $table->unsignedTinyInteger('active_backlogs')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'candidate_profile_id'], 'cand_edu_company_profile_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('candidate_educations');
        Schema::dropIfExists('campus_drives');
        Schema::dropIfExists('recruitment_colleges');
    }
};
