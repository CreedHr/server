<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Asset Management.
 *
 *   assets               + branch / department / cost centre, AMC / insurance / compliance expiry, next service,
 *                          depreciation method / life / salvage (live book value), disposal, invoice, last verification
 *   asset_assignments    + request link, transfer link, company
 *   asset_requests       employee request → manager approval → fulfilment by allocating an asset of the type
 *   asset_transfers      employee-to-employee and location transfers (history)
 *   asset_damages        damage / loss reports with assessment, responsibility and payroll recovery
 *   asset_verifications  physical verification (found / missing / damaged / relocated)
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
        Schema::table('assets', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->nullOnDelete();
            $table->string('invoice_number', 60)->nullable();
            $table->date('amc_expiry_date')->nullable();
            $table->date('insurance_expiry_date')->nullable();
            $table->date('compliance_expiry_date')->nullable();         // calibration / certification / licence
            $table->string('compliance_note', 255)->nullable();
            $table->date('next_service_date')->nullable();
            $table->string('depreciation_method', 15)->nullable();      // straight_line, wdv
            $table->integer('useful_life_years')->nullable();
            $table->decimal('salvage_value', 15, 2)->nullable();
            $table->date('disposal_date')->nullable();
            $table->string('disposal_method', 15)->nullable();          // sold, scrapped, donated, lost
            $table->decimal('disposal_value', 15, 2)->nullable();
            $table->text('disposal_note')->nullable();
            $table->date('last_verified_at')->nullable();
        });

        Schema::create('asset_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('asset_type_id')->constrained('asset_types')->restrictOnDelete();
            $table->text('reason');
            $table->date('needed_by')->nullable();
            $table->string('priority', 10)->default('normal');         // low, normal, high
            $table->string('status', 15)->default('pending');          // pending, approved, fulfilled, rejected, cancelled
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignId('asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->timestamp('fulfilled_at')->nullable();
            $this->tenant($table);
        });

        Schema::table('asset_assignments', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->foreignId('request_id')->nullable()->constrained('asset_requests')->nullOnDelete();
            $table->foreignId('transferred_from_id')->nullable()->constrained('asset_assignments')->nullOnDelete();
        });

        Schema::create('asset_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignId('from_employee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('to_employee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('from_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('to_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('from_location', 150)->nullable();
            $table->string('to_location', 150)->nullable();
            $table->date('transfer_date');
            $table->text('reason')->nullable();
            $this->tenant($table);
        });

        Schema::create('asset_damages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignId('assignment_id')->nullable()->constrained('asset_assignments')->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('users')->nullOnDelete();   // who had the asset
            $table->date('reported_on');
            $table->text('description');
            $table->string('severity', 15)->default('minor');          // minor, major, total_loss
            $table->decimal('estimated_cost', 12, 2)->nullable();
            $table->string('responsibility', 10)->nullable();          // company, employee
            $table->decimal('recovery_amount', 12, 2)->nullable();
            $table->string('recovery_status', 10)->default('none');    // none, pending, recovered, waived
            $table->unsignedBigInteger('payroll_adjustment_id')->nullable();
            $table->string('status', 15)->default('reported');         // reported, assessed, repaired, written_off, closed
            $table->text('resolution_note')->nullable();
            $this->tenant($table);
        });

        Schema::create('asset_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->date('verified_on');
            $table->string('result', 15);                               // found, missing, damaged, relocated
            $table->string('location', 150)->nullable();
            $table->text('note')->nullable();
            $this->tenant($table);
        });

        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_verifications');
        Schema::dropIfExists('asset_damages');
        Schema::dropIfExists('asset_transfers');
        Schema::table('asset_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('request_id');
            $table->dropConstrainedForeignId('transferred_from_id');
            $table->dropColumn('company_id');
        });
        Schema::dropIfExists('asset_requests');
        Schema::table('assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropConstrainedForeignId('department_id');
            $table->dropConstrainedForeignId('cost_center_id');
            $table->dropColumn(['company_id', 'invoice_number', 'amc_expiry_date', 'insurance_expiry_date', 'compliance_expiry_date', 'compliance_note',
                'next_service_date', 'depreciation_method', 'useful_life_years', 'salvage_value', 'disposal_date', 'disposal_method', 'disposal_value',
                'disposal_note', 'last_verified_at']);
        });
        Cache::forget('api_schema_v2');
    }
};
