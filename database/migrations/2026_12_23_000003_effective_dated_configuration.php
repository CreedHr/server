<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 — "Effective Date" (client observation sheet, All Modules, row 137).
 *
 * config_changes   an edit of a policy / configuration record that takes effect on a FUTURE date:
 *                  stored here (status scheduled) and applied by `config:apply-scheduled` (and lazily
 *                  on the next request) when the date comes; can be cancelled before that.
 * config_versions  before any change is applied, the record's previous values are kept with the
 *                  dates they were valid (valid_from … valid_to), so calculations for a past date
 *                  (e.g. reprocessing attendance) use the rules that applied on that date, and the
 *                  change history can be shown. See App\Api\EffectiveDating.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('config_changes')) {
            Schema::create('config_changes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('module', 60);
                $table->unsignedBigInteger('record_id');
                $table->date('effective_from');
                $table->text('input');                       // the edit as the form sent it (JSON)
                $table->string('summary', 500)->nullable();  // "Grace period: 10 → 15"
                $table->string('status', 20)->default('scheduled'); // scheduled | applied | cancelled | failed
                $table->text('error')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('applied_at')->nullable();
                $table->timestamps();
                $table->index(['module', 'record_id', 'status']);
                $table->index(['status', 'effective_from']);
            });
        }

        if (! Schema::hasTable('config_versions')) {
            Schema::create('config_versions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('module', 60);
                $table->string('record_table', 60);
                $table->unsignedBigInteger('record_id');
                $table->text('data');                        // the record's values while this version applied (JSON)
                $table->date('valid_from')->nullable();      // null = since the record was created
                $table->date('valid_to');                    // last day these values applied
                $table->string('summary', 500)->nullable();  // what the following change altered
                $table->unsignedBigInteger('config_change_id')->nullable();
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['record_table', 'record_id', 'valid_to']);
                $table->index(['module', 'record_id']);
            });
        }

        Cache::forget('api_schema_v2');
    }

    public function down(): void
    {
        Schema::dropIfExists('config_versions');
        Schema::dropIfExists('config_changes');
        Cache::forget('api_schema_v2');
    }
};
