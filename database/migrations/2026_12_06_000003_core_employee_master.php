<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Core Employee Master.
 *
 * employees (all nullable / defaulted, existing rows unaffected):
 *   official    worker_type, grade_id, business_unit_id, cost_center_id, work_email,
 *               probation_end_date, confirmation_date, confirmation_status, notice_period_days
 *   personal    marital_status, father_or_spouse_name, nationality, personal_email, alternate_phone,
 *               permanent_address, languages
 *   statutory   aadhaar_number (encrypted), aadhaar_hash (duplicate check), uan, pf_number,
 *               esic_ip_number, pf_applicable, esic_applicable
 *   medical     blood_group, disability, disability_details, medical_notes   (restricted)
 *   travel      passport_number, passport_expiry, visa_details, visa_expiry, work_authorization
 *   mobility    willing_to_relocate, preferred_locations
 * Repeatable profile sections (company_id + employee_id → users):
 *   employee_family, employee_education, employee_experience, employee_certifications,
 *   employee_skills, employee_emergency_contacts
 * employee_job_changes   effective-dated job changes (scheduled / applied / cancelled) = job history
 * numbering_series       employee code series by company, branch or department
 * Permissions: CRUD for the new tables + view-sensitive-employee-data, view-employee-medical,
 *              override-employee-code (granted like the matching employees permissions).
 */
