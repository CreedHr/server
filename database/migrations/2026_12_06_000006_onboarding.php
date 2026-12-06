<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment → Onboarding.
 *
 * onboarding_checklists  (templates) + department_id, branch_id, designation_id, employment_type, company_id
 * checklist_items        (template tasks) + task_type, document_type_id, sort_order
 * onboarding_cases       one joiner: details, pre-boarding portal token (encrypted + hash), offer e-sign,
 *                        portal form data, HR review (send back / approve), conversion to employee
 * onboarding_tasks       the joiner's tasks: documents, forms, acknowledgements, BGV, IT assets, induction…
 * job_requisitions       + position_id (Organization Setup positions: vacancy check)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_checklists', function (Blueprint $table) {
            foreach (['department_id' => 'departments', 'branch_id' => 'branches', 'designation_id' => 'designations'] as $c => $target) {
                if (! Schema::hasColumn('onboarding_checklists', $c)) {
                    $table->foreignId($c)->nullable()->constrained($target)->nullOnDelete();
                }
            }
            if (! Schema::hasColumn('onboarding_checklists', 'employment_type')) {
                $table->string('employment_type', 100)->nullable();
            }
        });
        Schema::table('checklist_items', function (Blueprint $table) {
            if (! Schema::hasColumn('checklist_items', 'task_type')) {
                $table->string('task_type', 20)->default('task');
            }
            if (! Schema::hasColumn('checklist_items', 'document_type_id')) {
                $table->foreignId('document_type_id')->nullable()->constrained('document_types')->nullOnDelete();
            }
            if (! Schema::hasColumn('checklist_items', 'sort_order')) {
                $table->integer('sort_order')->default(0);
            }
        });
        Schema::table('job_requisitions', function (Blueprint $table) {
            if (! Schema::hasColumn('job_requisitions', 'position_id')) {
                $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            }
        });

        if (! Schema::hasTable('onboarding_cases')) {
            Schema::create('onboarding_cases', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('candidate_id')->nullable()->constrained('candidates')->nullOnDelete();
                $table->foreignId('offer_id')->nullable()->constrained('offers')->nullOnDelete();
                $table->string('first_name', 100);
                $table->string('last_name', 100)->nullable();
                $table->string('email', 150);
                $table->string('phone', 20)->nullable();
                $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
                $table->foreignId('designation_id')->nullable()->constrained('designations')->nullOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
                $table->string('employment_type', 100)->nullable();
                $table->foreignId('reporting_manager_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('buddy_id')->nullable()->constrained('users')->nullOnDelete();
                $table->date('joining_date');
                $table->decimal('annual_ctc', 14, 2)->nullable();
                $table->foreignId('checklist_id')->nullable()->constrained('onboarding_checklists')->nullOnDelete();
                // invited → in_progress → submitted → (sent_back → submitted)* → approved → converted | cancelled
                $table->string('status', 20)->default('draft');
                $table->text('portal_token')->nullable();          // encrypted, so reminders can resend the same link
                $table->string('portal_token_hash', 64)->nullable()->unique();
                $table->timestamp('portal_expires_at')->nullable();
                $table->timestamp('invited_at')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('sent_back_at')->nullable();
                $table->text('sent_back_note')->nullable();
                $table->timestamp('offer_accepted_at')->nullable();
                $table->string('offer_ack_name', 150)->nullable();
                $table->string('offer_ack_ip', 45)->nullable();
                $table->timestamp('offer_declined_at')->nullable();
                $table->string('decline_reason', 255)->nullable();
                $table->longText('data')->nullable();               // portal form data (JSON, sensitive parts encrypted)
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('employee_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('converted_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('onboarding_tasks')) {
            Schema::create('onboarding_tasks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('case_id')->constrained('onboarding_cases')->cascadeOnDelete();
                $table->foreignId('item_id')->nullable()->constrained('checklist_items')->nullOnDelete();
                $table->string('title', 200);
                $table->text('description')->nullable();
                // offer, form, document, acknowledgement, bgv, asset, induction, task
                $table->string('task_type', 20)->default('task');
                $table->foreignId('document_type_id')->nullable()->constrained('document_types')->nullOnDelete();
                $table->string('owner_role', 20)->default('candidate'); // candidate, hr, it, manager, buddy
                $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
                $table->date('due_date')->nullable();
                $table->boolean('is_required')->default(true);
                // pending → submitted (candidate) → verified | rejected ; done / waived for internal tasks
                $table->string('status', 20)->default('pending');
                $table->text('note')->nullable();                  // rejection reason / HR note / BGV result
                $table->string('file_path', 255)->nullable();
                $table->string('file_name', 255)->nullable();
                $table->string('mime_type', 120)->nullable();
                $table->unsignedBigInteger('file_size')->nullable();
                $table->string('disk', 20)->nullable();
                $table->string('checksum', 64)->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('verified_at')->nullable();
                $table->integer('sort_order')->default(0);
                $table->timestamps();
                $table->index(['case_id', 'sort_order']);
            });
        }

        Cache::forget('api_schema_v2');
        \App\Api\SchemaCache::flush();
    }

    public function down(): void
    {
        Schema::dropIfExists('onboarding_tasks');
        Schema::dropIfExists('onboarding_cases');
        Schema::table('job_requisitions', function (Blueprint $table) {
            if (Schema::hasColumn('job_requisitions', 'position_id')) {
                $table->dropConstrainedForeignId('position_id');
            }
        });
        Schema::table('checklist_items', function (Blueprint $table) {
            if (Schema::hasColumn('checklist_items', 'document_type_id')) {
                $table->dropConstrainedForeignId('document_type_id');
            }
            foreach (['task_type', 'sort_order'] as $c) {
                if (Schema::hasColumn('checklist_items', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        Schema::table('onboarding_checklists', function (Blueprint $table) {
            foreach (['department_id', 'branch_id', 'designation_id'] as $c) {
                if (Schema::hasColumn('onboarding_checklists', $c)) {
                    $table->dropConstrainedForeignId($c);
                }
            }
            if (Schema::hasColumn('onboarding_checklists', 'employment_type')) {
                $table->dropColumn('employment_type');
            }
        });
        if (Schema::hasTable('custom_field_values')) {
            DB::table('custom_field_values')->whereIn('module', ['onboarding', 'onboardingTasks'])->delete();
            DB::table('form_fields')->whereIn('module', ['onboarding', 'onboardingTasks'])->delete();
        }
        Cache::forget('api_schema_v2');
    }
};
