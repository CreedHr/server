<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll & Compliance (India).
 *
 *   salary_components    + code, formula, PF / ESIC / PT applicability, part of CTC, proration, order
 *   salary_structures    templates: ordered components + whether employer PF / ESIC sit inside CTC
 *   salary_revisions     effective-dated CTC per employee with the computed breakdown (versioned history)
 *   payroll_runs         + run type, period, maker-checker / lock / release / reopen / rollback fields
 *   payroll_entries      + paid / LOP days, component lines, PF, ESIC, PT, LWF, TDS, loans, arrears, variance
 *   payroll_adjustments  one-time inputs: bonus, incentive, arrears, overtime, reimbursement, deductions
 *   employee_loans       loans / salary advances with EMI recovery (loan_repayments)
 *   payroll_arrears      retro differences already paid (never paid twice)
 *   tax_declarations     regime + investment declaration / proof review per financial year
 *   statutory_rules      company-editable PF, ESIC, PT, LWF, income-tax and payroll settings
 *   compliance_items     compliance calendar: challans and returns with due dates and status
 *   payroll_run_events   audit trail of each run
 */
return new class extends Migration
{
    private const OLD_STATUSES = "'draft','processing','completed','cancelled'";

    private const NEW_STATUSES = "'draft','processing','processed','submitted','approved','locked','released','completed','cancelled'";

    private function tenant(Blueprint $table): void
    {
        $table->unsignedBigInteger('company_id')->nullable()->index();
        $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamps();
    }

    public function up(): void
    {
        Schema::table('salary_components', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('code', 30)->nullable();
            $table->text('formula')->nullable();
            $table->boolean('pf_applicable')->default(false);
            $table->boolean('esi_applicable')->default(true);
            $table->boolean('pt_applicable')->default(true);
            $table->boolean('part_of_ctc')->default(true);
            $table->boolean('prorate')->default(true);
            $table->string('component_group', 20)->default('regular');   // regular | reimbursement
            $table->integer('sequence')->default(100);
        });

        Schema::create('salary_structures', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 30)->nullable();
            $table->text('description')->nullable();
            $table->json('components')->nullable();                      // ordered salary_component ids
            $table->boolean('employer_pf_in_ctc')->default(true);
            $table->boolean('employer_esi_in_ctc')->default(true);
            $table->integer('version')->default(1);
            $table->string('status', 20)->default('active');
            $this->tenant($table);
        });

        Schema::create('salary_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('structure_id')->nullable()->constrained('salary_structures')->nullOnDelete();
            $table->integer('structure_version')->nullable();
            $table->decimal('annual_ctc', 14, 2);
            $table->decimal('monthly_gross', 12, 2)->default(0);
            $table->decimal('previous_ctc', 14, 2)->nullable();
            $table->json('breakdown')->nullable();                       // computed monthly component lines
            $table->date('effective_from');
            $table->string('reason', 20)->default('annual');             // joining, annual, promotion, correction, other
            $table->text('note')->nullable();
            $table->string('status', 20)->default('pending');            // pending, approved, rejected
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $this->tenant($table);
            $table->index(['employee_id', 'effective_from']);
        });

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('run_type', 20)->default('regular');          // regular, off_cycle, fnf
            $table->string('period', 7)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('rollback_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('rollback_reason')->nullable();
            $table->json('exceptions')->nullable();
            $table->json('totals')->nullable();
        });
        DB::statement('alter table payroll_runs drop constraint if exists payroll_runs_status_check');
        DB::statement('alter table payroll_runs add constraint payroll_runs_status_check check (status in (' . self::NEW_STATUSES . '))');

        Schema::table('payroll_entries', function (Blueprint $table) {
            $table->smallInteger('engine')->default(1);                  // 1 = legacy, 2 = statutory engine
            $table->foreignId('revision_id')->nullable()->constrained('salary_revisions')->nullOnDelete();
            $table->decimal('period_days', 5, 2)->default(0);
            $table->decimal('paid_days', 5, 2)->default(0);
            $table->decimal('lop_days', 5, 2)->default(0);
            $table->decimal('not_employed_days', 5, 2)->default(0);
            $table->json('lines')->nullable();                           // [{code,name,kind,full,amount,taxable,pf,esi,pt}]
            $table->decimal('arrears', 12, 2)->default(0);
            $table->decimal('adjustments', 12, 2)->default(0);
            $table->decimal('pf_wage', 12, 2)->default(0);
            $table->decimal('pf_employee', 12, 2)->default(0);
            $table->decimal('pf_employer_epf', 12, 2)->default(0);
            $table->decimal('pf_employer_eps', 12, 2)->default(0);
            $table->decimal('pf_edli', 12, 2)->default(0);
            $table->decimal('pf_admin', 12, 2)->default(0);
            $table->decimal('esi_wage', 12, 2)->default(0);
            $table->decimal('esic_employee', 12, 2)->default(0);
            $table->decimal('esic_employer', 12, 2)->default(0);
            $table->decimal('pt', 12, 2)->default(0);
            $table->decimal('lwf_employee', 12, 2)->default(0);
            $table->decimal('lwf_employer', 12, 2)->default(0);
            $table->decimal('tds', 12, 2)->default(0);
            $table->decimal('loan_recovery', 12, 2)->default(0);
            $table->decimal('other_deductions', 12, 2)->default(0);
            $table->decimal('employer_cost', 12, 2)->default(0);
            $table->decimal('taxable_income', 12, 2)->default(0);
            $table->json('tax')->nullable();                              // projection used for TDS
            $table->string('state', 60)->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('cost_center_id')->nullable();
            $table->decimal('variance_pct', 9, 2)->nullable();
            $table->json('exceptions')->nullable();
        });

        Schema::create('payroll_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->string('period', 7);
            $table->string('kind', 20);                                  // bonus, incentive, arrear, overtime, reimbursement, other_earning, deduction, recovery
            $table->decimal('amount', 12, 2);
            $table->boolean('taxable')->default(true);
            $table->boolean('pf_applicable')->default(false);
            $table->text('note')->nullable();
            $table->string('status', 20)->default('pending');            // pending, approved, rejected, paid
            $table->foreignId('payroll_run_id')->nullable()->constrained('payroll_runs')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $this->tenant($table);
            $table->index(['employee_id', 'period']);
        });

        Schema::create('employee_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 10)->default('loan');                 // loan, advance
            $table->decimal('principal', 12, 2);
            $table->decimal('emi', 12, 2);
            $table->decimal('interest_rate', 5, 2)->default(0);
            $table->string('start_period', 7);
            $table->decimal('balance', 12, 2);
            $table->string('status', 20)->default('pending');            // pending, active, closed, rejected
            $table->text('note')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $this->tenant($table);
        });

        Schema::create('loan_repayments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained('employee_loans')->cascadeOnDelete();
            $table->foreignId('payroll_run_id')->nullable()->constrained('payroll_runs')->cascadeOnDelete();
            $table->string('period', 7);
            $table->decimal('amount', 12, 2);
            $table->timestamp('created_at')->nullable();
            $table->unique(['loan_id', 'payroll_run_id']);
        });

        Schema::create('payroll_arrears', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('source_entry_id')->constrained('payroll_entries')->cascadeOnDelete();
            $table->foreignId('revision_id')->constrained('salary_revisions')->cascadeOnDelete();
            $table->foreignId('paid_entry_id')->constrained('payroll_entries')->cascadeOnDelete();
            $table->string('period', 7);                                 // month the difference belongs to
            $table->decimal('amount', 12, 2);
            $table->decimal('pf_amount', 12, 2)->default(0);
            $table->timestamp('created_at')->nullable();
            $table->unique(['source_entry_id', 'revision_id']);
        });

        Schema::create('tax_declarations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->string('fy', 7);                                     // 2026-27
            $table->string('regime', 3)->default('new');
            $table->json('items')->nullable();                           // section => declared amount
            $table->json('approved_items')->nullable();                  // section => verified amount
            $table->decimal('rent_monthly', 12, 2)->default(0);
            $table->boolean('metro')->default(false);
            $table->string('landlord_pan', 10)->nullable();
            $table->decimal('prev_employer_income', 12, 2)->default(0);
            $table->decimal('prev_employer_tds', 12, 2)->default(0);
            $table->string('status', 20)->default('draft');              // draft, submitted, approved, rejected
            $table->string('proof_status', 20)->default('not_submitted'); // not_submitted, submitted, verified, rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $this->tenant($table);
            $table->unique(['employee_id', 'fy']);
        });

        Schema::create('statutory_rules', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);                                  // payroll, pf, esic, pt, lwf, tax_new, tax_old
            $table->string('state', 60)->nullable();
            $table->string('label', 120);
            $table->json('config');
            $table->date('effective_from')->nullable();
            $table->string('status', 20)->default('active');
            $this->tenant($table);
        });
        DB::statement("create unique index statutory_rules_company_kind_state on statutory_rules (company_id, kind, coalesce(state, ''))");

        Schema::create('compliance_items', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);                                  // pf, esic, pt, lwf, tds, tds_return, form16, other
            $table->string('state', 60)->nullable();
            $table->string('period', 10);                                // YYYY-MM, or 2026-27-Q3 / 2026-27
            $table->string('title', 150);
            $table->date('due_date');
            $table->decimal('amount', 14, 2)->nullable();
            $table->string('status', 20)->default('pending');            // pending, filed, paid, not_applicable
            $table->string('challan_number', 60)->nullable();
            $table->date('paid_on')->nullable();
            $table->foreignId('payroll_run_id')->nullable()->constrained('payroll_runs')->nullOnDelete();
            $table->text('note')->nullable();
            $table->foreignId('filed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('alerted_at')->nullable();
            $this->tenant($table);
        });
        DB::statement("create unique index compliance_items_company_kind_period on compliance_items (company_id, kind, period, coalesce(state, ''))");

        Schema::create('payroll_run_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->string('event', 30);
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });

        if (Schema::hasTable('separation_cases')) {
            Schema::table('separation_cases', function (Blueprint $table) {
                $table->foreignId('fnf_run_id')->nullable()->constrained('payroll_runs')->nullOnDelete();
            });
        }

        \App\Api\PayrollPermissions::sync();
        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        if (Schema::hasColumn('separation_cases', 'fnf_run_id')) {
            Schema::table('separation_cases', fn (Blueprint $table) => $table->dropConstrainedForeignId('fnf_run_id'));
        }
        foreach (['payroll_run_events', 'compliance_items', 'statutory_rules', 'tax_declarations', 'payroll_arrears', 'loan_repayments',
            'employee_loans', 'payroll_adjustments'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('payroll_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('revision_id');
            $table->dropColumn(['engine', 'period_days', 'paid_days', 'lop_days', 'not_employed_days', 'lines', 'arrears', 'adjustments', 'pf_wage',
                'pf_employee', 'pf_employer_epf', 'pf_employer_eps', 'pf_edli', 'pf_admin', 'esi_wage', 'esic_employee', 'esic_employer', 'pt',
                'lwf_employee', 'lwf_employer', 'tds', 'loan_recovery', 'other_deductions', 'employer_cost', 'taxable_income', 'tax', 'state',
                'branch_id', 'department_id', 'cost_center_id', 'variance_pct', 'exceptions']);
        });
        DB::statement('alter table payroll_runs drop constraint if exists payroll_runs_status_check');
        DB::table('payroll_runs')->whereIn('status', ['processed', 'submitted', 'approved'])->update(['status' => 'draft']);
        DB::table('payroll_runs')->whereIn('status', ['locked', 'released'])->update(['status' => 'completed']);
        DB::statement('alter table payroll_runs add constraint payroll_runs_status_check check (status in (' . self::OLD_STATUSES . '))');
        Schema::table('payroll_runs', function (Blueprint $table) {
            foreach (['processed_by', 'submitted_by', 'approved_by', 'locked_by', 'rollback_requested_by'] as $fk) {
                $table->dropConstrainedForeignId($fk);
            }
            $table->dropColumn(['company_id', 'run_type', 'period', 'processed_at', 'submitted_at', 'approved_at', 'locked_at', 'released_at',
                'rollback_reason', 'exceptions', 'totals']);
        });
        Schema::dropIfExists('salary_revisions');
        Schema::dropIfExists('salary_structures');
        Schema::table('salary_components', function (Blueprint $table) {
            $table->dropColumn(['company_id', 'code', 'formula', 'pf_applicable', 'esi_applicable', 'pt_applicable', 'part_of_ctc', 'prorate',
                'component_group', 'sequence']);
        });
        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')->whereIn('name', array_keys(\App\Api\PayrollPermissions::SPECIAL))->pluck('id');
            DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
            Cache::forget('spatie.permission.cache');
        }
        Cache::forget('api_schema_v2');
    }
};
