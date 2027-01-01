<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 2 row 145: one birthday / work-anniversary wish per person per day (App\Api\Celebrations). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('celebration_notices')) {
            return;
        }
        Schema::create('celebration_notices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->string('kind', 20); // birthday | anniversary
            $t->date('on_date');
            $t->unsignedSmallInteger('years')->nullable();
            $t->string('channel', 20)->default('email');
            $t->string('status', 20)->default('sent'); // sent | skipped | failed
            $t->string('note', 255)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->unique(['user_id', 'kind', 'on_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('celebration_notices');
    }
};
