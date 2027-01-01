<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 row 146: data access level on roles (users can override it), a generic value list for the
 * new levels, and the approve- / reject- / export- permissions of the role matrix (App\Api\RoleAccess).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $t) {
            if (! Schema::hasColumn('roles', 'access_scope')) {
                $t->string('access_scope', 20)->nullable();
            }
            if (! Schema::hasColumn('roles', 'access_values')) {
                $t->text('access_values')->nullable();
            }
        });
        Schema::table('users', function (Blueprint $t) {
            if (! Schema::hasColumn('users', 'access_values')) {
                $t->text('access_values')->nullable();
            }
        });
        Cache::forget('api_schema_v2');
        \App\Api\RoleAccess::install();
    }

    public function down(): void
    {
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn(['access_scope', 'access_values']));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('access_values'));
        // the added approve- / reject- / export- permissions stay (removing them would change roles)
    }
};
