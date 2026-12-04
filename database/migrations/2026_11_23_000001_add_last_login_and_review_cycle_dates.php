<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'last_login_at')) {
                $table->timestamp('last_login_at')->nullable();
            }
        });

        Schema::table('review_cycles', function (Blueprint $table) {
            if (! Schema::hasColumn('review_cycles', 'start_date')) {
                $table->date('start_date')->nullable();
            }
            if (! Schema::hasColumn('review_cycles', 'end_date')) {
                $table->date('end_date')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_login_at');
        });
        Schema::table('review_cycles', function (Blueprint $table) {
            $table->dropColumn(['start_date', 'end_date']);
        });
    }
};
