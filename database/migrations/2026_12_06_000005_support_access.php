<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client data confidentiality.
 *
 * support_access_grants   a company owner (or HR with manage-security-settings) lets platform support
 *                         into the company account for 1–7 days; revocable at any time
 * audit_logs.via_support  actions taken during a support session (shown to the client)
 * Existing "Login as company" tokens (never-expiring impersonation tokens) are revoked: from now on
 * the platform needs the client's consent to open their account.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('support_access_grants')) {
            Schema::create('support_access_grants', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('reason', 255)->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('revoked_at')->nullable();
                $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('last_used_at')->nullable();
                $table->integer('sessions')->default(0);
                $table->timestamps();
            });
        }
        if (Schema::hasTable('audit_logs') && ! Schema::hasColumn('audit_logs', 'via_support')) {
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->boolean('via_support')->default(false);
            });
        }
        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')->where('name', 'like', 'impersonated-by:%')->delete();
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('audit_logs', 'via_support')) {
            Schema::table('audit_logs', fn (Blueprint $table) => $table->dropColumn('via_support'));
        }
        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')->where('name', 'like', 'support:%')->delete();
        }
        Schema::dropIfExists('support_access_grants');
    }
};
