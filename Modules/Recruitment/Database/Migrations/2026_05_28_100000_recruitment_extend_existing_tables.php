<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Recruitment\Database\Migrations\Concerns\BackfillsCompanyId;

return new class extends Migration
{
    use BackfillsCompanyId;

    private array $tenantTables = [
        'job_requisitions',
        'job_postings',
        'candidates',
        'interviews',
        'interview_feedback',
        'offers',
        'interview_rounds',
        'candidate_sources',
    ];

    public function up(): void
    {
        $this->extendJobRequisitions();
        $this->extendJobPostings();
        $this->extendCandidates();
        $this->extendInterviews();
        $this->extendInterviewFeedback();
        $this->extendOffers();
        $this->extendInterviewRounds();
        $this->extendCandidateSources();

        foreach ($this->tenantTables as $table) {
            $this->backfillCompanyId($table);
        }
    }

    public function down(): void
    {
        $this->dropTenantColumns('candidate_sources');
        $this->dropInterviewRoundsColumns();
        $this->dropOffersColumns();
        $this->dropInterviewFeedbackColumns();
        $this->dropInterviewsColumns();
        $this->dropCandidatesColumns();
        $this->dropJobPostingsColumns();
        $this->dropJobRequisitionsColumns();
    }

    private function extendJobRequisitions(): void
    {
        Schema::table('job_requisitions', function (Blueprint $table) {
            if (! Schema::hasColumn('job_requisitions', 'company_id')) {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
                $table->index('company_id');
            }
            if (! Schema::hasColumn('job_requisitions', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('job_requisitions', 'requested_by')) {
                $table->foreignId('requested_by')->nullable()->after('department_id')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('job_requisitions', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable()->after('approval_date');
            }
            if (! Schema::hasColumn('job_requisitions', 'reopened_at')) {
                $table->timestamp('reopened_at')->nullable()->after('rejection_reason');
            }
            if (! Schema::hasColumn('job_requisitions', 'reopened_by')) {
                $table->foreignId('reopened_by')->nullable()->after('reopened_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('job_requisitions', 'on_hold_reason')) {
                $table->text('on_hold_reason')->nullable()->after('reopened_by');
            }
            if (! Schema::hasColumn('job_requisitions', 'current_approval_step')) {
                $table->unsignedTinyInteger('current_approval_step')->default(0)->after('on_hold_reason');
            }
            if (! Schema::hasColumn('job_requisitions', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        if (Schema::hasColumn('job_requisitions', 'status')) {
            $this->convertStatusToString('job_requisitions', 'Draft');
            DB::table('job_requisitions')
                ->where('status', 'Pending Approval')
                ->update(['status' => 'Pending']);
        }
    }

    private function extendJobPostings(): void
    {
        Schema::table('job_postings', function (Blueprint $table) {
            if (! Schema::hasColumn('job_postings', 'company_id')) {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
                $table->index('company_id');
            }
            if (! Schema::hasColumn('job_postings', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('job_postings', 'seo_slug')) {
                $table->string('seo_slug')->nullable()->after('title');
                $table->index('seo_slug');
            }
            if (! Schema::hasColumn('job_postings', 'work_mode')) {
                $table->string('work_mode', 20)->default('onsite')->after('location_id');
            }
            if (! Schema::hasColumn('job_postings', 'is_internal')) {
                $table->boolean('is_internal')->default(false)->after('is_featured');
            }
            if (! Schema::hasColumn('job_postings', 'openings_count')) {
                $table->unsignedInteger('openings_count')->default(1)->after('is_internal');
            }
            if (! Schema::hasColumn('job_postings', 'views_count')) {
                $table->unsignedInteger('views_count')->default(0)->after('openings_count');
            }
            if (! Schema::hasColumn('job_postings', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->after('application_deadline');
            }
            if (! Schema::hasColumn('job_postings', 'hiring_pipeline_id')) {
                $table->unsignedBigInteger('hiring_pipeline_id')->nullable()->after('requisition_id');
            }
            if (! Schema::hasColumn('job_postings', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    private function extendCandidates(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            if (! Schema::hasColumn('candidates', 'company_id')) {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
                $table->index('company_id');
            }
            if (! Schema::hasColumn('candidates', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('candidates', 'candidate_profile_id')) {
                $table->unsignedBigInteger('candidate_profile_id')->nullable()->after('job_id');
                $table->index('candidate_profile_id');
            }
            if (! Schema::hasColumn('candidates', 'email_verified_at')) {
                $table->timestamp('email_verified_at')->nullable()->after('email');
            }
            if (! Schema::hasColumn('candidates', 'verification_token')) {
                $table->string('verification_token', 64)->nullable()->after('email_verified_at');
            }
            if (! Schema::hasColumn('candidates', 'duplicate_hash')) {
                $table->string('duplicate_hash', 64)->nullable()->after('verification_token');
                $table->index(['company_id', 'duplicate_hash']);
            }
            if (! Schema::hasColumn('candidates', 'parsed_resume_data')) {
                $table->json('parsed_resume_data')->nullable()->after('resume_path');
            }
            if (! Schema::hasColumn('candidates', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    private function extendInterviews(): void
    {
        Schema::table('interviews', function (Blueprint $table) {
            if (! Schema::hasColumn('interviews', 'company_id')) {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
                $table->index('company_id');
            }
            if (! Schema::hasColumn('interviews', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('interviews', 'pipeline_stage_id')) {
                $table->unsignedBigInteger('pipeline_stage_id')->nullable()->after('round_id');
            }
            if (! Schema::hasColumn('interviews', 'reminder_sent_at')) {
                $table->timestamp('reminder_sent_at')->nullable()->after('feedback_submitted');
            }
            if (! Schema::hasColumn('interviews', 'rescheduled_from_id')) {
                $table->foreignId('rescheduled_from_id')->nullable()->after('reminder_sent_at')->constrained('interviews')->nullOnDelete();
            }
            if (! Schema::hasColumn('interviews', 'notes')) {
                $table->text('notes')->nullable()->after('rescheduled_from_id');
            }
            if (! Schema::hasColumn('interviews', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    private function extendInterviewFeedback(): void
    {
        Schema::table('interview_feedback', function (Blueprint $table) {
            if (! Schema::hasColumn('interview_feedback', 'company_id')) {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
                $table->index('company_id');
            }
            if (! Schema::hasColumn('interview_feedback', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('interview_feedback', 'evaluation_template_id')) {
                $table->unsignedBigInteger('evaluation_template_id')->nullable()->after('interview_id');
            }
            if (! Schema::hasColumn('interview_feedback', 'category_scores')) {
                $table->json('category_scores')->nullable()->after('overall_rating');
            }
            if (! Schema::hasColumn('interview_feedback', 'weighted_score')) {
                $table->decimal('weighted_score', 5, 2)->nullable()->after('category_scores');
            }
            if (! Schema::hasColumn('interview_feedback', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    private function extendOffers(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            if (! Schema::hasColumn('offers', 'company_id')) {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
                $table->index('company_id');
            }
            if (! Schema::hasColumn('offers', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('offers', 'compensation_breakup')) {
                $table->json('compensation_breakup')->nullable()->after('benefits');
            }
            if (! Schema::hasColumn('offers', 'joining_date')) {
                $table->date('joining_date')->nullable()->after('start_date');
            }
            if (! Schema::hasColumn('offers', 'joining_confirmed_at')) {
                $table->timestamp('joining_confirmed_at')->nullable()->after('joining_date');
            }
            if (! Schema::hasColumn('offers', 'released_at')) {
                $table->timestamp('released_at')->nullable()->after('response_date');
            }
            if (! Schema::hasColumn('offers', 'current_approval_step')) {
                $table->unsignedTinyInteger('current_approval_step')->default(0)->after('approved_by');
            }
            if (! Schema::hasColumn('offers', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    private function extendInterviewRounds(): void
    {
        Schema::table('interview_rounds', function (Blueprint $table) {
            if (! Schema::hasColumn('interview_rounds', 'company_id')) {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
                $table->index('company_id');
            }
            if (! Schema::hasColumn('interview_rounds', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('interview_rounds', 'pipeline_stage_id')) {
                $table->unsignedBigInteger('pipeline_stage_id')->nullable()->after('job_id');
            }
            if (! Schema::hasColumn('interview_rounds', 'stage_type')) {
                $table->string('stage_type', 30)->default('interview')->after('name');
            }
            if (! Schema::hasColumn('interview_rounds', 'passing_score')) {
                $table->decimal('passing_score', 5, 2)->nullable()->after('stage_type');
            }
            if (! Schema::hasColumn('interview_rounds', 'is_mandatory')) {
                $table->boolean('is_mandatory')->default(true)->after('passing_score');
            }
            if (! Schema::hasColumn('interview_rounds', 'auto_email_template')) {
                $table->string('auto_email_template')->nullable()->after('is_mandatory');
            }
            if (! Schema::hasColumn('interview_rounds', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    private function extendCandidateSources(): void
    {
        Schema::table('candidate_sources', function (Blueprint $table) {
            if (! Schema::hasColumn('candidate_sources', 'company_id')) {
                $table->foreignId('company_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
                $table->index('company_id');
            }
            if (! Schema::hasColumn('candidate_sources', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('candidate_sources', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    private function dropTenantColumns(string $tableName): void
    {
        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (Schema::hasColumn($tableName, 'deleted_at')) {
                $table->dropSoftDeletes();
            }
            if (Schema::hasColumn($tableName, 'updated_by')) {
                $table->dropConstrainedForeignId('updated_by');
            }
            if (Schema::hasColumn($tableName, 'company_id')) {
                $table->dropConstrainedForeignId('company_id');
            }
        });
    }

    private function dropJobRequisitionsColumns(): void
    {
        Schema::table('job_requisitions', function (Blueprint $table) {
            $columns = [
                'deleted_at', 'current_approval_step', 'on_hold_reason',
                'reopened_by', 'reopened_at', 'rejection_reason', 'requested_by',
                'updated_by', 'company_id',
            ];
            foreach ($columns as $column) {
                if (Schema::hasColumn('job_requisitions', $column)) {
                    if (in_array($column, ['updated_by', 'reopened_by', 'requested_by', 'company_id'], true)) {
                        $table->dropConstrainedForeignId($column);
                    } elseif ($column === 'deleted_at') {
                        $table->dropSoftDeletes();
                    } else {
                        $table->dropColumn($column);
                    }
                }
            }
        });
    }

    private function dropJobPostingsColumns(): void
    {
        Schema::table('job_postings', function (Blueprint $table) {
            if (Schema::hasColumn('job_postings', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
            foreach (['updated_by', 'company_id'] as $fk) {
                if (Schema::hasColumn('job_postings', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
            foreach (['seo_slug', 'work_mode', 'is_internal', 'openings_count', 'views_count', 'expires_at', 'hiring_pipeline_id'] as $col) {
                if (Schema::hasColumn('job_postings', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    private function dropCandidatesColumns(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            if (Schema::hasColumn('candidates', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
            foreach (['updated_by', 'company_id'] as $fk) {
                if (Schema::hasColumn('candidates', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
            foreach (['candidate_profile_id', 'email_verified_at', 'verification_token', 'duplicate_hash', 'parsed_resume_data'] as $col) {
                if (Schema::hasColumn('candidates', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    private function dropInterviewsColumns(): void
    {
        Schema::table('interviews', function (Blueprint $table) {
            if (Schema::hasColumn('interviews', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
            if (Schema::hasColumn('interviews', 'rescheduled_from_id')) {
                $table->dropConstrainedForeignId('rescheduled_from_id');
            }
            foreach (['updated_by', 'company_id'] as $fk) {
                if (Schema::hasColumn('interviews', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
            foreach (['pipeline_stage_id', 'reminder_sent_at', 'notes'] as $col) {
                if (Schema::hasColumn('interviews', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    private function dropInterviewFeedbackColumns(): void
    {
        Schema::table('interview_feedback', function (Blueprint $table) {
            if (Schema::hasColumn('interview_feedback', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
            foreach (['updated_by', 'company_id'] as $fk) {
                if (Schema::hasColumn('interview_feedback', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
            foreach (['evaluation_template_id', 'category_scores', 'weighted_score'] as $col) {
                if (Schema::hasColumn('interview_feedback', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    private function dropOffersColumns(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            if (Schema::hasColumn('offers', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
            foreach (['updated_by', 'company_id'] as $fk) {
                if (Schema::hasColumn('offers', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
            foreach (['compensation_breakup', 'joining_date', 'joining_confirmed_at', 'released_at', 'current_approval_step'] as $col) {
                if (Schema::hasColumn('offers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    private function dropInterviewRoundsColumns(): void
    {
        Schema::table('interview_rounds', function (Blueprint $table) {
            if (Schema::hasColumn('interview_rounds', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
            foreach (['updated_by', 'company_id'] as $fk) {
                if (Schema::hasColumn('interview_rounds', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
            foreach (['pipeline_stage_id', 'stage_type', 'passing_score', 'is_mandatory', 'auto_email_template'] as $col) {
                if (Schema::hasColumn('interview_rounds', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
