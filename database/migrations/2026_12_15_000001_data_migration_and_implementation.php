<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Section J — implementation & migration: bulk-import batches (validate → commit → reconcile →
 * sign off, or roll back) and the implementation plan (stages with sign-offs) per company.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('migration_batches')) {
            Schema::create('migration_batches', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->string('dataset', 40);
                $t->string('file_name')->nullable();
                $t->string('status', 20)->default('validated');   // validated / committed / signed_off / rolled_back
                $t->unsignedInteger('total')->default(0);
                $t->unsignedInteger('valid')->default(0);
                $t->unsignedInteger('invalid')->default(0);
                $t->unsignedInteger('created_count')->default(0);
                $t->json('columns')->nullable();     // [{key,label}] matched from the header
                $t->json('ignored')->nullable();     // header cells that matched no field
                $t->json('rows')->nullable();        // the uploaded rows (field key => value)
                $t->json('results')->nullable();     // per row: {row, ok, errors[], id?}
                $t->json('reconciliation')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->string('created_by_name')->nullable();
                $t->timestamp('committed_at')->nullable();
                $t->string('committed_by_name')->nullable();
                $t->timestamp('rolled_back_at')->nullable();
                $t->string('rolled_back_by_name')->nullable();
                $t->timestamp('signed_off_at')->nullable();
                $t->string('signed_off_by_name')->nullable();
                $t->string('sign_off_note', 1000)->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('migration_records')) {
            Schema::create('migration_records', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('batch_id')->index();
                $t->unsignedInteger('row_no');
                $t->unsignedBigInteger('record_id');
            });
        }

        if (! Schema::hasTable('implementation_stages')) {
            Schema::create('implementation_stages', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->string('stage', 30);
                $t->string('status', 20)->default('not_started');   // not_started / in_progress / done
                $t->string('owner')->nullable();
                $t->date('due_date')->nullable();
                $t->string('note', 1000)->nullable();
                $t->timestamp('signed_off_at')->nullable();
                $t->string('signed_off_by_name')->nullable();
                $t->string('sign_off_note', 1000)->nullable();
                $t->timestamps();
                $t->unique(['company_id', 'stage']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('implementation_stages');
        Schema::dropIfExists('migration_records');
        Schema::dropIfExists('migration_batches');
    }
};
