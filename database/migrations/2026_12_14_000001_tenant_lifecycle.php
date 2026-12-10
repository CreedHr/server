<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant lifecycle (Section A): a company account can be suspended, archived (read-only) or
 * scheduled for deletion, can export all of its data, and can get module groups switched on or
 * off on top of its plan. Lifecycle events are kept in their own table, which survives a purge.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            if (! Schema::hasColumn('users', 'tenant_state')) {
                $t->string('tenant_state', 20)->nullable();          // null = active; suspended / archived / closing / deleted
                $t->string('tenant_state_reason', 500)->nullable();
                $t->timestamp('tenant_state_at')->nullable();
                $t->timestamp('deletion_due_at')->nullable();
                $t->json('feature_overrides')->nullable();             // {"on": [...groups], "off": [...groups]}
            }
        });

        if (! Schema::hasTable('tenant_exports')) {
            Schema::create('tenant_exports', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->unsignedBigInteger('requested_by')->nullable();
                $t->string('status', 20)->default('ready');
                $t->string('path')->nullable();
                $t->unsignedBigInteger('size')->default(0);
                $t->unsignedInteger('tables')->default(0);
                $t->unsignedInteger('rows')->default(0);
                $t->timestamp('expires_at')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('tenant_events')) {
            Schema::create('tenant_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->string('company_name')->nullable();
                $t->string('event', 40);
                $t->string('note', 1000)->nullable();
                $t->unsignedBigInteger('actor_id')->nullable();
                $t->string('actor_name')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_events');
        Schema::dropIfExists('tenant_exports');
        Schema::table('users', function (Blueprint $t) {
            foreach (['tenant_state', 'tenant_state_reason', 'tenant_state_at', 'deletion_due_at', 'feature_overrides'] as $c) {
                if (Schema::hasColumn('users', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
