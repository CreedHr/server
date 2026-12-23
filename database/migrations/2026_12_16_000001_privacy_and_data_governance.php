<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sections L & N — privacy (DPDP Act) and data governance: privacy-notice acknowledgements and
 * optional consents per person, data-principal requests, and the retention run log.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('privacy_consents')) {
            Schema::create('privacy_consents', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->unsignedBigInteger('user_id')->index();
                $t->unsignedInteger('notice_version');
                $t->json('choices')->nullable();          // optional consents: key => true/false
                $t->string('ip', 64)->nullable();
                $t->timestamp('accepted_at');
            });
        }

        if (! Schema::hasTable('privacy_requests')) {
            Schema::create('privacy_requests', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('request_type', 20);           // access / correction / erasure / grievance / nomination
                $t->text('details')->nullable();
                $t->string('status', 20)->default('open'); // open / in_progress / completed / rejected
                $t->text('response')->nullable();
                $t->date('due_date')->nullable();
                $t->unsignedBigInteger('handled_by')->nullable();
                $t->timestamp('closed_at')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('retention_runs')) {
            Schema::create('retention_runs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->string('rule', 40);
                $t->unsignedInteger('affected')->default(0);
                $t->string('action', 20);                 // deleted / anonymised
                $t->string('triggered_by')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_runs');
        Schema::dropIfExists('privacy_requests');
        Schema::dropIfExists('privacy_consents');
    }
};
