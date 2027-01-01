<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-tenant administration (Section A): full per-company backups that the super admin can
 * restore. API keys reuse Sanctum's personal_access_tokens (name "api-key:…"); retention and
 * rate-limit settings live in the settings table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tenant_backups')) {
            Schema::create('tenant_backups', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->index();
                $t->string('kind', 20)->default('manual');      // manual / automatic / pre-restore
                $t->string('path');
                $t->unsignedBigInteger('size')->default(0);
                $t->unsignedInteger('tables')->default(0);
                $t->unsignedInteger('rows')->default(0);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->string('note', 500)->nullable();
                $t->timestamp('restored_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_backups');
    }
};
