<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-role switching.
 *
 *   users.active_role              the role the person last chose (their "home" mode), so the
 *                                  choice survives a normal re-login
 *   personal_access_tokens.active_role  the role chosen for that one session, so a switch on a
 *                                  phone never silently changes an open browser session
 *
 * Both are nullable: a NULL value keeps the legacy behaviour (users.type decides), which is why
 * every existing single-role account keeps exactly the access it has today.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'active_role')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('active_role', 100)->nullable();
            });
        }

        if (Schema::hasTable('personal_access_tokens') && ! Schema::hasColumn('personal_access_tokens', 'active_role')) {
            Schema::table('personal_access_tokens', function (Blueprint $table) {
                $table->string('active_role', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('personal_access_tokens') && Schema::hasColumn('personal_access_tokens', 'active_role')) {
            Schema::table('personal_access_tokens', function (Blueprint $table) {
                $table->dropColumn('active_role');
            });
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'active_role')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('active_role');
            });
        }
    }
};