return new class extends Migration
{
    public const SECTIONS = ['employee_family', 'employee_education', 'employee_experience', 'employee_certifications',
        'employee_skills', 'employee_emergency_contacts'];

    private const EMPLOYEE_COLUMNS = [
        'worker_type', 'grade_id', 'business_unit_id', 'cost_center_id', 'work_email', 'probation_end_date', 'confirmation_date',
        'confirmation_status', 'notice_period_days', 'marital_status', 'father_or_spouse_name', 'nationality', 'personal_email',
        'alternate_phone', 'permanent_address', 'languages', 'aadhaar_number', 'aadhaar_hash', 'uan', 'pf_number', 'esic_ip_number',
        'pf_applicable', 'esic_applicable', 'blood_group', 'disability', 'disability_details', 'medical_notes', 'passport_number',
        'passport_expiry', 'visa_details', 'visa_expiry', 'work_authorization', 'willing_to_relocate', 'preferred_locations',
    ];

    private function section(string $name, \Closure $columns): void
    {
        if (Schema::hasTable($name)) {
            return;
        }
        Schema::create($name, function (Blueprint $table) use ($columns) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $columns($table);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $add = fn (string $c) => ! Schema::hasColumn('employees', $c);
            if ($add('worker_type')) {
                $table->string('worker_type', 30)->nullable();
            }
            foreach (['grade_id' => 'grades', 'business_unit_id' => 'business_units', 'cost_center_id' => 'cost_centers'] as $c => $target) {
                if ($add($c)) {
                    $table->foreignId($c)->nullable()->constrained($target)->nullOnDelete();
                }
            }
            foreach (['work_email', 'personal_email'] as $c) {
                if ($add($c)) {
                    $table->string($c, 150)->nullable();
                }
            }
            foreach (['probation_end_date', 'confirmation_date', 'passport_expiry', 'visa_expiry'] as $c) {
                if ($add($c)) {
                    $table->date($c)->nullable();
                }
            }
            if ($add('confirmation_status')) {
                $table->string('confirmation_status', 20)->nullable();      // on_probation, extended, confirmed, not_applicable
            }
            if ($add('notice_period_days')) {
                $table->integer('notice_period_days')->nullable();
            }
            if ($add('marital_status')) {
                $table->string('marital_status', 20)->nullable();
            }
            if ($add('father_or_spouse_name')) {
                $table->string('father_or_spouse_name', 150)->nullable();
            }
            if ($add('nationality')) {
                $table->string('nationality', 60)->nullable();
            }
            if ($add('alternate_phone')) {
                $table->string('alternate_phone', 20)->nullable();
            }
            foreach (['permanent_address', 'languages', 'aadhaar_number', 'disability_details', 'medical_notes', 'visa_details', 'preferred_locations'] as $c) {
                if ($add($c)) {
                    $table->text($c)->nullable();
                }
            }
            if ($add('aadhaar_hash')) {
                $table->string('aadhaar_hash', 64)->nullable()->index();
            }
            foreach (['uan' => 12, 'pf_number' => 30, 'esic_ip_number' => 10, 'blood_group' => 5, 'passport_number' => 12, 'work_authorization' => 40] as $c => $len) {
                if ($add($c)) {
                    $table->string($c, $len)->nullable();
                }
            }
            foreach (['pf_applicable', 'esic_applicable'] as $c) {
                if ($add($c)) {
                    $table->boolean($c)->nullable();
                }
            }
            foreach (['disability', 'willing_to_relocate'] as $c) {
                if ($add($c)) {
                    $table->boolean($c)->default(false);
                }
            }
        });

        $this->section('employee_family', function (Blueprint $t) {
            $t->string('name', 150);
            $t->string('relationship', 30);
            $t->date('date_of_birth')->nullable();
            $t->string('gender', 10)->nullable();
            $t->string('occupation', 100)->nullable();
            $t->string('phone', 20)->nullable();
            $t->boolean('is_dependent')->default(false);
            $t->boolean('is_nominee')->default(false);
            $t->decimal('nominee_share', 5, 2)->nullable();
        });
        $this->section('employee_education', function (Blueprint $t) {
            $t->string('qualification', 150);
            $t->string('level', 30)->nullable();
            $t->string('institution', 200)->nullable();
            $t->string('board_university', 200)->nullable();
            $t->string('specialization', 150)->nullable();
            $t->integer('start_year')->nullable();
            $t->integer('end_year')->nullable();
            $t->string('score', 30)->nullable();
        });
        $this->section('employee_experience', function (Blueprint $t) {
            $t->string('company_name', 200);
            $t->string('designation', 150)->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->decimal('last_ctc', 14, 2)->nullable();
            $t->string('reason_for_leaving', 255)->nullable();
            $t->string('reference_contact', 150)->nullable();
        });
        $this->section('employee_certifications', function (Blueprint $t) {
            $t->string('name', 200);
            $t->string('issued_by', 150)->nullable();
            $t->date('issue_date')->nullable();
            $t->date('expiry_date')->nullable();
            $t->string('credential_id', 100)->nullable();
        });
        $this->section('employee_skills', function (Blueprint $t) {
            $t->string('skill', 100);
            $t->string('category', 30)->nullable();
            $t->integer('proficiency')->default(3);              // 1 beginner … 5 expert
            $t->decimal('years_experience', 4, 1)->nullable();
            $t->boolean('is_primary')->default(false);
        });
        $this->section('employee_emergency_contacts', function (Blueprint $t) {
            $t->string('name', 150);
            $t->string('relationship', 30)->nullable();
            $t->string('phone', 20);
            $t->string('alternate_phone', 20)->nullable();
            $t->text('address')->nullable();
            $t->boolean('is_primary')->default(false);
        });

        if (! Schema::hasTable('employee_job_changes')) {
            Schema::create('employee_job_changes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
                $table->date('effective_date');
                $table->text('changes');                           // JSON {field: new label}
                $table->text('previous')->nullable();              // JSON {field: old label} once applied
                $table->string('reason', 255)->nullable();
                $table->string('status', 20)->default('scheduled'); // scheduled, applied, cancelled, failed
                $table->string('error', 500)->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['status', 'effective_date']);
            });
        }

        if (! Schema::hasTable('numbering_series')) {
            Schema::create('numbering_series', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('name', 100);
                $table->string('scope', 20)->default('company');    // company, branch, department
                $table->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('departments')->cascadeOnDelete();
                $table->string('prefix', 20)->default('EMP');
                $table->string('suffix', 20)->nullable();
                $table->integer('padding')->default(4);
                $table->integer('next_number')->default(1);
                $table->string('status', 20)->default('active');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        \App\Api\EmployeePermissions::sync();
        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        \App\Api\EmployeePermissions::remove();
        foreach (array_merge(self::SECTIONS, ['employee_job_changes', 'numbering_series']) as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('employees', function (Blueprint $table) {
            foreach (['grade_id', 'business_unit_id', 'cost_center_id'] as $c) {
                if (Schema::hasColumn('employees', $c)) {
                    $table->dropConstrainedForeignId($c);
                }
            }
            $drop = array_values(array_filter(array_diff(self::EMPLOYEE_COLUMNS, ['grade_id', 'business_unit_id', 'cost_center_id']),
                fn ($c) => Schema::hasColumn('employees', $c)));
            if ($drop) {
                $table->dropColumn($drop);
            }
        });
        if (Schema::hasTable('custom_field_values')) {
            $modules = ['employeeFamily', 'employeeEducation', 'employeeExperience', 'employeeCertifications', 'employeeSkills', 'emergencyContacts', 'numberingSeries'];
            \Illuminate\Support\Facades\DB::table('custom_field_values')->whereIn('module', $modules)->delete();
            \Illuminate\Support\Facades\DB::table('form_fields')->whereIn('module', $modules)->delete();
        }
        Cache::forget('api_schema_v2');
    }
};
