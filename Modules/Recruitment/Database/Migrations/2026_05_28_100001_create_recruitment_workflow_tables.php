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
        Schema::create('requisition_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('requisition_id')->constrained('job_requisitions')->cascadeOnDelete();
            $table->unsignedTinyInteger('step_order')->default(1);
            $table->string('approver_role', 50)->nullable();
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('Pending');
            $table->text('comments')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('acted_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'requisition_id']);
            $table->index(['requisition_id', 'step_order']);
            $table->index(['approver_id', 'status']);
        });

        Schema::create('hiring_pipelines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'is_active']);
            $table->index(['company_id', 'is_default']);
        });

        Schema::create('pipeline_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('pipeline_id')->constrained('hiring_pipelines')->cascadeOnDelete();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('stage_type', 30)->default('custom');
            $table->unsignedInteger('sort_order')->default(0);
            $table->decimal('passing_score', 5, 2)->nullable();
            $table->boolean('is_mandatory')->default(true);
            $table->boolean('is_terminal')->default(false);
            $table->string('color', 20)->nullable();
            $table->json('auto_email_config')->nullable();
            $table->json('interviewer_ids')->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'pipeline_id']);
            $table->index(['pipeline_id', 'sort_order']);
            $table->unique(['pipeline_id', 'slug']);
        });

        if (Schema::hasColumn('job_postings', 'hiring_pipeline_id')) {
            Schema::table('job_postings', function (Blueprint $table) {
                $table->foreign('hiring_pipeline_id')
                    ->references('id')
                    ->on('hiring_pipelines')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasColumn('interview_rounds', 'pipeline_stage_id')) {
            Schema::table('interview_rounds', function (Blueprint $table) {
                $table->foreign('pipeline_stage_id')
                    ->references('id')
                    ->on('pipeline_stages')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasColumn('interviews', 'pipeline_stage_id')) {
            Schema::table('interviews', function (Blueprint $table) {
                $table->foreign('pipeline_stage_id')
                    ->references('id')
                    ->on('pipeline_stages')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('interviews', 'pipeline_stage_id')) {
            Schema::table('interviews', function (Blueprint $table) {
                $table->dropForeign(['pipeline_stage_id']);
            });
        }

        if (Schema::hasColumn('interview_rounds', 'pipeline_stage_id')) {
            Schema::table('interview_rounds', function (Blueprint $table) {
                $table->dropForeign(['pipeline_stage_id']);
            });
        }

        if (Schema::hasColumn('job_postings', 'hiring_pipeline_id')) {
            Schema::table('job_postings', function (Blueprint $table) {
                $table->dropForeign(['hiring_pipeline_id']);
            });
        }

        Schema::dropIfExists('pipeline_stages');
        Schema::dropIfExists('hiring_pipelines');
        Schema::dropIfExists('requisition_approvals');
    }
};
