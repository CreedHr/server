<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2, #0010: the branches a business unit applies to (many-to-many: a branch can host
 * several units, a unit can span several branches). Removing a branch or unit removes its links.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('business_unit_branch')) {
            Schema::create('business_unit_branch', function (Blueprint $t) {
                $t->id();
                $t->foreignId('business_unit_id')->constrained('business_units')->cascadeOnDelete();
                $t->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $t->timestamps();
                $t->unique(['business_unit_id', 'branch_id']);
                $t->index('branch_id');
            });
        }
        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        Schema::dropIfExists('business_unit_branch');
        Cache::forget('api_schema_v2');
    }
};
