<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organization Setup (company masters + organisation structure).
 *
 * New tenant tables (company_id + created_by, like every other master):
 *   legal_entities    legal entity / establishment with Indian statutory registrations
 *                     (CIN, PAN, TAN, GSTIN, EPFO, ESIC, PT, LWF)
 *   business_units, cost_centers, job_families, job_levels, grades, employment_types
 *   positions         position master: designation, department, branch, reports-to position, headcount
 *   employment_rules  probation, confirmation and notice-period rules by employment type / grade
 * Existing tables (additive, nullable):
 *   branches      + code, legal_entity_id          (old "Code" values stored in zip_code are copied to code)
 *   departments   + code, parent_id (sub-department), business_unit_id, head_id, cost_center_id;
 *                   branch_id becomes optional (company-wide departments)
 *   designations  + code, grade_id, job_level_id, job_family_id; department_id becomes optional
 *   employees     + position_id, reporting_manager_id, functional_manager_id (matrix / dotted line)
 * Permissions: view/manage/manage-any/manage-own/create/edit/delete for each new table; every role
 * that holds the matching *-branches permission receives the same action on the new masters.
 */
return new class extends Migration
{
    private const TABLES = [
        'legal_entities' => 'Legal Entities', 'business_units' => 'Business Units', 'cost_centers' => 'Cost Centres',
        'job_families' => 'Job Families', 'job_levels' => 'Job Levels', 'grades' => 'Grades',
        'employment_types' => 'Employment Types', 'positions' => 'Positions', 'employment_rules' => 'Probation & Notice Rules',
    ];

    private const ACTIONS = ['manage', 'manage-any', 'manage-own', 'view', 'create', 'edit', 'delete'];

    private function tenantColumns(Blueprint $table): void
    {
        $table->unsignedBigInteger('company_id')->nullable()->index();
        $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamps();
    }

    public function up(): void
    {
        if (! Schema::hasTable('legal_entities')) {
            Schema::create('legal_entities', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('code', 30)->nullable();
                $table->string('legal_name', 200)->nullable();
                $table->string('entity_type', 40)->nullable();      // Private Limited, LLP, …
                $table->string('cin', 21)->nullable();
                $table->string('pan', 10)->nullable();
                $table->string('tan', 10)->nullable();
                $table->string('gstin', 15)->nullable();
                $table->string('pf_code', 15)->nullable();
                $table->string('esic_code', 17)->nullable();
                $table->string('pt_number', 30)->nullable();
                $table->string('lwf_number', 30)->nullable();
                $table->date('incorporation_date')->nullable();
                $table->text('address')->nullable();
                $table->string('city', 100)->nullable();
                $table->string('state', 60)->nullable();
                $table->string('pincode', 6)->nullable();
                $table->string('status', 20)->default('active');
                $this->tenantColumns($table);
            });
        }

        foreach (['business_units', 'cost_centers', 'job_families'] as $name) {
            if (! Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $table) use ($name) {
                    $table->id();
                    $table->string('name', 150);
                    $table->string('code', 30)->nullable();
                    $table->text('description')->nullable();
                    if ($name === 'business_units') {
                        $table->foreignId('head_id')->nullable()->constrained('users')->nullOnDelete();
                    }
                    $table->string('status', 20)->default('active');
                    $this->tenantColumns($table);
                });
            }
        }

        if (! Schema::hasTable('job_levels')) {
            Schema::create('job_levels', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('code', 30)->nullable();
                $table->integer('rank')->default(1);                   // 1 = most senior
                $table->text('description')->nullable();
                $table->string('status', 20)->default('active');
                $this->tenantColumns($table);
            });
        }

        if (! Schema::hasTable('grades')) {
            Schema::create('grades', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('code', 30)->nullable();
                $table->integer('rank')->default(1);
                $table->decimal('min_ctc', 14, 2)->nullable();        // annual CTC band in INR
                $table->decimal('max_ctc', 14, 2)->nullable();
                $table->text('description')->nullable();
                $table->string('status', 20)->default('active');
                $this->tenantColumns($table);
            });
        }

        if (! Schema::hasTable('employment_types')) {
            Schema::create('employment_types', function (Blueprint $table) {
                $table->id();
                $table->string('name', 100);
                $table->string('code', 30)->nullable();
                $table->string('category', 30)->default('permanent');  // permanent, contract, intern, consultant, …
                $table->boolean('pf_applicable')->default(true);
                $table->boolean('esic_applicable')->default(true);
                $table->text('description')->nullable();
                $table->string('status', 20)->default('active');
                $this->tenantColumns($table);
            });
        }

        Schema::table('branches', function (Blueprint $table) {
            if (! Schema::hasColumn('branches', 'code')) {
                $table->string('code', 30)->nullable();
            }
            if (! Schema::hasColumn('branches', 'legal_entity_id')) {
                $table->foreignId('legal_entity_id')->nullable()->constrained('legal_entities')->nullOnDelete();
            }
        });
        // the SPA used to store its "Code" field in zip_code: move it to the real code column
        // (real 6-digit PIN codes stay where they are)
        DB::table('branches')->whereNull('code')->whereNotNull('zip_code')->whereRaw("zip_code !~ '^[1-9][0-9]{5}$'")
            ->update(['code' => DB::raw('left(zip_code, 30)'), 'zip_code' => null]);

        Schema::table('departments', function (Blueprint $table) {
            if (! Schema::hasColumn('departments', 'code')) {
                $table->string('code', 30)->nullable();
            }
            if (! Schema::hasColumn('departments', 'parent_id')) {
                $table->foreignId('parent_id')->nullable()->constrained('departments')->nullOnDelete();
            }
            if (! Schema::hasColumn('departments', 'business_unit_id')) {
                $table->foreignId('business_unit_id')->nullable()->constrained('business_units')->nullOnDelete();
            }
            if (! Schema::hasColumn('departments', 'head_id')) {
                $table->foreignId('head_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('departments', 'cost_center_id')) {
                $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->nullOnDelete();
            }
        });
        DB::statement('ALTER TABLE departments ALTER COLUMN branch_id DROP NOT NULL');

        Schema::table('designations', function (Blueprint $table) {
            if (! Schema::hasColumn('designations', 'code')) {
                $table->string('code', 30)->nullable();
            }
            foreach (['grade_id' => 'grades', 'job_level_id' => 'job_levels', 'job_family_id' => 'job_families'] as $column => $target) {
                if (! Schema::hasColumn('designations', $column)) {
                    $table->foreignId($column)->nullable()->constrained($target)->nullOnDelete();
                }
            }
        });
        DB::statement('ALTER TABLE designations ALTER COLUMN department_id DROP NOT NULL');

        if (! Schema::hasTable('positions')) {
            Schema::create('positions', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('code', 30)->nullable();
                $table->foreignId('designation_id')->nullable()->constrained('designations')->nullOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('grade_id')->nullable()->constrained('grades')->nullOnDelete();
                $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->nullOnDelete();
                $table->foreignId('reports_to_id')->nullable()->constrained('positions')->nullOnDelete();
                $table->integer('headcount')->default(1);
                $table->text('description')->nullable();
                $table->string('status', 20)->default('active');       // active, frozen, inactive
                $this->tenantColumns($table);
            });
        }

        if (! Schema::hasTable('employment_rules')) {
            Schema::create('employment_rules', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->foreignId('employment_type_id')->nullable()->constrained('employment_types')->nullOnDelete();
                $table->foreignId('grade_id')->nullable()->constrained('grades')->nullOnDelete();
                $table->integer('probation_days')->default(180);
                $table->integer('max_extension_days')->default(90);
                $table->integer('notice_days_probation')->default(15);
                $table->integer('notice_days_confirmed')->default(30);
                $table->boolean('confirmation_review')->default(true);
                $table->boolean('notice_buyout')->default(true);
                $table->integer('priority')->default(10);              // lower = applied first
                $table->text('description')->nullable();
                $table->string('status', 20)->default('active');
                $this->tenantColumns($table);
            });
        }

        Schema::table('employees', function (Blueprint $table) {
            if (! Schema::hasColumn('employees', 'position_id')) {
                $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            }
            if (! Schema::hasColumn('employees', 'reporting_manager_id')) {
                $table->foreignId('reporting_manager_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('employees', 'functional_manager_id')) {
                $table->foreignId('functional_manager_id')->nullable()->constrained('users')->nullOnDelete();
            }
        });

        $this->addPermissions();
        Cache::forget('api_schema_v2');
    }

    private function addPermissions(): void
    {
        \App\Api\OrgPermissions::sync();
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')->whereIn('module', array_keys(self::TABLES))->pluck('id');
            DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }

        Schema::table('employees', function (Blueprint $table) {
            foreach (['position_id', 'reporting_manager_id', 'functional_manager_id'] as $column) {
                if (Schema::hasColumn('employees', $column)) {
                    $table->dropConstrainedForeignId($column);
                }
            }
        });
        Schema::table('designations', function (Blueprint $table) {
            foreach (['grade_id', 'job_level_id', 'job_family_id'] as $column) {
                if (Schema::hasColumn('designations', $column)) {
                    $table->dropConstrainedForeignId($column);
                }
            }
            if (Schema::hasColumn('designations', 'code')) {
                $table->dropColumn('code');
            }
        });
        Schema::table('departments', function (Blueprint $table) {
            foreach (['parent_id', 'business_unit_id', 'head_id', 'cost_center_id'] as $column) {
                if (Schema::hasColumn('departments', $column)) {
                    $table->dropConstrainedForeignId($column);
                }
            }
            if (Schema::hasColumn('departments', 'code')) {
                $table->dropColumn('code');
            }
        });
        // optional parents stay optional: rows created without one would break a NOT NULL rollback
        if (Schema::hasColumn('branches', 'code')) {
            DB::table('branches')->whereNull('zip_code')->whereNotNull('code')->update(['zip_code' => DB::raw('code')]);
        }
        Schema::table('branches', function (Blueprint $table) {
            if (Schema::hasColumn('branches', 'legal_entity_id')) {
                $table->dropConstrainedForeignId('legal_entity_id');
            }
            if (Schema::hasColumn('branches', 'code')) {
                $table->dropColumn('code');
            }
        });

        foreach (['employment_rules', 'positions', 'employment_types', 'grades', 'job_levels', 'job_families', 'cost_centers', 'business_units', 'legal_entities'] as $table) {
            Schema::dropIfExists($table);
        }
        // custom field values of the removed masters
        if (Schema::hasTable('custom_field_values')) {
            $modules = ['legalEntities', 'businessUnits', 'costCentres', 'jobFamilies', 'jobLevels', 'grades', 'employmentTypes', 'positions', 'employmentRules'];
            DB::table('custom_field_values')->whereIn('module', $modules)->delete();
            DB::table('form_fields')->whereIn('module', $modules)->delete();
        }
        Cache::forget('api_schema_v2');
    }
};
