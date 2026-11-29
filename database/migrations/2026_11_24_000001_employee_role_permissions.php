<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-11-24: the employee tier is now driven by the Employee role's permissions (Roles &
 * Permissions) instead of fixed self-service rules. This lines the seeded Employee role (and any
 * per-company copies `c{id}-employee`) up with what employees could do before, so nothing changes
 * until a company edits its Employee role:
 *   ADD    – read on lookup lists employees already saw (branches, departments, leave types, …) and
 *            write on self-service modules that lacked a permission (trips, trip expenses, action
 *            items, document acknowledgments, deleting time entries)
 *   REMOVE – permissions the old self-service tier never honoured (terminations, salaries,
 *            attendance/leave policies, recruitment screens, editing attendance records directly,
 *            editing meeting attendees)
 * `recruitment.view` is deliberately not added: it would also open candidates' applications.
 */
return new class extends Migration
{
    private const ADD = [
        'create-action-items', 'edit-action-items', 'delete-action-items',
        'create-document-acknowledgments', 'edit-document-acknowledgments', 'delete-document-acknowledgments',
        'create-trips', 'edit-trips', 'delete-trips', 'manage-trip-expenses',
        'delete-time-entries',
        'view-award-types', 'view-branches', 'view-candidate-sources', 'view-checklist-items', 'view-contract-templates',
        'view-contract-types', 'view-departments', 'view-designations', 'view-document-categories', 'view-document-templates',
        'view-document-types', 'view-goal-types', 'view-interview-types', 'view-job-categories', 'view-job-types',
        'view-leave-types', 'view-meeting-rooms', 'view-meeting-types', 'view-offer-templates', 'view-onboarding-checklists',
        'view-performance-indicator-categories', 'view-training-types',
    ];

    private const REMOVE = [
        'create-attendance-records', 'edit-attendance-records', 'delete-attendance-records',
        'view-candidate-assessments', 'manage-candidate-assessments', 'create-candidate-assessments', 'edit-candidate-assessments', 'delete-candidate-assessments',
        'edit-meeting-attendees',
        'view-attendance-policies', 'manage-attendance-policies',
        'view-candidate-onboarding', 'manage-candidate-onboarding',
        'view-employee-salaries', 'manage-employee-salaries',
        'view-interview-rounds', 'manage-interview-rounds',
        'view-interviews', 'manage-interviews',
        'view-job-postings', 'manage-job-postings',
        'view-job-requisitions', 'manage-job-requisitions',
        'view-leave-policies', 'manage-leave-policies',
        'view-terminations', 'manage-terminations',
    ];

    private function roleIds(): array
    {
        return DB::table('roles')->where('name', 'employee')->orWhere('name', '~', '^c[0-9]+-employee$')->pluck('id')->all();
    }

    private function apply(array $add, array $remove): void
    {
        $addIds = DB::table('permissions')->whereIn('name', $add)->pluck('id')->all();
        $removeIds = DB::table('permissions')->whereIn('name', $remove)->pluck('id')->all();
        foreach ($this->roleIds() as $roleId) {
            DB::table('role_has_permissions')->where('role_id', $roleId)->whereIn('permission_id', $removeIds)->delete();
            $has = DB::table('role_has_permissions')->where('role_id', $roleId)->pluck('permission_id')->all();
            $rows = array_map(fn ($pid) => ['role_id' => $roleId, 'permission_id' => $pid], array_values(array_diff($addIds, $has)));
            if ($rows) {
                DB::table('role_has_permissions')->insert($rows);
            }
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function up(): void
    {
        $this->apply(self::ADD, self::REMOVE);
    }

    public function down(): void
    {
        $this->apply(self::REMOVE, self::ADD);
    }
};
