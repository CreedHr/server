<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruitment_vendors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('code', 30)->nullable();
            $table->string('contact_person')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 30)->nullable();
            $table->text('address')->nullable();
            $table->decimal('commission_rate', 5, 2)->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status']);
            $table->unique(['company_id', 'code']);
        });

        Schema::create('recruitment_referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referring_employee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('application_id')->nullable()->constrained('recruitment_applications')->nullOnDelete();
            $table->foreignId('candidate_profile_id')->nullable()->constrained('candidate_profiles')->nullOnDelete();
            $table->foreignId('job_posting_id')->nullable()->constrained('job_postings')->nullOnDelete();
            $table->string('referral_code', 30)->nullable();
            $table->string('candidate_name');
            $table->string('candidate_email');
            $table->string('candidate_phone', 30)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 30)->default('Submitted');
            $table->decimal('bonus_amount', 15, 2)->nullable();
            $table->timestamp('bonus_paid_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status']);
            $table->index(['referring_employee_id', 'status']);
            $table->index(['application_id']);
        });

        Schema::create('offer_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('offers')->cascadeOnDelete();
            $table->unsignedTinyInteger('step_order')->default(1);
            $table->string('approver_role', 50)->nullable();
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('Pending');
            $table->text('comments')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('acted_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'offer_id']);
            $table->index(['offer_id', 'step_order']);
        });

        if (Schema::hasColumn('recruitment_applications', 'vendor_id')) {
            Schema::table('recruitment_applications', function (Blueprint $table) {
                $table->foreign('vendor_id')
                    ->references('id')
                    ->on('recruitment_vendors')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasColumn('offers', 'status')) {
            $db = \Illuminate\Support\Facades\DB::class;
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $db::statement('ALTER TABLE offers DROP CONSTRAINT IF EXISTS offers_status_check');
                $db::statement('ALTER TABLE offers ALTER COLUMN status TYPE VARCHAR(50)');
                $db::statement("ALTER TABLE offers ALTER COLUMN status SET DEFAULT 'Draft'");
                $db::statement('ALTER TABLE offers ALTER COLUMN status SET NOT NULL');
            } else {
                $db::statement("ALTER TABLE offers MODIFY COLUMN status VARCHAR(50) NOT NULL DEFAULT 'Draft'");
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('recruitment_applications', 'vendor_id')) {
            Schema::table('recruitment_applications', function (Blueprint $table) {
                $table->dropForeign(['vendor_id']);
            });
        }

        Schema::dropIfExists('offer_approvals');
        Schema::dropIfExists('recruitment_referrals');
        Schema::dropIfExists('recruitment_vendors');
    }
};
