<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Performance Management.
 *
 *   review_cycles        + type, phase, phase deadlines, goal / competency weights, rating scale and labels,
 *                          self / skip-level / HOD / 360 settings, bell-curve distribution, eligibility
 *   employee_goals       + kind (individual / team / department / company), weight, metric target / actual, cascading parent,
 *                          goal library link, approval
 *   goal_checkins        continuous progress updates
 *   goal_library         reusable KRAs / goals
 *   competencies         competency library (core, functional, behavioural, leadership)
 *   employee_reviews     appraisal: stage, reviewers (manager / skip / HOD), scores, final (calibrated) rating, potential,
 *                          recommendation, increment, publication and acknowledgement
 *   appraisal_ratings    per goal / competency per rater role
 *   feedback_requests    360° feedback (peers, subordinates, others)
 *   continuous_feedback  praise / suggestions any time
 *   one_on_ones          1:1 meeting notes and action items
 *   pip_plans            performance improvement plans
 *   development_plans    individual development plans (IDP) with learning recommendations
 *   succession_plans     successors and readiness for key roles
 */
return new class extends Migration
{
    private function tenant(Blueprint $table): void
    {
        $table->unsignedBigInteger('company_id')->nullable()->index();
        $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamps();
    }

    public function up(): void
    {
        Schema::table('review_cycles', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('cycle_type', 15)->default('annual');         // quarterly, half_yearly, annual
            $table->string('phase', 15)->default('draft');               // draft, goal_setting, review, calibration, closed
            $table->date('goal_setting_until')->nullable();
            $table->date('self_review_until')->nullable();
            $table->date('manager_review_until')->nullable();
            $table->date('calibration_until')->nullable();
            $table->integer('goals_weight')->default(70);
            $table->integer('competency_weight')->default(30);
            $table->integer('rating_scale')->default(5);
            $table->string('rating_labels', 255)->nullable();
            $table->boolean('self_review')->default(true);
            $table->boolean('skip_level')->default(false);
            $table->boolean('hod_review')->default(false);
            $table->integer('peer_feedback')->default(0);                 // max 360° reviewers per employee (0 = off)
            $table->string('distribution', 100)->nullable();             // bell curve "5:10,4:20,3:40,2:20,1:10"
            $table->unsignedBigInteger('department_id')->nullable();
            $table->date('eligible_joined_before')->nullable();
        });

        Schema::create('goal_library', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->string('kra', 120)->nullable();
            $table->text('description')->nullable();
            $table->string('metric', 120)->nullable();
            $table->decimal('target_value', 14, 2)->nullable();
            $table->string('unit', 30)->nullable();
            $table->decimal('weight', 5, 2)->nullable();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('status', 20)->default('active');
            $this->tenant($table);
        });

        Schema::table('employee_goals', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('kind', 15)->default('individual');           // individual, team, department, company
            $table->string('kra', 120)->nullable();
            $table->decimal('weight', 5, 2)->nullable();
            $table->string('metric', 120)->nullable();
            $table->decimal('target_value', 14, 2)->nullable();
            $table->decimal('actual_value', 14, 2)->nullable();
            $table->string('unit', 30)->nullable();
            $table->foreignId('parent_goal_id')->nullable()->constrained('employee_goals')->nullOnDelete();
            $table->foreignId('library_id')->nullable()->constrained('goal_library')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('approval_status', 15)->default('approved');  // draft, submitted, approved, rejected (older goals: approved)
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('review_note')->nullable();
        });
        DB::statement('alter table employee_goals alter column employee_id drop not null');   // department / company goals

        Schema::create('goal_checkins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goal_id')->constrained('employee_goals')->cascadeOnDelete();
            $table->integer('progress');
            $table->decimal('actual_value', 14, 2)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('competencies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('kind', 20)->default('core');                 // core, functional, behavioural, leadership
            $table->text('description')->nullable();
            $table->text('indicators')->nullable();                      // observable behaviours
            $table->string('status', 20)->default('active');
            $this->tenant($table);
        });

        Schema::table('employee_reviews', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('stage', 15)->nullable();                      // goal_setting, self, manager, skip, hod, calibration, published, acknowledged
            $table->foreignId('skip_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('hod_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('self_submitted_at')->nullable();
            $table->timestamp('manager_submitted_at')->nullable();
            $table->timestamp('skip_submitted_at')->nullable();
            $table->timestamp('hod_submitted_at')->nullable();
            $table->text('self_comments')->nullable();
            $table->text('skip_comments')->nullable();
            $table->text('hod_comments')->nullable();
            $table->decimal('goal_score', 4, 2)->nullable();
            $table->decimal('competency_score', 4, 2)->nullable();
            $table->decimal('feedback_score', 4, 2)->nullable();
            $table->decimal('overall_score', 4, 2)->nullable();
            $table->decimal('manager_rating', 3, 1)->nullable();
            $table->decimal('final_rating', 3, 1)->nullable();
            $table->string('potential', 10)->nullable();                  // low, medium, high
            $table->string('recommendation', 15)->nullable();             // none, increment, promotion, pip
            $table->decimal('increment_percent', 5, 2)->nullable();
            $table->text('calibration_note')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->text('employee_comment')->nullable();
            $table->unsignedBigInteger('salary_revision_id')->nullable();
        });
        DB::statement('alter table employee_reviews alter column reviewer_id drop not null');   // no reporting manager yet

        Schema::create('appraisal_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appraisal_id')->constrained('employee_reviews')->cascadeOnDelete();
            $table->string('item_type', 12);                              // goal, competency
            $table->unsignedBigInteger('item_id');
            $table->string('rater_role', 10);                             // self, manager, skip, hod
            $table->decimal('rating', 3, 1);
            $table->text('comment')->nullable();
            $table->foreignId('rated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['appraisal_id', 'item_type', 'item_id', 'rater_role']);
        });

        Schema::create('feedback_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appraisal_id')->constrained('employee_reviews')->cascadeOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->cascadeOnDelete();
            $table->string('relationship', 15)->default('peer');         // peer, subordinate, manager, other
            $table->string('status', 15)->default('pending');            // pending, submitted, declined
            $table->decimal('rating', 3, 1)->nullable();
            $table->text('strengths')->nullable();
            $table->text('improvements')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $this->tenant($table);
            $table->unique(['appraisal_id', 'reviewer_id']);
        });

        Schema::create('continuous_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 15)->default('praise');                // praise, suggestion, concern
            $table->text('message');
            $table->string('visibility', 10)->default('private');         // private (recipient, their manager, HR), public
            $table->foreignId('competency_id')->nullable()->constrained('competencies')->nullOnDelete();
            $this->tenant($table);
        });

        Schema::create('one_on_ones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('manager_id')->constrained('users')->cascadeOnDelete();
            $table->date('meeting_date');
            $table->text('agenda')->nullable();
            $table->text('notes')->nullable();
            $table->text('action_items')->nullable();
            $table->date('next_date')->nullable();
            $table->string('status', 15)->default('scheduled');          // scheduled, completed, cancelled
            $this->tenant($table);
        });

        Schema::create('pip_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('appraisal_id')->nullable()->constrained('employee_reviews')->nullOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->text('objectives');
            $table->text('support')->nullable();
            $table->text('review_notes')->nullable();
            $table->string('status', 15)->default('active');             // active, extended, successful, unsuccessful, cancelled
            $table->text('outcome_note')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $this->tenant($table);
        });

        Schema::create('development_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('cycle_id')->nullable()->constrained('review_cycles')->nullOnDelete();
            $table->foreignId('competency_id')->nullable()->constrained('competencies')->nullOnDelete();
            $table->string('goal', 200);
            $table->text('actions')->nullable();
            $table->foreignId('training_program_id')->nullable()->constrained('training_programs')->nullOnDelete();
            $table->date('target_date')->nullable();
            $table->integer('progress')->default(0);
            $table->string('status', 15)->default('planned');            // planned, in_progress, completed, cancelled
            $this->tenant($table);
        });

        Schema::create('succession_plans', function (Blueprint $table) {
            $table->id();
            $table->string('role', 150);
            $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('incumbent_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('successor_id')->constrained('users')->cascadeOnDelete();
            $table->string('readiness', 15)->default('1_2_years');       // ready_now, 1_2_years, 3_plus_years
            $table->string('risk_of_loss', 10)->default('medium');       // low, medium, high
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('active');
            $this->tenant($table);
        });

        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        foreach (['succession_plans', 'development_plans', 'pip_plans', 'one_on_ones', 'continuous_feedback', 'feedback_requests', 'appraisal_ratings'] as $t) {
            Schema::dropIfExists($t);
        }
        DB::table('employee_reviews')->whereNull('reviewer_id')->delete();
        DB::statement('alter table employee_reviews alter column reviewer_id set not null');
        Schema::table('employee_reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('skip_id');
            $table->dropConstrainedForeignId('hod_id');
            $table->dropColumn(['company_id', 'stage', 'self_submitted_at', 'manager_submitted_at', 'skip_submitted_at', 'hod_submitted_at', 'self_comments',
                'skip_comments', 'hod_comments', 'goal_score', 'competency_score', 'feedback_score', 'overall_score', 'manager_rating', 'final_rating', 'potential',
                'recommendation', 'increment_percent', 'calibration_note', 'published_at', 'acknowledged_at', 'employee_comment', 'salary_revision_id']);
        });
        Schema::dropIfExists('competencies');
        Schema::dropIfExists('goal_checkins');
        DB::table('employee_goals')->whereNull('employee_id')->delete();
        DB::statement('alter table employee_goals alter column employee_id set not null');
        Schema::table('employee_goals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_goal_id');
            $table->dropConstrainedForeignId('library_id');
            $table->dropConstrainedForeignId('department_id');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['company_id', 'kind', 'kra', 'weight', 'metric', 'target_value', 'actual_value', 'unit', 'approval_status', 'approved_at', 'review_note']);
        });
        Schema::dropIfExists('goal_library');
        Schema::table('review_cycles', function (Blueprint $table) {
            $table->dropColumn(['company_id', 'cycle_type', 'phase', 'goal_setting_until', 'self_review_until', 'manager_review_until', 'calibration_until',
                'goals_weight', 'competency_weight', 'rating_scale', 'rating_labels', 'self_review', 'skip_level', 'hod_review', 'peer_feedback', 'distribution',
                'department_id', 'eligible_joined_before']);
        });
        Cache::forget('api_schema_v2');
    }
};
