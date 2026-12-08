<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Travel & Expenses.
 *
 *   expense_categories  limits (per line / per day, month or year), receipt rules, mileage and per-diem rates, GL code, taxability
 *   travel_policies     by grade / department / travel type: approval chain, notice, max days, advance %, hotel and per-diem limits, modes
 *   travel_budgets      yearly budget per department or cost centre (warn or block)
 *   trips               + domestic / international, mode, estimate, policy, approval chain and history, advance, booking, settlement
 *   expense_claims      claim header: approval chain (manager → finance verification), partial approval, advance adjustment, reimbursement
 *   trip_expenses       + claim, category, quantity × rate (mileage / per diem), currency and exchange rate, approved amount,
 *                         receipt metadata and hash (duplicate detection), policy flags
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
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 30)->nullable();
            $table->string('kind', 20)->default('expense');               // expense, mileage, per_diem
            $table->decimal('limit_amount', 12, 2)->nullable();          // per line
            $table->decimal('period_limit', 12, 2)->nullable();
            $table->string('limit_period', 10)->default('none');         // none, day, month, year
            $table->string('limit_action', 10)->default('flag');         // flag, block
            $table->boolean('requires_receipt')->default(true);
            $table->decimal('receipt_above', 12, 2)->default(0);
            $table->decimal('rate', 12, 2)->nullable();                  // ₹ per km / per day (domestic)
            $table->decimal('rate_international', 12, 2)->nullable();    // per diem abroad
            $table->boolean('taxable')->default(false);
            $table->string('gl_code', 30)->nullable();
            $table->string('status', 20)->default('active');
            $this->tenant($table);
        });

        Schema::create('travel_policies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->foreignId('grade_id')->nullable()->constrained('grades')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('travel_type', 15)->default('any');           // any, domestic, international
            $table->string('approval_chain', 100)->default('manager');   // manager, hod, finance (comma separated)
            $table->decimal('escalate_above', 12, 2)->nullable();        // estimate above this adds finance approval
            $table->integer('min_notice_days')->default(0);
            $table->integer('max_days')->nullable();
            $table->decimal('max_advance_percent', 5, 2)->default(50);
            $table->decimal('hotel_limit', 12, 2)->nullable();           // per night
            $table->decimal('per_diem_domestic', 12, 2)->nullable();
            $table->decimal('per_diem_international', 12, 2)->nullable();
            $table->string('allowed_modes', 255)->nullable();
            $table->string('status', 20)->default('active');
            $this->tenant($table);
        });

        Schema::create('travel_budgets', function (Blueprint $table) {
            $table->id();
            $table->string('fy', 7);
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->boolean('enforce')->default(false);                  // true = block requests over budget
            $table->text('note')->nullable();
            $table->string('status', 20)->default('active');
            $this->tenant($table);
        });

        Schema::table('trips', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('trip_type', 15)->default('domestic');
            $table->string('from_city', 120)->nullable();
            $table->string('travel_mode', 60)->nullable();
            $table->decimal('estimated_cost', 12, 2)->nullable();
            $table->foreignId('policy_id')->nullable()->constrained('travel_policies')->nullOnDelete();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('cost_center_id')->nullable();
            $table->json('approval_chain')->nullable();
            $table->integer('approval_level')->default(0);
            $table->json('approvals')->nullable();
            $table->json('policy_flags')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('advance_mode', 10)->nullable();             // payroll, bank
            $table->timestamp('advance_paid_at')->nullable();
            $table->string('advance_reference', 60)->nullable();
            $table->string('booking_reference', 60)->nullable();
            $table->text('booking_details')->nullable();
            $table->decimal('booking_cost', 12, 2)->nullable();
            $table->foreignId('booked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('booked_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->decimal('settlement_amount', 12, 2)->nullable();
        });

        Schema::create('expense_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('trip_id')->nullable()->constrained('trips')->nullOnDelete();
            $table->string('title', 150);
            $table->string('status', 20)->default('draft');              // draft, submitted, verification, approved, reimbursed, rejected, cancelled
            $table->json('approval_chain')->nullable();
            $table->integer('approval_level')->default(0);
            $table->json('approvals')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->decimal('claimed_total', 12, 2)->default(0);
            $table->decimal('approved_total', 12, 2)->default(0);
            $table->decimal('advance_adjusted', 12, 2)->default(0);
            $table->decimal('net_payable', 12, 2)->default(0);
            $table->string('reimbursement_mode', 10)->nullable();        // payroll, bank
            $table->foreignId('payroll_adjustment_id')->nullable()->constrained('payroll_adjustments')->nullOnDelete();
            $table->timestamp('reimbursed_at')->nullable();
            $table->string('reimbursement_reference', 60)->nullable();
            $table->text('rejection_reason')->nullable();
            $this->tenant($table);
        });

        Schema::table('trip_expenses', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->foreignId('claim_id')->nullable()->constrained('expense_claims')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('expense_categories')->nullOnDelete();
            $table->decimal('quantity', 10, 2)->nullable();
            $table->decimal('rate', 12, 2)->nullable();
            $table->decimal('exchange_rate', 12, 4)->default(1);
            $table->decimal('amount_inr', 12, 2)->nullable();
            $table->decimal('approved_amount', 12, 2)->nullable();
            $table->string('merchant', 150)->nullable();
            $table->string('receipt_name', 255)->nullable();
            $table->string('receipt_mime', 100)->nullable();
            $table->string('receipt_hash', 64)->nullable()->index();
            $table->json('policy_flags')->nullable();
            $table->text('review_note')->nullable();
        });
        DB::statement('alter table trip_expenses alter column trip_id drop not null');
        DB::table('trip_expenses')->whereNull('amount_inr')->update(['amount_inr' => DB::raw('amount')]);

        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        Schema::table('trip_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('claim_id');
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn(['company_id', 'quantity', 'rate', 'exchange_rate', 'amount_inr', 'approved_amount', 'merchant', 'receipt_name',
                'receipt_mime', 'receipt_hash', 'policy_flags', 'review_note']);
        });
        DB::table('trip_expenses')->whereNull('trip_id')->delete();
        DB::statement('alter table trip_expenses alter column trip_id set not null');
        Schema::dropIfExists('expense_claims');
        Schema::table('trips', function (Blueprint $table) {
            $table->dropConstrainedForeignId('policy_id');
            $table->dropConstrainedForeignId('booked_by');
            $table->dropColumn(['company_id', 'trip_type', 'from_city', 'travel_mode', 'estimated_cost', 'department_id', 'cost_center_id',
                'approval_chain', 'approval_level', 'approvals', 'policy_flags', 'rejection_reason', 'advance_mode', 'advance_paid_at',
                'advance_reference', 'booking_reference', 'booking_details', 'booking_cost', 'booked_at', 'settled_at', 'settlement_amount']);
        });
        Schema::dropIfExists('travel_budgets');
        Schema::dropIfExists('travel_policies');
        Schema::dropIfExists('expense_categories');
        Cache::forget('api_schema_v2');
    }
};
