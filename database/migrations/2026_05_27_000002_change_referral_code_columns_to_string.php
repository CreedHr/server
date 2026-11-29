<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'referral_code')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            // Drop the integer default first so Postgres can change the type cleanly.
            DB::statement('ALTER TABLE users ALTER COLUMN referral_code DROP DEFAULT');
            DB::statement('ALTER TABLE users ALTER COLUMN used_referral_code DROP DEFAULT');
        }

        // Laravel 12 native column modification works on both MySQL and Postgres.
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 20)->nullable()->default(null)->change();
            $table->string('used_referral_code', 20)->nullable()->default(null)->change();
        });

        $companies = DB::table('users')
            ->where('type', 'company')
            ->where(function ($query) {
                $query->whereNull('referral_code')
                    ->orWhere('referral_code', '0')
                    ->orWhere('referral_code', '');
            })
            ->get(['id']);

        foreach ($companies as $company) {
            DB::table('users')
                ->where('id', $company->id)
                ->update([
                    'referral_code' => 'REF' . str_pad((string) $company->id, 6, '0', STR_PAD_LEFT),
                ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'referral_code')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            // Non-numeric codes (e.g. "REF000001") cannot be cast back to int.
            DB::table('users')->whereRaw("referral_code !~ '^[0-9]+$' OR referral_code IS NULL")->update(['referral_code' => '0']);
            DB::table('users')->whereRaw("used_referral_code !~ '^[0-9]+$' OR used_referral_code IS NULL")->update(['used_referral_code' => '0']);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->integer('referral_code')->default(0)->nullable(false)->change();
            $table->integer('used_referral_code')->default(0)->nullable(false)->change();
        });
    }
};
