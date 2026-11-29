<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Recruitment\Database\Migrations\Concerns\BackfillsCompanyId;

return new class extends Migration
{
    use BackfillsCompanyId;

    public function up(): void
    {
        Schema::create('candidate_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('email');
            $table->string('phone', 30)->nullable();
            $table->string('current_company')->nullable();
            $table->string('current_position')->nullable();
            $table->unsignedSmallInteger('experience_years')->default(0);
            $table->decimal('current_salary', 15, 2)->nullable();
            $table->decimal('expected_salary', 15, 2)->nullable();
            $table->string('notice_period', 50)->nullable();
            $table->string('portfolio_url')->nullable();
            $table->string('linkedin_url')->nullable();
            $table->text('skills')->nullable();
            $table->json('education')->nullable();
            $table->json('work_experience')->nullable();
            $table->string('resume_path')->nullable();
            $table->json('parsed_resume_data')->nullable();
            $table->string('duplicate_hash', 64)->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('verification_token', 64)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('country', 100)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'email']);
            $table->index(['company_id', 'duplicate_hash']);
            $table->unique(['company_id', 'email']);
        });

        Schema::create('recruitment_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('job_posting_id')->constrained('job_postings')->cascadeOnDelete();
            $table->foreignId('candidate_profile_id')->constrained('candidate_profiles')->cascadeOnDelete();
            $table->foreignId('candidate_id')->nullable()->constrained('candidates')->nullOnDelete();
            $table->foreignId('pipeline_id')->nullable()->constrained('hiring_pipelines')->nullOnDelete();
            $table->foreignId('current_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
            $table->foreignId('source_id')->nullable()->constrained('candidate_sources')->nullOnDelete();
            $table->foreignId('referral_employee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('vendor_id')->nullable(); // FK added after recruitment_vendors table
            $table->string('application_code', 30)->nullable();
            $table->string('status', 30)->default('Applied');
            $table->date('applied_at');
            $table->decimal('overall_score', 5, 2)->nullable();
            $table->text('cover_letter')->nullable();
            $table->string('resume_path')->nullable();
            $table->json('custom_fields')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('hired_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status'], 'recruit_apps_company_status_idx');
            $table->index(['job_posting_id', 'status'], 'recruit_apps_job_status_idx');
            $table->index(['candidate_profile_id', 'job_posting_id'], 'recruit_apps_profile_job_idx');
            $table->unique(['company_id', 'application_code'], 'recruit_apps_company_code_uniq');
        });

        Schema::create('application_stage_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('application_id')->constrained('recruitment_applications')->cascadeOnDelete();
            $table->foreignId('from_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
            $table->foreignId('to_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('stage_score', 5, 2)->nullable();
            $table->foreignId('moved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('moved_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'application_id']);
            $table->index(['application_id', 'moved_at']);
        });

        Schema::create('job_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('job_posting_id')->constrained('job_postings')->cascadeOnDelete();
            $table->string('skill_name');
            $table->string('skill_level', 20)->nullable();
            $table->boolean('is_required')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'job_posting_id']);
            $table->index(['job_posting_id', 'skill_name']);
        });

        Schema::create('candidate_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('candidate_profile_id')->constrained('candidate_profiles')->cascadeOnDelete();
            $table->foreignId('application_id')->nullable()->constrained('recruitment_applications')->nullOnDelete();
            $table->string('document_type', 50);
            $table->string('file_name');
            $table->string('file_path');
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'candidate_profile_id']);
            $table->index(['application_id', 'document_type']);
        });

        Schema::create('candidate_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('candidate_profile_id')->constrained('candidate_profiles')->cascadeOnDelete();
            $table->foreignId('application_id')->nullable()->constrained('recruitment_applications')->nullOnDelete();
            $table->text('note');
            $table->boolean('is_private')->default(false);
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'candidate_profile_id']);
            $table->index(['application_id', 'created_at']);
        });

        Schema::create('candidate_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('color', 20)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'name']);
        });

        Schema::create('candidate_tag_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('candidate_profile_id')->constrained('candidate_profiles')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('candidate_tags')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['candidate_profile_id', 'tag_id']);
            $table->index(['company_id', 'tag_id']);
        });

        if (Schema::hasColumn('candidates', 'candidate_profile_id')) {
            Schema::table('candidates', function (Blueprint $table) {
                $table->foreign('candidate_profile_id')
                    ->references('id')
                    ->on('candidate_profiles')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('candidates', 'candidate_profile_id')) {
            Schema::table('candidates', function (Blueprint $table) {
                $table->dropForeign(['candidate_profile_id']);
            });
        }

        Schema::dropIfExists('candidate_tag_assignments');
        Schema::dropIfExists('candidate_tags');
        Schema::dropIfExists('candidate_notes');
        Schema::dropIfExists('candidate_documents');
        Schema::dropIfExists('job_skills');
        Schema::dropIfExists('application_stage_history');
        Schema::dropIfExists('recruitment_applications');
        Schema::dropIfExists('candidate_profiles');
    }
};
