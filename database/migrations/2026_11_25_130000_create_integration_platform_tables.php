<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Centralized, provider-independent integration platform (additive).
 *
 *   integration_providers  – catalog of supported providers per category (seeded from config/integrations.php)
 *   integrations           – a company's saved connection to one provider (credentials encrypted at rest)
 *   notification_templates – per-company (or platform default) message templates per channel
 *   notification_logs      – one row per notification dispatch, with retry bookkeeping
 *   integration_logs       – one row per provider call attempt (connection test, send, AI request, webhook)
 *   webhook_endpoints      – company-owned outbound webhooks (signed)
 *   webhook_logs           – delivery attempts for those webhooks
 *
 * Plans gain `integration_categories` (null = all) and `max_integrations` (0 = unlimited) so the
 * super admin controls what each plan may connect.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_providers', function (Blueprint $table) {
            $table->id();
            $table->string('category', 32)->index();
            $table->string('slug', 64)->unique();
            $table->string('name', 100);
            $table->string('vendor', 100)->nullable();
            $table->text('description')->nullable();
            $table->jsonb('fields')->default('[]');
            $table->jsonb('capabilities')->default('[]');
            $table->string('docs_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index(); // tenant owner (users.id); super admin id for platform rows
            $table->foreignId('provider_id')->constrained('integration_providers')->cascadeOnDelete();
            $table->string('name', 120)->nullable();
            $table->string('status', 20)->default('inactive')->index(); // active | inactive | error
            $table->boolean('is_platform')->default(false);
            $table->text('credentials')->nullable(); // encrypted JSON
            $table->jsonb('limits')->default('{}');
            $table->unsignedBigInteger('usage_count')->default(0);
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_status', 20)->nullable();
            $table->text('last_error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'provider_id']);
        });

        Schema::create('notification_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index(); // null = platform default
            $table->string('key', 80);
            $table->string('channel', 32); // email | sms | whatsapp | in_app
            $table->string('subject')->nullable();
            $table->text('body');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['key', 'channel']);
        });

        Schema::create('notification_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('integration_id')->nullable();
            $table->string('template_key', 80)->nullable();
            $table->string('channel', 32);
            $table->string('recipient');
            $table->string('subject')->nullable();
            $table->text('body')->nullable();
            $table->string('status', 20)->default('queued')->index(); // queued | sent | failed | skipped
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->text('error')->nullable();
            $table->jsonb('payload')->default('{}');
            $table->timestamps();
        });

        Schema::create('integration_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('integration_id')->nullable()->index();
            $table->string('category', 32)->nullable();
            $table->string('provider', 64)->nullable();
            $table->string('channel', 32)->nullable();
            $table->string('event', 120)->nullable();
            $table->string('recipient')->nullable();
            $table->string('status', 20)->index(); // success | failed | skipped
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('error')->nullable();
            $table->text('response')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->jsonb('meta')->default('{}');
            $table->timestamps();
        });

        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('name', 120);
            $table->string('url');
            $table->jsonb('events')->default('[]');
            $table->text('secret')->nullable(); // encrypted
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamp('last_called_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('webhook_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('endpoint_id')->index();
            $table->string('event', 120);
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('error')->nullable();
            $table->text('response')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();
        });

        if (Schema::hasTable('plans')) {
            Schema::table('plans', function (Blueprint $table) {
                if (! Schema::hasColumn('plans', 'integration_categories')) {
                    $table->jsonb('integration_categories')->nullable();
                }
                if (! Schema::hasColumn('plans', 'max_integrations')) {
                    $table->unsignedInteger('max_integrations')->default(0);
                }
            });
        }

        $this->seedCatalog();
    }

    /** Providers come from config/integrations.php — the single source of truth (re-runnable via `integrations:sync`). */
    private function seedCatalog(): void
    {
        $providers = (array) config('integrations.providers', []);
        $now = now();
        foreach (array_values($providers) as $sort => $provider) {
            DB::table('integration_providers')->updateOrInsert(
                ['slug' => $provider['slug']],
                [
                    'category' => $provider['category'],
                    'name' => $provider['name'],
                    'vendor' => $provider['vendor'] ?? null,
                    'description' => $provider['description'] ?? null,
                    'fields' => json_encode($provider['fields'] ?? []),
                    'capabilities' => json_encode($provider['capabilities'] ?? []),
                    'docs_url' => $provider['docs_url'] ?? null,
                    'is_active' => true,
                    'sort' => $sort,
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );
        }

        $templates = (array) config('integrations.templates', []);
        foreach ($templates as $key => $channels) {
            foreach ($channels as $channel => $template) {
                $exists = DB::table('notification_templates')->whereNull('company_id')
                    ->where('key', $key)->where('channel', $channel)->exists();
                if (! $exists) {
                    DB::table('notification_templates')->insert([
                        'company_id' => null, 'key' => $key, 'channel' => $channel,
                        'subject' => $template['subject'] ?? null, 'body' => $template['body'],
                        'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_logs');
        Schema::dropIfExists('webhook_endpoints');
        Schema::dropIfExists('integration_logs');
        Schema::dropIfExists('notification_logs');
        Schema::dropIfExists('notification_templates');
        Schema::dropIfExists('integrations');
        Schema::dropIfExists('integration_providers');

        if (Schema::hasTable('plans')) {
            Schema::table('plans', function (Blueprint $table) {
                $table->dropColumn(['integration_categories', 'max_integrations']);
            });
        }
    }
};
