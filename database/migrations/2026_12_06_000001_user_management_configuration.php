<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * User Management (requirements doc, Section A "User Roles & Access Management" + "Custom Field
 * Builder"). Everything is per company and additive, so existing rows behave exactly as before:
 *
 *   form_fields            per-company form configuration of a module: overrides of built-in
 *                          fields (label, required, enabled) and company-defined custom fields
 *   custom_field_values    values of custom fields (one row per record + field)
 *   role_field_permissions field-level access per role: hidden | read (edit is the default)
 *   audit_logs             who did what, when, from where (logins, user/role/config changes, CRUD)
 *   users.access_scope     data scope of the account: NULL/company (all), branch, department, self
 *   users.access_branch_ids / access_department_ids  JSON id lists used by the branch/department scope
 *   users.password_changed_at  set whenever a password is set (password policy / audit)
 *   permissions            manage-form-fields, view-audit-logs, manage-security-settings
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['name' => 'manage-form-fields', 'module' => 'form_fields', 'label' => 'Manage Form Fields', 'description' => 'Configure built-in and custom form fields'],
        ['name' => 'view-audit-logs', 'module' => 'audit_logs', 'label' => 'View Audit Logs', 'description' => 'View the company audit trail'],
        ['name' => 'manage-security-settings', 'module' => 'security_settings', 'label' => 'Manage Security Settings', 'description' => 'Password policy and sign-in rules'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('form_fields')) {
            Schema::create('form_fields', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->string('module', 60);
                $table->string('field_key', 80);
                $table->string('label', 120)->nullable();
                $table->string('type', 20)->default('text');
                $table->text('options')->nullable();          // JSON list for select / multiselect
                $table->boolean('is_custom')->default(true);
                $table->boolean('is_required')->default(false);
                $table->boolean('is_active')->default(true);
                $table->boolean('show_in_table')->default(false);
                $table->integer('sort_order')->default(0);
                $table->string('help', 255)->nullable();
                $table->string('placeholder', 120)->nullable();
                $table->text('validation')->nullable();       // JSON {min,max,pattern,message}
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->index(['company_id', 'module']);
            });
        }

        if (! Schema::hasTable('custom_field_values')) {
            Schema::create('custom_field_values', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->string('module', 60);
                $table->unsignedBigInteger('record_id');
                $table->string('field_key', 80);
                $table->text('value')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'module', 'record_id', 'field_key'], 'custom_field_values_unique');
                $table->index(['module', 'record_id']);
            });
        }

        if (! Schema::hasTable('role_field_permissions')) {
            Schema::create('role_field_permissions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('role_id');
                $table->string('module', 60);
                $table->string('field_key', 80);
                $table->string('access', 10);                 // hidden | read
                $table->timestamps();
                $table->unique(['role_id', 'module', 'field_key'], 'role_field_permissions_unique');
                $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('audit_logs')) {
            Schema::create('audit_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('user_name', 255)->nullable();
                $table->string('event', 40);                  // created, updated, deleted, login, …
                $table->string('module', 60)->nullable();
                $table->string('record_id', 40)->nullable();
                $table->string('description', 500)->nullable();
                $table->text('changes')->nullable();          // JSON {field: [old, new]}
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('created_at')->nullable()->index();
                $table->index(['company_id', 'module', 'record_id']);
            });
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'access_scope')) {
                $table->string('access_scope', 20)->nullable();
            }
            if (! Schema::hasColumn('users', 'access_branch_ids')) {
                $table->text('access_branch_ids')->nullable();
            }
            if (! Schema::hasColumn('users', 'access_department_ids')) {
                $table->text('access_department_ids')->nullable();
            }
            if (! Schema::hasColumn('users', 'password_changed_at')) {
                $table->timestamp('password_changed_at')->nullable();
            }
        });

        // users.type holds the role name; company roles may have longer slugs than 20 chars
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users ALTER COLUMN type TYPE varchar(100)');
        } else {
            Schema::table('users', fn (Blueprint $table) => $table->string('type', 100)->default('company')->change());
        }

        if (Schema::hasTable('permissions')) {
            foreach (self::PERMISSIONS as $p) {
                if (! DB::table('permissions')->where('name', $p['name'])->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert($p + ['guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            // the platform super admin role holds every permission
            $super = DB::table('roles')->where('name', 'superadmin')->value('id');
            if ($super) {
                $ids = DB::table('permissions')->whereIn('name', array_column(self::PERMISSIONS, 'name'))->pluck('id');
                foreach ($ids as $pid) {
                    DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $super, 'permission_id' => $pid]);
                }
            }
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->whereIn('name', array_column(self::PERMISSIONS, 'name'))->delete();
        }
        Schema::table('users', function (Blueprint $table) {
            foreach (['access_scope', 'access_branch_ids', 'access_department_ids', 'password_changed_at'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('role_field_permissions');
        Schema::dropIfExists('custom_field_values');
        Schema::dropIfExists('form_fields');
    }
};
