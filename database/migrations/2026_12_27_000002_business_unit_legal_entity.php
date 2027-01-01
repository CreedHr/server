<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2, #0009: a business unit belongs to a legal entity.
 * Nullable in the database so existing units keep working; the API requires it on create and
 * whenever a unit without one is edited. Where a company has exactly one legal entity, its
 * existing units are linked to it automatically.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('business_units', 'legal_entity_id')) {
            Schema::table('business_units', function (Blueprint $t) {
                $t->foreignId('legal_entity_id')->nullable()->after('code')->constrained('legal_entities')->restrictOnDelete();
            });
        }
        $companies = DB::table('business_units')->whereNull('legal_entity_id')->whereNotNull('company_id')->distinct()->pluck('company_id');
        foreach ($companies as $company) {
            $entities = DB::table('legal_entities')->where('company_id', $company)->pluck('id');
            if ($entities->count() === 1) {
                DB::table('business_units')->where('company_id', $company)->whereNull('legal_entity_id')
                    ->update(['legal_entity_id' => $entities->first(), 'updated_at' => now()]);
            }
        }
        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_units', 'legal_entity_id')) {
            Schema::table('business_units', function (Blueprint $t) {
                $t->dropConstrainedForeignId('legal_entity_id');
            });
        }
        Cache::forget('api_schema_v2');
    }
};
