<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Field-level change history of every business record (who, what, from → to, when, where).
 * Filled by a database trigger (App\Api\ChangeHistory::sync attaches it to every table).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('record_changes')) {
            Schema::create('record_changes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('company_id')->nullable();
                $t->string('table_name', 80);
                $t->string('row_id', 40)->nullable();
                $t->char('op', 1);                         // I(nsert) / U(pdate) / D(elete)
                $t->jsonb('changes')->nullable();          // column => [old, new]
                $t->unsignedBigInteger('actor_id')->nullable();
                $t->string('actor_name', 150)->nullable();
                $t->string('ip', 64)->nullable();
                $t->string('source', 200)->nullable();     // "PUT api/v1/modules/leave/12", "artisan payroll:process"
                $t->timestamp('created_at')->nullable();
                $t->index(['table_name', 'row_id']);
                $t->index(['company_id', 'created_at']);
            });
        }
        \App\Api\SchemaCache::flush();
        \App\Api\ChangeHistory::sync();
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            foreach (DB::select("select distinct event_object_table as t from information_schema.triggers where trigger_name = 'hrms_track_changes'") as $r) {
                DB::unprepared("drop trigger if exists hrms_track_changes on \"{$r->t}\"");
            }
            DB::unprepared('drop function if exists hrms_track_changes()');
        }
        Schema::dropIfExists('record_changes');
    }
};
