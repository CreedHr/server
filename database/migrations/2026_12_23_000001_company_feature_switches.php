<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 — "Feature Enable/Disable" (client observation sheet, G. System Configuration).
 *
 * users.feature_switches  the company's OWN switches (Settings → Features), JSON
 *                         {"groups_off": ["training", …], "modules_off": ["wfh", …]}.
 * Kept apart from users.feature_overrides (the super admin's Companies → Module switches), which
 * Tenants::setOverrides() rewrites as a whole: one layer never wipes the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'feature_switches')) {
            Schema::table('users', function (Blueprint $table) {
                $table->text('feature_switches')->nullable();
            });
        }
        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'feature_switches')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('feature_switches');
            });
        }
        Cache::forget('api_schema_v2');
    }
};
