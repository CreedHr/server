<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2, #0005: a holiday can be mapped to legal entities, business units and locations
 * (branch cities), next to the existing branch mapping (holiday_branch). Nothing selected in a
 * dimension = every employee for that dimension.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('holiday_legal_entity')) {
            Schema::create('holiday_legal_entity', function (Blueprint $t) {
                $t->id();
                $t->foreignId('holiday_id')->constrained('holidays')->cascadeOnDelete();
                $t->foreignId('legal_entity_id')->constrained('legal_entities')->cascadeOnDelete();
                $t->timestamps();
                $t->unique(['holiday_id', 'legal_entity_id']);
            });
        }
        if (! Schema::hasTable('holiday_business_unit')) {
            Schema::create('holiday_business_unit', function (Blueprint $t) {
                $t->id();
                $t->foreignId('holiday_id')->constrained('holidays')->cascadeOnDelete();
                $t->foreignId('business_unit_id')->constrained('business_units')->cascadeOnDelete();
                $t->timestamps();
                $t->unique(['holiday_id', 'business_unit_id']);
            });
        }
        if (! Schema::hasTable('holiday_location')) {
            Schema::create('holiday_location', function (Blueprint $t) {
                $t->id();
                $t->foreignId('holiday_id')->constrained('holidays')->cascadeOnDelete();
                $t->string('location', 120); // a branch city, matched case-insensitively
                $t->timestamps();
                $t->unique(['holiday_id', 'location']);
            });
        }
        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        Schema::dropIfExists('holiday_location');
        Schema::dropIfExists('holiday_business_unit');
        Schema::dropIfExists('holiday_legal_entity');
        Cache::forget('api_schema_v2');
    }
};
