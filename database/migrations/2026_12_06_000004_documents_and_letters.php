<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Employee Document Management + Letter Management.
 *
 * employee_documents (additive; the old web screens keep working):
 *   company_id, category_id, title, document_number, issue_date, file_name, mime_type, file_size, disk,
 *   checksum, version, previous_id (version chain), is_current, access_level (employee | hr | restricted),
 *   verified_by, verified_at, rejection_reason, uploaded_by, source (upload | bulk | letter), deleted_at
 * document_types  + category_id, requires_expiry, default_access
 * letter_templates   per-company letter templates with merge fields ({{employee.name}} …)
 * letters            generated letters: frozen body, number, issue / e-mail / acknowledgement trail
 * Default document categories and types are created for every existing company (and on demand for
 * new ones, see App\Api\DocumentCenter::ensureDefaults).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $add = fn (string $c) => ! Schema::hasColumn('employee_documents', $c);
            if ($add('company_id')) {
                $table->unsignedBigInteger('company_id')->nullable()->index();
            }
            if ($add('category_id')) {
                $table->foreignId('category_id')->nullable()->constrained('document_categories')->nullOnDelete();
            }
            if ($add('title')) {
                $table->string('title', 200)->nullable();
            }
            if ($add('document_number')) {
                $table->string('document_number', 60)->nullable();
            }
            if ($add('issue_date')) {
                $table->date('issue_date')->nullable();
            }
            if ($add('file_name')) {
                $table->string('file_name', 255)->nullable();
            }
            if ($add('mime_type')) {
                $table->string('mime_type', 120)->nullable();
            }
            if ($add('file_size')) {
                $table->unsignedBigInteger('file_size')->nullable();
            }
            if ($add('disk')) {
                $table->string('disk', 20)->nullable();
            }
            if ($add('checksum')) {
                $table->string('checksum', 64)->nullable();
            }
            if ($add('version')) {
                $table->integer('version')->default(1);
            }
            if ($add('previous_id')) {
                $table->foreignId('previous_id')->nullable()->constrained('employee_documents')->nullOnDelete();
            }
            if ($add('is_current')) {
                $table->boolean('is_current')->default(true);
            }
            if ($add('access_level')) {
                $table->string('access_level', 20)->default('employee');
            }
            if ($add('verified_by')) {
                $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if ($add('verified_at')) {
                $table->timestamp('verified_at')->nullable();
            }
            if ($add('rejection_reason')) {
                $table->string('rejection_reason', 255)->nullable();
            }
            if ($add('uploaded_by')) {
                $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if ($add('source')) {
                $table->string('source', 20)->default('upload');
            }
            if ($add('deleted_at')) {
                $table->softDeletes();
            }
        });
        // the old screens required a type; uploads from the new screens may leave it empty
        DB::statement('ALTER TABLE employee_documents ALTER COLUMN document_type_id DROP NOT NULL');

        Schema::table('document_types', function (Blueprint $table) {
            if (! Schema::hasColumn('document_types', 'category_id')) {
                $table->foreignId('category_id')->nullable()->constrained('document_categories')->nullOnDelete();
            }
            if (! Schema::hasColumn('document_types', 'requires_expiry')) {
                $table->boolean('requires_expiry')->default(false);
            }
            if (! Schema::hasColumn('document_types', 'default_access')) {
                $table->string('default_access', 20)->default('employee');
            }
        });

        if (! Schema::hasTable('letter_templates')) {
            Schema::create('letter_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('name', 150);
                $table->string('letter_type', 30);
                $table->string('subject', 200)->nullable();
                $table->longText('body');
                $table->boolean('requires_acknowledgement')->default(true);
                $table->string('signatory_name', 150)->nullable();
                $table->string('signatory_designation', 150)->nullable();
                $table->boolean('is_default')->default(false);
                $table->string('status', 20)->default('active');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('letters')) {
            Schema::create('letters', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('template_id')->nullable()->constrained('letter_templates')->nullOnDelete();
                $table->string('letter_type', 30);
                $table->string('letter_number', 60)->nullable();
                $table->string('subject', 200)->nullable();
                $table->longText('body');
                $table->text('extra')->nullable();                 // JSON merge values typed at generation
                $table->boolean('requires_acknowledgement')->default(true);
                $table->string('status', 20)->default('draft');     // draft, issued, sent, acknowledged, cancelled
                $table->timestamp('issued_at')->nullable();
                $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('sent_at')->nullable();
                $table->string('sent_to', 150)->nullable();
                $table->timestamp('acknowledged_at')->nullable();
                $table->string('ack_name', 150)->nullable();
                $table->string('ack_ip', 45)->nullable();
                $table->string('ack_user_agent', 255)->nullable();
                $table->string('ack_hash', 64)->nullable();
                $table->foreignId('document_id')->nullable()->constrained('employee_documents')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        Cache::forget('api_schema_v2');
        \App\Api\SchemaCache::flush();
        foreach (DB::table('users')->where('type', 'company')->pluck('id') as $companyId) {
            \App\Api\DocumentCenter::ensureDefaults((int) $companyId);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('letters');
        Schema::dropIfExists('letter_templates');
        Schema::table('document_types', function (Blueprint $table) {
            if (Schema::hasColumn('document_types', 'category_id')) {
                $table->dropConstrainedForeignId('category_id');
            }
            foreach (['requires_expiry', 'default_access'] as $c) {
                if (Schema::hasColumn('document_types', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        // rows uploaded through the new screens have no file in the old sense: keep them, drop new columns
        Schema::table('employee_documents', function (Blueprint $table) {
            foreach (['category_id', 'previous_id', 'verified_by', 'uploaded_by'] as $c) {
                if (Schema::hasColumn('employee_documents', $c)) {
                    $table->dropConstrainedForeignId($c);
                }
            }
            $drop = array_values(array_filter(['company_id', 'title', 'document_number', 'issue_date', 'file_name', 'mime_type', 'file_size',
                'disk', 'checksum', 'version', 'is_current', 'access_level', 'verified_at', 'rejection_reason', 'source', 'deleted_at'],
                fn ($c) => Schema::hasColumn('employee_documents', $c)));
            if ($drop) {
                $table->dropColumn($drop);
            }
        });
        if (Schema::hasTable('custom_field_values')) {
            DB::table('custom_field_values')->whereIn('module', ['employeeDocuments', 'letterTemplates', 'letters'])->delete();
            DB::table('form_fields')->whereIn('module', ['employeeDocuments', 'letterTemplates', 'letters'])->delete();
        }
        Cache::forget('api_schema_v2');
    }
};
