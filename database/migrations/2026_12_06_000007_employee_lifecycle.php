<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Employee Lifecycle & Separation.
 *
 * confirmation_reviews  probation confirmation: reporting manager, head of department and HR feedback,
 *                       then HR decides (confirm / extend / not confirmed)
 * separation_cases      one exit: type, notice, last working day, reason, retention, exit interview,
 *                       full & final settlement, completion (login disabled, letters, alumni)
 * separation_tasks      clearance: manager hand-over, IT, admin, finance, HR and every assigned asset
 * resignations          + separation_case_id, withdrawn_at, early_release_requested
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('confirmation_reviews')) {
            Schema::create('confirmation_reviews', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
                $table->date('due_date');
                $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
                $table->integer('manager_rating')->nullable();
                $table->string('manager_recommendation', 20)->nullable();   // confirm, extend, not_confirmed
                $table->text('manager_comments')->nullable();
                $table->timestamp('manager_at')->nullable();
                $table->foreignId('hod_id')->nullable()->constrained('users')->nullOnDelete();
                $table->integer('hod_rating')->nullable();
                $table->string('hod_recommendation', 20)->nullable();
                $table->text('hod_comments')->nullable();
                $table->timestamp('hod_at')->nullable();
                $table->text('hr_comments')->nullable();
                $table->string('decision', 20)->nullable();
                $table->integer('extension_days')->nullable();
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->string('status', 20)->default('open');               // open, decided
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('separation_cases')) {
            Schema::create('separation_cases', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
                // resignation, termination, retirement, end_of_contract, absconding, death
                $table->string('separation_type', 20);
                $table->foreignId('resignation_id')->nullable()->constrained('resignations')->nullOnDelete();
                $table->foreignId('termination_id')->nullable()->constrained('terminations')->nullOnDelete();
                $table->date('notice_date');
                $table->integer('notice_days')->default(0);
                $table->date('last_working_day');
                $table->integer('buyout_days')->default(0);                  // notice days the company waives or the employee pays
                $table->string('reason_category', 40)->nullable();
                $table->text('reason')->nullable();
                $table->boolean('regretted')->default(false);
                $table->string('retention_status', 20)->default('none');     // none, attempted, retained, failed
                $table->text('retention_note')->nullable();
                $table->text('exit_interview')->nullable();                  // JSON answers
                $table->timestamp('exit_interview_at')->nullable();
                $table->text('fnf')->nullable();                             // JSON components
                $table->decimal('fnf_total', 14, 2)->nullable();
                $table->string('fnf_status', 20)->default('pending');        // pending, draft, approved, paid
                $table->foreignId('fnf_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('fnf_approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('fnf_approved_at')->nullable();
                $table->boolean('eligible_for_rehire')->default(true);
                // notice → clearance … completed | withdrawn | retained
                $table->string('status', 20)->default('notice');
                $table->timestamp('completed_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('separation_tasks')) {
            Schema::create('separation_tasks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('case_id')->constrained('separation_cases')->cascadeOnDelete();
                $table->string('department', 20);                             // manager, it, admin, finance, hr, assets
                $table->string('title', 200);
                $table->foreignId('asset_assignment_id')->nullable()->constrained('asset_assignments')->nullOnDelete();
                $table->decimal('recovery_amount', 14, 2)->nullable();        // amount to recover in F&F
                $table->string('status', 20)->default('pending');            // pending, cleared, waived
                $table->text('note')->nullable();
                $table->foreignId('cleared_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cleared_at')->nullable();
                $table->integer('sort_order')->default(0);
                $table->timestamps();
            });
        }

        Schema::table('resignations', function (Blueprint $table) {
            if (! Schema::hasColumn('resignations', 'separation_case_id')) {
                $table->unsignedBigInteger('separation_case_id')->nullable()->index();
            }
            if (! Schema::hasColumn('resignations', 'withdrawn_at')) {
                $table->timestamp('withdrawn_at')->nullable();
            }
            if (! Schema::hasColumn('resignations', 'early_release_requested')) {
                $table->boolean('early_release_requested')->default(false);
            }
        });

        Cache::forget('api_schema_v2');
        \App\Api\SchemaCache::flush();
    }

    public function down(): void
    {
        Schema::table('resignations', function (Blueprint $table) {
            foreach (['separation_case_id', 'withdrawn_at', 'early_release_requested'] as $c) {
                if (Schema::hasColumn('resignations', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        Schema::dropIfExists('separation_tasks');
        Schema::dropIfExists('separation_cases');
        Schema::dropIfExists('confirmation_reviews');
        if (Schema::hasTable('custom_field_values')) {
            DB::table('custom_field_values')->whereIn('module', ['confirmationReviews', 'separations', 'separationTasks'])->delete();
            DB::table('form_fields')->whereIn('module', ['confirmationReviews', 'separations', 'separationTasks'])->delete();
        }
        Cache::forget('api_schema_v2');
    }
};
