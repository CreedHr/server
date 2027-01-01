<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 — "Multiple Login Options with OTP Authentication" (client observation sheet, rows 139/140).
 *
 * login_otps  one-time sign-in codes sent by SMS to an employee's registered mobile number.
 *             Only a hash of the code is stored; a code expires after a few minutes, allows a few
 *             attempts and works once. See App\Api\LoginOtp.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_otps')) {
            Schema::create('login_otps', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('phone', 32);
                $table->string('code_hash');
                $table->timestamp('expires_at');
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('used_at')->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamps();
                $table->index(['user_id', 'used_at']);
            });
        }
        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        Schema::dropIfExists('login_otps');
        Cache::forget('api_schema_v2');
    }
};
