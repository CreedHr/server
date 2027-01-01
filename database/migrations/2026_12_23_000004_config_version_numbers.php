<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 — "Configuration Version Control" (client observation sheet, All Modules, row 138).
 *
 * config_versions.version_no  the version number of the values a row keeps (1, 2, 3 …). The record's
 * current version is max(version_no) + 1. Existing rows are numbered in date order per record.
 * Every applied change now creates a version (also several on one day); see App\Api\EffectiveDating.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('config_versions') && ! Schema::hasColumn('config_versions', 'version_no')) {
            Schema::table('config_versions', function (Blueprint $table) {
                $table->unsignedInteger('version_no')->nullable()->after('record_id');
            });
            $rows = DB::table('config_versions')->orderBy('record_table')->orderBy('record_id')->orderBy('valid_to')->orderBy('id')->get(['id', 'record_table', 'record_id']);
            $n = [];
            foreach ($rows as $r) {
                $k = $r->record_table . '#' . $r->record_id;
                $n[$k] = ($n[$k] ?? 0) + 1;
                DB::table('config_versions')->where('id', $r->id)->update(['version_no' => $n[$k]]);
            }
        }
        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        if (Schema::hasColumn('config_versions', 'version_no')) {
            Schema::table('config_versions', function (Blueprint $table) {
                $table->dropColumn('version_no');
            });
        }
        Cache::forget('api_schema_v2');
    }
};
