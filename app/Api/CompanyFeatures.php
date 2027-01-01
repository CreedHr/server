<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Company-side features of the old HRMS layered onto the module definitions
 * (ModuleRegistry::build() → CompanyFeatures::apply()).
 *
 * Adds server-driven forms, `statusLocked` (status only changes through approval actions)
 * and row actions that reuse the old business logic in the models:
 * leave / WFH / regularization / time-entry approvals, transfers & promotions applied to
 * the employee, complaint assign/resolve, asset assign/return/maintenance, leave balance
 * adjustment, contract renewal approve/process, job posting publish, document
 * acknowledgement, payroll processing + payslip generation/download, user & employee
 * password/login management, company roles on users, plan user/employee limits.
 */
class CompanyFeatures
{
    // ------------------------------------------------------------------ helpers

    /** Old UserController/EmployeeController plan limits (max_users / max_employees; 0 = unlimited). */
    public static function assertPlanLimit(ModuleEngine $e, string $what): void
    {
        if (! isSaas() || $e->ctx->companyId === null) {
            return;
        }
        $plan = DB::table('users as c')->join('plans as p', 'p.id', '=', 'c.plan_id')->where('c.id', $e->ctx->companyId)
            ->first(['p.name', 'p.max_users', 'p.max_employees']);
        if (! $plan) {
            return;
        }
        if ($what === 'users') {
            $limit = (int) $plan->max_users;
            $count = DB::table('users')->where('created_by', $e->ctx->companyId)->where('type', '!=', 'employee')->count();
        } else {
            $limit = (int) $plan->max_employees;
            $count = DB::table('employees')->whereIn('created_by', $e->ctx->companyUserIds)->count();
        }
        if ($limit > 0 && $count >= $limit) {
            throw ValidationException::withMessages(['_' => "Your {$plan->name} plan allows {$limit} {$what}. Upgrade the plan to add more."]);
        }
    }

    /** Roles a company can assign: its own roles, else the shared default employee/hr/manager roles. */
    public static function companyRoles(ModuleEngine $e): \Illuminate\Support\Collection
    {
        $q = Role::query()->whereNotIn('name', ['superadmin', 'company']);
        if (! $e->ctx->isSuperAdmin()) {
            $own = (clone $q)->whereIn('created_by', $e->ctx->companyUserIds)->get();
            if ($own->isNotEmpty() || ! $e->ctx->companyId) {
                return $own;
            }
            // A company without roles used to get the *demo company's* hr/manager/employee rows
            // (and their permissions). It now gets its own copies of the defaults.
            foreach (array_keys(TenantRoles::DEFAULTS) as $name) {
                TenantRoles::ensureDefault($e->ctx->companyId, $name);
            }

            return (clone $q)->whereIn('created_by', $e->ctx->companyUserIds)->orderBy('label')->get();
        }

        return $q->orderBy('label')->get();
    }

    private static function resolveRole(ModuleEngine $e, string $label): Role
    {
        $role = self::companyRoles($e)->first(fn ($r) => F::normalize((string) ($r->label ?: $r->name)) === F::normalize($label) || F::normalize($r->name) === F::normalize($label));
        if (! $role) {
            throw ValidationException::withMessages(['role' => "Role '{$label}' does not exist. Create it under Roles & Permissions."]);
        }

        return $role;
    }

    /** Staff may only give out roles whose permissions they hold themselves (no privilege escalation). */
    public static function assertCanGrant(ModuleEngine $e, Role $role): void
    {
        if (! $e->ctx->isStaff()) {
            return;
        }
        $missing = $role->permissions->pluck('name')->reject(fn ($p) => $e->ctx->can($p));
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['role' => "You can't assign the role '" . ($role->label ?: $role->name) . "': it has permissions you don't have (e.g. {$missing->first()})."]);
        }
    }

    // ------------------------------------------------------------------ multi-role & employee link

    /** @return string[] role names from the multiselect "Additional roles" field */
    private static function wantedRoleNames(array $input): array
    {
        $raw = (string) ($input['additionalRoles'] ?? '');

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)))));
    }

    private static function wantsEmployee(array $input): bool
    {
        return in_array(F::normalize((string) ($input['alsoEmployee'] ?? 'no')), ['yes', 'true', '1', 'on'], true);
    }

    /**
     * Replace the *extra* roles of a user with exactly the given set.
     *
     * addRole() is used for new roles and removeRole() only for the ones the administrator
     * deselected; the home role (users.type) and the system roles are never touched.
     */
    private static function syncExtraRoles(ModuleEngine $e, ?User $user, string $value): void
    {
        if (! $user) {
            return;
        }
        $available = self::companyRoles($e);
        $targets = [];
        foreach (array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== '') as $name) {
            $role = $available->first(fn ($r) => F::normalize((string) $r->name) === F::normalize($name)
                || F::normalize((string) ($r->label ?: $r->name)) === F::normalize($name));
            $role ??= self::resolveRole($e, $name);
            // Employee is the lowest-privilege role, so granting it to someone is never an
            // escalation — HR must be able to mark another staff member as "also an employee".
            if ($role->name !== 'employee') {
                self::assertCanGrant($e, $role);
            }
            $targets[$role->name] = $role;
        }

        $primary = (string) DB::table('users')->where('id', $user->id)->value('type');
        $current = $user->roles()->pluck('name')->all();

        foreach ($targets as $name => $role) {
            if (! in_array($name, $current, true)) {
                $user->assignRole($role);
            }
        }
        foreach ($current as $name) {
            if ($name === $primary || in_array($name, ['company', 'superadmin'], true) || isset($targets[$name])) {
                continue;
            }
            $user->removeRole($name);
            // never leave a session pointing at a role the account no longer holds
            if (Schema::hasColumn('users', 'active_role')
                && DB::table('users')->where('id', $user->id)->value('active_role') === $name) {
                DB::table('users')->where('id', $user->id)->update(['active_role' => $primary]);
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Create or update the employees row linked to an existing user account and add the Employee
     * role *additively*. Shared by "Employees → Add → Link existing user account" and
     * "Users/Staff → Edit → Also an employee", so both routes produce exactly one profile.
     */
    public static function linkEmployeeProfile(ModuleEngine $e, User $user, array $input): void
    {
        $existing = DB::table('employees')->where('user_id', $user->id)->first();

        $map = [
            'department' => F::ref('departments', 'department_id'),
            'designation' => F::ref('designations', 'designation_id'),
            'location' => F::ref('branches', 'branch_id'),
            'shift' => F::ref('shifts', 'shift_id', 'r.name', false),
            'attendancePolicy' => F::ref('attendance_policies', 'attendance_policy_id', 'r.name', false),
        ];
        $row = [];
        foreach ($map as $key => $spec) {
            if (array_key_exists($key, $input) && ! $e->blank($input[$key])) {
                $row[$spec['fk']] = $e->resolveRef($spec, (string) $input[$key], $key);
            }
        }
        if (array_key_exists('joined', $input) && ! $e->blank($input['joined'])) {
            $row['date_of_joining'] = $e->convert('employees', 'date_of_joining', $input['joined'], 'joined');
        }
        $code = trim((string) ($input['employeeCode'] ?? ''));
        if ($code !== '') {
            $clash = DB::table('employees')->where('employee_id', $code)
                ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))->exists();
            if ($clash) {
                throw ValidationException::withMessages(['employeeCode' => "Employee ID {$code} is already in use."]);
            }
            $row['employee_id'] = $code;
        }

        if (! $existing) {
            if (empty($row['department_id']) || empty($row['designation_id'])) {
                throw ValidationException::withMessages([
                    'department' => 'Department and designation are required to create the employee profile.',
                ]);
            }
            self::assertPlanLimit($e, 'employees');
            $row['employment_type'] = 'Full time';
            if (empty($row['employee_id'])) {
                $row['employee_id'] = EmployeeCode::next($e->ctx, $row['branch_id'] ?? null, $row['department_id'] ?? null, [
                    'business_unit_id' => $row['business_unit_id'] ?? null, 'employment_type' => $row['employment_type'],
                ]);
            }
            $newId = (int) DB::table('employees')->insertGetId($e->autofill('employees', $row + ['user_id' => $user->id]));
            EmployeeCode::record($e->ctx->companyId, (string) $row['employee_id'], null, 'manual', $newId); // no-op if next() recorded it
            EmployeeCode::attach((string) $row['employee_id'], $newId);
        } elseif ($row) {
            DB::table('employees')->where('id', $existing->id)->update($row + ['updated_at' => now()]);
        }

        // Employee is the lowest-privilege role and is only added, never swapped for the home role.
        // Granting it is therefore not an escalation (and HR needs to be able to link itself).
        $employeeRole = TenantRoles::find($e->ctx, 'employee');
        if ($employeeRole && ! $user->hasRole('employee')) {
            $user->assignRole($employeeRole);
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Option labels of a tenant-scoped table (for server form selects / suggestions). */
    private static function labels(string $table, string $label = 'name'): \Closure
    {
        return function (ModuleEngine $e) use ($table, $label) {
            $q = DB::table("{$table} as r");
            $e->applyTenantScope($q, $table, 'r');
            if (SchemaCache::hasColumn($table, 'deleted_at')) {
                $q->whereNull('r.deleted_at');
            }

            return $q->orderBy("r.{$label}")->limit(500)->pluck("r.{$label}")->filter()->unique()->values()->all();
        };
    }

    private static function people(): \Closure
    {
        return function (ModuleEngine $e) {
            $q = DB::table('users')->whereNotIn('type', ['superadmin', 'company']);
            if (! $e->ctx->isSuperAdmin()) {
                $q->whereIn('id', $e->ctx->companyUserIds);
            }

            return $q->orderBy('name')->limit(500)->pluck('name')->all();
        };
    }

    /** Only the super admin may change, deactivate or delete a company owner account. */
    private static function guardAccount(ModuleEngine $e, int $userId): void
    {
        $type = DB::table('users')->where('id', $userId)->value('type');
        if (in_array($type, ['company', 'superadmin'], true) && ! $e->ctx->isSuperAdmin() && $userId !== $e->ctx->user->id) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'The company owner account can only be changed by its owner.');
        }
    }

    /**
     * users.access_scope / access_values (+ the legacy branch / department columns) from the form:
     * "Same as role" (follow the active role's level) or a level with its targets. Unknown names → 422.
     */
    private static function scopeColumns(ModuleEngine $e, array $input, ?int $userId = null): array
    {
        if (! AccessScope::ready()) {
            return [];
        }
        $targetKeys = array_column(AccessScope::TARGETS, 0);
        if (! array_key_exists('accessScope', $input) && ! array_intersect_key($input, array_flip($targetKeys))) {
            return [];
        }
        $levelInput = array_key_exists('accessScope', $input) ? $input['accessScope']
            : ($userId ? (AccessScope::LEVELS[(string) DB::table('users')->where('id', $userId)->value('access_scope')] ?? null) : null);
        $levelKey = null;
        foreach (AccessScope::LEVELS as $k => $l) {
            if (F::normalize((string) $levelInput) === F::normalize($l) || F::normalize((string) $levelInput) === $k) {
                $levelKey = $k;
            }
        }
        $targets = $levelKey && isset(AccessScope::TARGETS[$levelKey]) ? ($input[AccessScope::TARGETS[$levelKey][0]] ?? null) : null;
        [$level, $values] = AccessScope::parse($e->ctx, $levelInput === null ? null : (string) $levelInput, $targets, 'accessScope', true);
        $row = ['access_scope' => $level,
            'access_branch_ids' => $level === 'branch' ? json_encode($values) : null,
            'access_department_ids' => $level === 'department' ? json_encode($values) : null];
        if (AccessScope::roleReady()) {
            $row['access_values'] = $values ? json_encode(array_values($values)) : null;
        }

        return $row;
    }

    private static function revokeTokens(int $userId): void
    {
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $userId)->delete();
    }

    /**
     * Side effects of an approved leave, by day type:
     *   full   every working day becomes on_leave and the balance is reduced (model logic)
     *   half   that day becomes half_day and the balance is reduced by 0.5
     *   short  no balance used; the attendance day only gets a note
     */
    private static function applyApprovedLeave(\App\Models\LeaveApplication $leave, string $dayType): string
    {
        if ($dayType === 'full') {
            $leave->createAttendanceRecords();

            return 'Leave approved — attendance marked and balance updated';
        }
        $date = substr((string) DB::table('leave_applications')->where('id', $leave->id)->value('start_date'), 0, 10);
        $row = DB::table('leave_applications')->where('id', $leave->id)->first(['start_time', 'end_time']);
        $typeName = (string) DB::table('leave_types')->where('id', $leave->leave_type_id)->value('name');
        $note = $dayType === 'short'
            ? sprintf('Short leave %s–%s', substr((string) $row->start_time, 0, 5), substr((string) $row->end_time, 0, 5))
            : sprintf('%s (%s)', $typeName ?: 'Leave', $dayType === 'first_half' ? 'first half' : 'second half');
        $existing = DB::table('attendance_records')->where('employee_id', $leave->employee_id)->where('date', $date)->first();
        if ($dayType === 'short') {
            if ($existing) {
                DB::table('attendance_records')->where('id', $existing->id)
                    ->update(['notes' => trim(($existing->notes ? $existing->notes . ' · ' : '') . $note), 'updated_at' => now()]);
            }

            return 'Short leave approved — no leave balance used';
        }
        if ($existing) {
            DB::table('attendance_records')->where('id', $existing->id)
                ->update(['status' => 'half_day', 'notes' => $note, 'updated_at' => now()]);
        } else {
            DB::table('attendance_records')->insert([
                'employee_id' => $leave->employee_id, 'date' => $date, 'status' => 'half_day', 'is_absent' => false,
                'total_hours' => 0, 'notes' => $note, 'created_by' => $leave->created_by, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $leave->refresh()->updateLeaveBalance();

        return 'Half-day leave approved — 0.5 day deducted';
    }

    /** Approve / Reject actions with manager comments, run through `$approve` / `$reject`. */
    private static function approvalActions(\Closure $approve, \Closure $reject, string $pending = 'Pending', string $comments = 'Manager comments', ?string $selfTable = null): array
    {
        $visible = fn (array $row) => $row['status'] === $pending;

        // Separation of duties: a request that belongs to the approver's own employee record is
        // never approved/rejected by them. The check runs before the business handler; another
        // authorised approver still sees and can decide the request normally.
        $guard = function (int $id, array $input, ModuleEngine $e) use ($selfTable): void {
            if ($selfTable === null) {
                return;
            }
            $owner = DB::table($selfTable)->where('id', $id)->value('employee_id');
            if ($owner !== null && (int) $owner === (int) $e->ctx->user->id) {
                throw ValidationException::withMessages([
                    '_' => 'You cannot approve or reject your own request. Ask another approver.',
                ]);
            }
        };

        return [
            'approve' => [
                'label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'visible' => $visible,
                'fields' => [F::field('comments', $comments, 'textarea')],
                'handle' => function (int $id, array $input, ModuleEngine $e) use ($approve, $guard) {
                    $guard($id, $input, $e);

                    return $approve($id, $input, $e);
                },
            ],
            'reject' => [
                'label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'visible' => $visible,
                'fields' => [F::field('comments', $comments, 'textarea')],
                'handle' => function (int $id, array $input, ModuleEngine $e) use ($reject, $guard) {
                    $guard($id, $input, $e);

                    return $reject($id, $input, $e);
                },
            ],
        ];
    }

    /**
     * Route a leave decision through the company's own SMS / WhatsApp / email providers.
     * Notifications never break the approval: failures are logged by the dispatcher.
     */
    private static function notifyLeaveDecision(ModuleEngine $e, \App\Models\LeaveApplication $leave, string $event): void
    {
        try {
            $vars = [
                'employee' => (string) DB::table('users')->where('id', $leave->employee_id)->value('name'),
                'leave_type' => (string) DB::table('leave_types')->where('id', $leave->leave_type_id)->value('name'),
                'from' => (string) $leave->start_date,
                'to' => (string) $leave->end_date,
                'days' => (string) $leave->total_days,
                'status' => $event === 'leave.approved' ? 'approved' : 'rejected',
            ];
            $dispatcher = app(\App\Services\Integrations\NotificationDispatcher::class);
            $dispatcher->notifyUser((int) $leave->employee_id, $event, $vars);
            if ($e->ctx->companyId) {
                $dispatcher->fireWebhooks((int) $e->ctx->companyId, $event, $vars + ['leave_application_id' => $leave->id]);
            }
        } catch (\Throwable $notifyError) {
            report($notifyError);
        }
    }

    private static function decide(string $table, int $id, string $status, ?string $comments, string $commentColumn = 'manager_comments'): void
    {
        $row = ['status' => $status, 'updated_at' => now()];
        if (SchemaCache::hasColumn($table, 'approved_by')) {
            $row['approved_by'] = auth()->id();
        }
        if (SchemaCache::hasColumn($table, 'approved_at')) {
            $row['approved_at'] = now();
        }
        if ($commentColumn && SchemaCache::hasColumn($table, $commentColumn)) {
            $row[$commentColumn] = $comments;
        }
        DB::table($table)->where('id', $id)->update($row);
    }

    // ------------------------------------------------------------------ apply

    public static function apply(array $defs): array
    {
        $statusSelect = fn (array $options, string $default) => F::field('status', 'Status', 'select', ['options' => $options, 'default' => $default]);

        // ---------------------------------------------------------------- users & staff
        $roleLabel = "coalesce((select coalesce(r.label, r.name) from model_has_roles m join roles r on r.id = m.role_id where m.model_id = t.id and m.model_type like '%User' limit 1), initcap(t.type))";
        $defs['users']['fields']['role'] = F::expr($roleLabel);
        $defs['staff']['fields']['role'] = F::expr($roleLabel);
        // every role the account holds besides its home role (comma list, editable multiselect)
        $extraRoles = "coalesce((select string_agg(r.name, ', ' order by r.name) from model_has_roles m join roles r on r.id = m.role_id where m.model_id = t.id and m.model_type like '%User' and r.name <> t.type), '')";
        $hasProfile = "case when exists(select 1 from employees e where e.user_id = t.id) then 'Yes' else 'No' end";
        $scopeReady = SchemaCache::hasColumn('users', 'access_scope');
        foreach (['users', 'staff'] as $key) {
            $defs[$key]['fields']['additionalRoles'] = F::expr($extraRoles, null, true);
            $defs[$key]['fields']['alsoEmployee'] = F::expr($hasProfile, null, true);
            if ($scopeReady) {
                // data scope inside the company (AccessScope): who this account's HR rights cover
                $levelCase = "case t.access_scope" . implode('', array_map(fn ($k, $l) => " when '{$k}' then '{$l}'", array_keys(AccessScope::LEVELS), AccessScope::LEVELS)) . " else '" . AccessScope::SAME_AS_ROLE . "' end";
                $defs[$key]['fields']['accessScope'] = F::expr($levelCase, null, true);
                $vals = AccessScope::roleReady() ? 't.access_values' : 'null';
                $in = fn (string $level, string $legacy) => "(t.access_scope = '{$level}' and coalesce({$vals}, {$legacy}) is not null and %s::text in (select json_array_elements_text(coalesce({$vals}, {$legacy})::json)))";
                $defs[$key]['fields']['accessBranches'] = F::expr("(select string_agg(b.name, ', ' order by b.name) from branches b where " . sprintf($in('branch', 't.access_branch_ids'), 'b.id') . ')', null, true);
                $defs[$key]['fields']['accessDepartments'] = F::expr("(select string_agg(d.name, ', ' order by d.name) from departments d where " . sprintf($in('department', 't.access_department_ids'), 'd.id') . ')', null, true);
                if (AccessScope::roleReady()) {
                    $defs[$key]['fields']['accessLegalEntities'] = F::expr("(select string_agg(x.name, ', ' order by x.name) from legal_entities x where " . sprintf($in('legal_entity', 'null'), 'x.id') . ')', null, true);
                    $defs[$key]['fields']['accessBusinessUnits'] = F::expr("(select string_agg(x.name, ', ' order by x.name) from business_units x where " . sprintf($in('business_unit', 'null'), 'x.id') . ')', null, true);
                    $defs[$key]['fields']['accessEmployees'] = F::expr("(select string_agg(x.name, ', ' order by x.name) from users x where " . sprintf($in('employees', 'null'), 'x.id') . ')', null, true);
                    $defs[$key]['fields']['accessLocations'] = F::expr("(case when t.access_scope = 'location' and t.access_values is not null then (select string_agg(v, ', ' order by v) from json_array_elements_text(t.access_values::json) v) end)", null, true);
                }
            }
            // Form Fields page: company-specific labels / required / disabled + custom fields
            $defs[$key]['formConfig'] = [
                'labels' => ['name' => 'Name', 'email' => 'Email', 'role' => 'Primary role', 'additionalRoles' => 'Additional roles',
                    'alsoEmployee' => 'Also an employee', 'accessScope' => 'Data access level', 'accessBranches' => 'Branches in scope',
                    'accessDepartments' => 'Departments in scope', 'accessLegalEntities' => 'Legal entities in scope', 'accessBusinessUnits' => 'Business units in scope',
                    'accessLocations' => 'Locations in scope', 'accessEmployees' => 'Employees in scope'],
                'locked' => ['name', 'email', 'role'],
                'required' => ['name', 'email', 'role'],
                'extra' => ['role' => 'Primary role'],
            ];
        }

        $roleChoices = fn (ModuleEngine $e) => self::companyRoles($e)
            ->map(fn ($r) => ['value' => $r->name, 'label' => $r->label ?: $r->name])->values()->all();

        $userForm = [
            F::field('name', 'Name', 'text', ['required' => true]),
            F::field('email', 'Email', 'email', ['required' => true]),
            F::field('role', 'Primary role', 'select', [
                'required' => true,
                'options' => fn (ModuleEngine $e) => self::companyRoles($e)->map(fn ($r) => $r->label ?: $r->name)->all(),
                'help' => 'The account\'s home role. Extra roles are added below and do not replace it.',
            ]),
            F::field('additionalRoles', 'Additional roles', 'multiselect', [
                'options' => $roleChoices,
                'help' => 'Roles this person may switch to without signing in again. Each keeps its own permissions while it is active.',
            ]),
            F::field('alsoEmployee', 'Also an employee', 'switch', [
                'help' => 'Creates the linked employee profile (clock in/out, leave) and adds the Employee role. Turning this off never deletes an existing profile — use "Unlink employee profile" for that.',
            ]),
            F::field('department', 'Department', 'text', ['options' => self::labels('departments'), 'showIf' => ['alsoEmployee' => 'Yes']]),
            F::field('designation', 'Designation', 'text', ['options' => self::labels('designations'), 'showIf' => ['alsoEmployee' => 'Yes']]),
            F::field('location', 'Branch', 'text', ['options' => self::labels('branches'), 'showIf' => ['alsoEmployee' => 'Yes']]),
            F::field('shift', 'Shift', 'select', ['options' => self::labels('shifts'), 'showIf' => ['alsoEmployee' => 'Yes']]),
            F::field('attendancePolicy', 'Attendance policy', 'select', ['options' => self::labels('attendance_policies'), 'showIf' => ['alsoEmployee' => 'Yes']]),
            F::field('employeeCode', 'Employee ID', 'text', ['showIf' => ['alsoEmployee' => 'Yes'], 'help' => 'Leave blank to generate one.']),
            F::field('joined', 'Date of joining', 'date', ['showIf' => ['alsoEmployee' => 'Yes']]),
            F::field('password', 'Password', 'password', ['required' => 'create', 'mode' => 'create', 'help' => 'Must follow the company password policy (Security settings). Use "Reset password" later to change it.']),
            $statusSelect(['Active', 'Inactive'], 'Active'),
        ];
        if ($scopeReady) {
            array_splice($userForm, count($userForm) - 2, 0, [
                F::field('accessScope', 'Data access level', 'select', [
                    'options' => array_merge([AccessScope::SAME_AS_ROLE], array_values(AccessScope::LEVELS)), 'default' => AccessScope::SAME_AS_ROLE,
                    'help' => 'Whose records this account\'s permissions cover. "Same as role" follows the level set on the role (Roles & Permissions). Company owners always see everything.',
                ]),
                F::field('accessLegalEntities', 'Legal entities in scope', 'multiselect', ['options' => fn (ModuleEngine $e) => AccessScope::options($e->ctx, 'legal_entity'), 'showIf' => ['accessScope' => AccessScope::LEVELS['legal_entity']]]),
                F::field('accessBusinessUnits', 'Business units in scope', 'multiselect', ['options' => fn (ModuleEngine $e) => AccessScope::options($e->ctx, 'business_unit'), 'showIf' => ['accessScope' => AccessScope::LEVELS['business_unit']]]),
                F::field('accessBranches', 'Branches in scope', 'multiselect', ['options' => fn (ModuleEngine $e) => AccessScope::options($e->ctx, 'branch'), 'showIf' => ['accessScope' => AccessScope::LEVELS['branch']]]),
                F::field('accessDepartments', 'Departments in scope', 'multiselect', ['options' => fn (ModuleEngine $e) => AccessScope::options($e->ctx, 'department'), 'showIf' => ['accessScope' => AccessScope::LEVELS['department']]]),
                F::field('accessLocations', 'Locations in scope', 'multiselect', ['options' => fn (ModuleEngine $e) => AccessScope::options($e->ctx, 'location'), 'showIf' => ['accessScope' => AccessScope::LEVELS['location']]]),
                F::field('accessEmployees', 'Employees in scope', 'multiselect', ['options' => fn (ModuleEngine $e) => AccessScope::options($e->ctx, 'employees'), 'showIf' => ['accessScope' => AccessScope::LEVELS['employees']]]),
            ]);
        }
        $userCreate = function (array $input, ModuleEngine $e): int {
            self::assertPlanLimit($e, 'users');
            $email = trim((string) ($input['email'] ?? ''));
            if (trim((string) ($input['name'] ?? '')) === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['email' => 'A name and a valid email are required.']);
            }
            if (DB::table('users')->whereRaw('lower(email) = lower(?)', [$email])->exists()) {
                throw ValidationException::withMessages(['email' => "A user with email {$email} already exists."]);
            }
            if (mb_strlen(trim((string) $input['name'])) > 255 || mb_strlen($email) > 255) {
                throw ValidationException::withMessages(['name' => 'Name and email must be at most 255 characters.']);
            }
            if (trim((string) ($input['password'] ?? '')) === '') {
                throw ValidationException::withMessages(['password' => 'Password is required.']);
            }
            PasswordPolicy::assert((string) $input['password'], $e->ctx->companyId);
            $scope = self::scopeColumns($e, $input);
            $role = self::resolveRole($e, (string) ($input['role'] ?? 'Employee'));
            self::assertCanGrant($e, $role);
            $user = new User();
            $user->name = trim((string) $input['name']);
            $user->email = $email;
            $user->password = Hash::make((string) $input['password']);
            $user->type = $role->name;
            $user->lang = $e->ctx->user->lang ?? 'en';
            $user->status = F::normalize((string) ($input['status'] ?? 'active')) === 'inactive' ? 'inactive' : 'active';
            $user->created_by = $e->ctx->companyId ?? $e->ctx->user->id;
            foreach ($scope as $column => $value) {
                $user->{$column} = $value;
            }
            if (Schema::hasColumn('users', 'password_changed_at')) {
                $user->password_changed_at = now();
            }
            $user->save();
            // additive assignment: assignRole() never removes the role that is already there
            $user->assignRole($role);
            if (Schema::hasColumn('users', 'active_role')) {
                DB::table('users')->where('id', $user->id)->update(['active_role' => $role->name]);
            }
            if ($extra = self::wantedRoleNames($input)) {
                self::syncExtraRoles($e, $user, implode(', ', $extra));
            }
            if (self::wantsEmployee($input)) {
                self::linkEmployeeProfile($e, $user, $input);
            }

            return $user->id;
        };
        $userUpdate = function (int $id, array $input, ModuleEngine $e): void {
            self::guardAccount($e, $id);
            $row = self::scopeColumns($e, $input, $id);
            if ($row && $id === $e->ctx->user->id && ! $e->ctx->isSuperAdmin() && $e->ctx->tier !== 'company') {
                throw ValidationException::withMessages(['accessScope' => 'You cannot change your own access scope.']);
            }
            if (! empty($input['name'])) {
                $row['name'] = trim((string) $input['name']);
            }
            if (! empty($input['email'])) {
                $email = trim((string) $input['email']);
                if (DB::table('users')->whereRaw('lower(email) = lower(?)', [$email])->where('id', '!=', $id)->exists()) {
                    throw ValidationException::withMessages(['email' => "A user with email {$email} already exists."]);
                }
                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages(['email' => 'Enter a valid email address.']);
                }
                $row['email'] = $email;
            }
            if (! empty($input['status'])) {
                $row['status'] = F::normalize((string) $input['status']) === 'inactive' ? 'inactive' : 'active';
                if ($row['status'] === 'inactive' && $id === $e->ctx->user->id) {
                    throw ValidationException::withMessages(['status' => 'You cannot deactivate your own account.']);
                }
            }
            $model = User::find($id);
            if (! empty($input['role']) && $model) {
                $role = self::resolveRole($e, (string) $input['role']);
                self::assertCanGrant($e, $role);
                $row['type'] = $role->name;
                // add the new home role, keep every other assigned role
                $model->assignRole($role);
            }
            if ($row) {
                DB::table('users')->where('id', $id)->update($row + ['updated_at' => now()]);
            }
            if (($row['status'] ?? null) === 'inactive') {
                self::revokeTokens($id); // a deactivated account is signed out everywhere
            }
            AccessScope::flush();
            if (isset($row['type']) && Schema::hasColumn('users', 'active_role')) {
                // a session must never point at a role the account no longer holds
                $active = DB::table('users')->where('id', $id)->value('active_role');
                if ($active && ! DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')
                    ->where('m.model_id', $id)->where('m.model_type', 'like', '%User')->where('r.name', $active)->exists()) {
                    DB::table('users')->where('id', $id)->update(['active_role' => $row['type']]);
                }
            }
            if ($model) {
                if (array_key_exists('additionalRoles', $input)) {
                    self::syncExtraRoles($e, $model->fresh(), (string) $input['additionalRoles']);
                }
                if (self::wantsEmployee($input)) {
                    self::linkEmployeeProfile($e, $model->fresh() ?? $model, $input);
                }
            }
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        };
        $accountActions = [
            'resetPassword' => [
                'label' => 'Reset password', 'icon' => 'key', 'admin' => true,
                'fields' => [F::field('password', 'New password', 'password', ['required' => true, 'help' => 'Must follow the company password policy.'])],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $userId = $e->table() === 'employees' ? (int) DB::table('employees')->where('id', $id)->value('user_id') : $id;
                    self::guardAccount($e, $userId);
                    PasswordPolicy::assert((string) ($input['password'] ?? ''), $e->ctx->companyId);
                    DB::table('users')->where('id', $userId)->update(['password' => Hash::make((string) $input['password']), 'updated_at' => now()]
                        + (Schema::hasColumn('users', 'password_changed_at') ? ['password_changed_at' => now()] : []));
                    self::revokeTokens($userId);

                    return 'Password changed. Their open sessions were signed out.';
                },
            ],
            'toggleLogin' => [
                'label' => 'Enable / disable login', 'icon' => 'power', 'admin' => true, 'confirm' => 'Change whether this person can sign in?',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $userId = $e->table() === 'employees' ? (int) DB::table('employees')->where('id', $id)->value('user_id') : $id;
                    if ($userId === $e->ctx->user->id) {
                        throw ValidationException::withMessages(['_' => 'You cannot disable your own login.']);
                    }
                    self::guardAccount($e, $userId);
                    $status = DB::table('users')->where('id', $userId)->value('status') === 'active' ? 'inactive' : 'active';
                    DB::table('users')->where('id', $userId)->update(['status' => $status, 'updated_at' => now()]);
                    if ($status === 'inactive') {
                        self::revokeTokens($userId);
                    }

                    return $status === 'active' ? 'Login enabled' : 'Login disabled';
                },
            ],
        ];
        // Safe unlink: removing an employee profile is explicit, confirmed and refuses to run
        // while attendance/leave/payroll history still points at it.
        $unlinkEmployee = [
            'unlinkEmployee' => [
                'label' => 'Unlink employee profile', 'icon' => 'x', 'tone' => 'danger', 'admin' => true,
                'confirm' => 'Remove the employee profile linked to this account? The user account and their roles stay.',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $profile = DB::table('employees')->where('user_id', $id)->first();
                    if (! $profile) {
                        throw ValidationException::withMessages(['_' => 'This user has no employee profile.']);
                    }
                    $dependents = 0;
                    foreach (['attendance_records', 'leave_applications', 'leave_balances', 'wfh_application',
                        'attendance_regularizations', 'time_entries', 'employee_salaries', 'payroll_entries', 'payslips'] as $table) {
                        if (Schema::hasTable($table) && Schema::hasColumn($table, 'employee_id')) {
                            $dependents += DB::table($table)->where('employee_id', $id)->count();
                        }
                    }
                    if ($dependents > 0) {
                        throw ValidationException::withMessages([
                            '_' => "This profile still has {$dependents} attendance/leave/payroll record(s). Deactivate the account instead of unlinking it.",
                        ]);
                    }
                    DB::table('employees')->where('id', $profile->id)->delete();
                    $user = User::find($id);
                    if ($user && $user->hasRole('employee')) {
                        $user->removeRole('employee');
                    }
                    if (Schema::hasColumn('users', 'active_role')
                        && DB::table('users')->where('id', $id)->value('active_role') === 'employee') {
                        DB::table('users')->where('id', $id)->update(['active_role' => DB::table('users')->where('id', $id)->value('type')]);
                    }
                    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

                    return 'Employee profile unlinked — the account and its other roles were kept.';
                },
            ],
        ];
        $signOut = [
            'signOut' => [
                'label' => 'Sign out everywhere', 'icon' => 'log-out', 'admin' => true,
                'confirm' => 'End every open session of this person? They must sign in again.',
                'visible' => fn (array $row, ModuleEngine $e) => (int) $row['id'] !== $e->ctx->user->id,
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    self::guardAccount($e, $id);
                    $count = DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $id)->count();
                    self::revokeTokens($id);

                    return "Signed out of {$count} session" . ($count === 1 ? '' : 's') . '.';
                },
            ],
        ];
        $userDelete = $defs['users']['delete'] ?? null;
        foreach (['users', 'staff'] as $key) {
            $defs[$key]['form'] = $userForm;
            $defs[$key]['create'] = $userCreate;
            $defs[$key]['update'] = $userUpdate;
            $defs[$key]['rowActions'] = $accountActions + $signOut + $unlinkEmployee;
            if ($userDelete) {
                $defs[$key]['delete'] = function (int $id, ModuleEngine $e) use ($userDelete) {
                    self::guardAccount($e, $id);
                    $userDelete($id, $e);
                };
            }
        }

        // ---------------------------------------------------------------- employees (full profile)
        foreach (ModuleRegistry::EMPLOYEE_COLUMNS as $key => $column) {
            $defs['employees']['fields'][$key] = F::col($column);
        }
        $defs['employees']['fields']['shift'] = F::ref('shifts', 'shift_id', 'r.name', false);
        $defs['employees']['fields']['attendancePolicy'] = F::ref('attendance_policies', 'attendance_policy_id', 'r.name', false);
        $defs['employees']['form'] = [
            F::field('account', 'Link existing user account', 'select', [
                'mode' => 'create',
                'options' => function (ModuleEngine $e) {
                    return DB::table('users')
                        ->whereIn('id', $e->ctx->companyUserIds)
                        ->whereNotIn('type', ['superadmin', 'company'])
                        ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('employees as e')->whereColumn('e.user_id', 'users.id'))
                        ->orderBy('name')->limit(500)->pluck('name')->all();
                },
                'help' => 'Optional. Reuse an existing account (for example an HR user who is also an employee) instead of creating a new one.',
            ]),
            F::field('name', 'Full name', 'text', ['required' => true]),
            F::field('email', 'Email', 'email', ['required' => true]),
            F::field('password', 'Password', 'password', ['mode' => 'create', 'help' => 'Optional. Blank = a random password; set one later with "Reset password".']),
            F::field('department', 'Department', 'text', ['required' => true, 'options' => self::labels('departments'), 'help' => 'Pick one or type a new department.']),
            F::field('designation', 'Designation', 'text', ['required' => true, 'options' => self::labels('designations')]),
            F::field('location', 'Branch', 'text', ['options' => self::labels('branches')]),
            F::field('shift', 'Shift', 'select', ['options' => self::labels('shifts')]),
            F::field('attendancePolicy', 'Attendance policy', 'select', ['options' => self::labels('attendance_policies')]),
            F::field('joined', 'Date of joining', 'date'),
            F::field('employmentType', 'Employment type', 'select', ['options' => ['Full time', 'Part time', 'Contract', 'Intern', 'Probation'], 'default' => 'Full time']),
            F::field('phone', 'Phone', 'tel'),
            F::field('gender', 'Gender', 'select', ['options' => ['Male', 'Female', 'Other']]),
            F::field('dateOfBirth', 'Date of birth', 'date'),
            F::field('address1', 'Address line 1', 'text'),
            F::field('address2', 'Address line 2', 'text'),
            F::field('city', 'City', 'text'),
            F::field('state', 'State', 'text'),
            F::field('country', 'Country', 'text'),
            F::field('postalCode', 'Postal code', 'text'),
            F::field('emergencyName', 'Emergency contact name', 'text'),
            F::field('emergencyRelation', 'Emergency contact relationship', 'text'),
            F::field('emergencyPhone', 'Emergency contact number', 'tel'),
            F::field('bankName', 'Bank name', 'text'),
            F::field('accountHolder', 'Account holder', 'text'),
            F::field('accountNumber', 'Account number', 'text'),
            F::field('bankCode', 'Bank code (IFSC / SWIFT)', 'text'),
            F::field('bankBranch', 'Bank branch', 'text'),
            F::field('taxId', 'Tax payer ID (PAN)', 'text'),
            $statusSelect(['Active', 'On Leave', 'Probation', 'Inactive'], 'Active'),
        ];
        $defs['employees']['rowActions'] = $accountActions;

        // ---------------------------------------------------------------- leave & attendance approvals
        $defs['leave']['statusLocked'] = true;
        $defs['leave']['fields']['managerComments'] = F::col('manager_comments');
        $defs['leave']['rowActions'] = self::approvalActions(
            function (int $id, array $input, ModuleEngine $e) {
                $leave = \App\Models\LeaveApplication::findOrFail($id);
                $balance = \App\Models\LeaveBalance::where('employee_id', $leave->employee_id)
                    ->where('leave_type_id', $leave->leave_type_id)->where('year', now()->year)->first();
                // the leave policy may allow the balance to go negative (LeaveEngine)
                $negative = LeaveEngine::ready() ? LeaveEngine::negativeLimit((int) $leave->employee_id, (int) $leave->leave_type_id) : 0;
                if ($balance && (float) $leave->total_days > 0 && (float) $balance->remaining_days + $negative < (float) $leave->total_days) {
                    throw ValidationException::withMessages(['_' => "Cannot approve: insufficient leave balance. Available {$balance->remaining_days} days, requested {$leave->total_days}."]);
                }
                $leave->update(['status' => 'approved', 'manager_comments' => $input['comments'] ?? null, 'approved_by' => auth()->id(), 'approved_at' => now()]);
                $dayType = (string) (DB::table('leave_applications')->where('id', $id)->value('day_type') ?? 'full');
                $message = self::applyApprovedLeave($leave, $dayType);
                self::notifyLeaveDecision($e, $leave, 'leave.approved');

                return $message;
            },
            function (int $id, array $input, ModuleEngine $e) {
                self::decide('leave_applications', $id, 'rejected', $input['comments'] ?? null);
                $leave = \App\Models\LeaveApplication::find($id);
                if ($leave) {
                    self::notifyLeaveDecision($e, $leave, 'leave.rejected');
                }

                return 'Leave rejected';
            },
            'Pending', 'Manager comments', 'leave_applications',
        );

        $defs['wfh']['statusLocked'] = true;
        $defs['wfh']['fields']['managerComments'] = F::col('manager_comments');
        $defs['wfh']['rowActions'] = self::approvalActions(
            function (int $id, array $input) {
                $app = \App\Models\WFHApplication::findOrFail($id);
                $app->update(['status' => 'approved', 'manager_comments' => $input['comments'] ?? null, 'approved_by' => auth()->id(), 'approved_at' => now()]);
                $app->refresh()->createAttendanceRecords();

                return 'WFH approved — attendance marked as WFH';
            },
            function (int $id, array $input) {
                $app = \App\Models\WFHApplication::findOrFail($id);
                $app->update(['status' => 'rejected', 'manager_comments' => $input['comments'] ?? null, 'approved_by' => auth()->id(), 'approved_at' => now()]);
                $app->refresh()->removeAttendanceRecords();

                return 'WFH rejected';
            },
            'Pending', 'Manager comments', 'wfh_application',
        );

        $defs['attendanceRegularizations']['statusLocked'] = true;
        $defs['attendanceRegularizations']['rowActions'] = self::approvalActions(
            function (int $id, array $input) {
                $reg = \App\Models\AttendanceRegularization::findOrFail($id);
                $reg->update(['status' => 'approved', 'manager_comments' => $input['comments'] ?? null, 'approved_by' => auth()->id(), 'approved_at' => now()]);
                $reg->applyToAttendanceRecord();

                return 'Regularization approved — attendance record corrected';
            },
            function (int $id, array $input) {
                self::decide('attendance_regularizations', $id, 'rejected', $input['comments'] ?? null);

                return 'Regularization rejected';
            },
            'Pending', 'Manager comments', 'attendance_regularizations',
        );

        $defs['timeEntries']['statusLocked'] = true;
        $defs['timeEntries']['rowActions'] = self::approvalActions(
            fn (int $id, array $input) => tap('Time entry approved', fn () => self::decide('time_entries', $id, 'approved', $input['comments'] ?? null)),
            fn (int $id, array $input) => tap('Time entry rejected', fn () => self::decide('time_entries', $id, 'rejected', $input['comments'] ?? null)),
            'Pending', 'Manager comments', 'time_entries',
        );

        $defs['leaveBalances']['fields']['carriedForward'] = F::num('carried_forward');
        $defs['leaveBalances']['fields']['adjustment'] = F::num('manual_adjustment');
        $defs['leaveBalances']['fields']['adjustmentReason'] = F::col('adjustment_reason');
        $defs['leaveBalances']['rowActions'] = [
            'adjust' => [
                'label' => 'Adjust balance', 'icon' => 'arrow-up-circle', 'admin' => true,
                'fields' => [
                    F::field('adjustment', 'Manual adjustment (days, can be negative)', 'number', ['required' => true]),
                    F::field('reason', 'Reason', 'textarea', ['required' => true]),
                ],
                'handle' => function (int $id, array $input) {
                    $balance = \App\Models\LeaveBalance::findOrFail($id);
                    $balance->manual_adjustment = (float) $input['adjustment'];
                    $balance->adjustment_reason = (string) $input['reason'];
                    $balance->calculateRemainingDays();
                    $balance->save();

                    return "Balance adjusted — {$balance->remaining_days} days remaining";
                },
            ],
        ];

        // ---------------------------------------------------------------- lifecycle
        $defs['transfers']['statusLocked'] = true;
        $defs['transfers']['fields']['toDepartment'] = F::ref('departments', 'to_department_id');
        $defs['transfers']['fields']['toDesignation'] = F::ref('designations', 'to_designation_id');
        $defs['transfers']['rowActions'] = self::approvalActions(
            function (int $id, array $input) {
                $t = DB::table('employee_transfers')->find($id);
                self::decide('employee_transfers', $id, 'approved', $input['comments'] ?? null, 'notes');
                $changes = array_filter(['branch_id' => $t->to_branch_id, 'department_id' => $t->to_department_id, 'designation_id' => $t->to_designation_id]);
                if ($changes) {
                    DB::table('employees')->where('user_id', $t->employee_id)->update($changes + ['updated_at' => now()]);
                }

                return 'Transfer approved — the employee record was updated';
            },
            fn (int $id, array $input) => tap('Transfer rejected', fn () => self::decide('employee_transfers', $id, 'rejected', $input['comments'] ?? null, 'notes')),
            'Pending', 'Notes',
        );

        $defs['promotions']['statusLocked'] = true;
        $defs['promotions']['rowActions'] = self::approvalActions(
            function (int $id) {
                $p = DB::table('promotions')->find($id);
                DB::table('promotions')->where('id', $id)->update(['status' => 'approved', 'updated_at' => now()]);
                if ($p->designation_id) {
                    DB::table('employees')->where('user_id', $p->employee_id)->update(['designation_id' => $p->designation_id, 'updated_at' => now()]);
                }

                return 'Promotion approved — the employee now has the new designation';
            },
            function (int $id) {
                DB::table('promotions')->where('id', $id)->update(['status' => 'rejected', 'updated_at' => now()]);

                return 'Promotion rejected';
            },
            'Pending', 'Notes (not stored)',
        );

        $defs['complaints']['fields']['deadline'] = F::date('resolution_deadline');
        $defs['complaints']['fields']['resolution'] = F::col('resolution_action');
        $defs['complaints']['rowActions'] = [
            'assign' => [
                'label' => 'Assign investigator', 'icon' => 'arrow-up-circle', 'admin' => true,
                'visible' => fn (array $row) => in_array($row['status'], ['Submitted', 'Under Investigation'], true),
                'fields' => [
                    F::field('assignee', 'Assign to', 'select', ['required' => true, 'options' => self::people()]),
                    F::field('deadline', 'Resolution deadline', 'date'),
                ],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $userId = $e->resolveUser((string) $input['assignee'], 'assignee');
                    $current = DB::table('complaints')->where('id', $id)->value('status');
                    DB::table('complaints')->where('id', $id)->update(array_filter([
                        'assigned_to' => $userId,
                        'resolution_deadline' => $input['deadline'] ?? null,
                        'status' => $current === 'submitted' ? 'under investigation' : null,
                        'updated_at' => now(),
                    ]));

                    return "Assigned to {$input['assignee']}";
                },
            ],
            'resolve' => [
                'label' => 'Resolve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true,
                'visible' => fn (array $row) => ! in_array($row['status'], ['Resolved', 'Dismissed'], true),
                'fields' => [
                    F::field('outcome', 'Outcome', 'select', ['required' => true, 'options' => ['Resolved', 'Dismissed'], 'default' => 'Resolved']),
                    F::field('investigationNotes', 'Investigation notes', 'textarea', ['required' => true]),
                    F::field('resolutionAction', 'Resolution action', 'textarea', ['required' => true]),
                    F::field('resolutionDate', 'Resolution date', 'date', ['required' => true]),
                    F::field('followUpAction', 'Follow-up action', 'textarea'),
                    F::field('followUpDate', 'Follow-up date', 'date'),
                ],
                'handle' => function (int $id, array $input) {
                    DB::table('complaints')->where('id', $id)->update([
                        'status' => F::normalize((string) $input['outcome']) === 'dismissed' ? 'dismissed' : 'resolved',
                        'investigation_notes' => $input['investigationNotes'], 'resolution_action' => $input['resolutionAction'],
                        'resolution_date' => $input['resolutionDate'], 'follow_up_action' => $input['followUpAction'] ?? null,
                        'follow_up_date' => ($input['followUpDate'] ?? '') ?: null, 'updated_at' => now(),
                    ]);

                    return 'Complaint ' . strtolower((string) $input['outcome']);
                },
            ],
        ];

        $defs['contractRenewals']['statusLocked'] = true;
        $renewal = self::approvalActions(
            function (int $id, array $input) {
                DB::table('contract_renewals')->where('id', $id)->update(['status' => 'Approved', 'approved_by' => auth()->id(), 'approved_at' => now(), 'approval_notes' => $input['comments'] ?? null, 'updated_at' => now()]);

                return 'Renewal approved — use "Process" to apply it to the contract';
            },
            function (int $id, array $input) {
                DB::table('contract_renewals')->where('id', $id)->update(['status' => 'Rejected', 'approved_by' => auth()->id(), 'approved_at' => now(), 'approval_notes' => $input['comments'] ?? null, 'updated_at' => now()]);

                return 'Renewal rejected';
            },
            'Pending', 'Approval notes',
        );
        $renewal['process'] = [
            'label' => 'Process renewal', 'icon' => 'arrow-up-circle', 'tone' => 'primary', 'admin' => true,
            'confirm' => 'Apply the new end date, salary and terms to the contract?',
            'visible' => fn (array $row) => $row['status'] === 'Approved',
            'handle' => function (int $id) {
                $r = DB::table('contract_renewals')->find($id);
                DB::table('employee_contracts')->where('id', $r->contract_id)->update([
                    'end_date' => $r->new_end_date, 'basic_salary' => $r->new_basic_salary, 'allowances' => $r->new_allowances,
                    'benefits' => $r->new_benefits, 'terms_conditions' => $r->new_terms_conditions, 'status' => 'Renewed', 'updated_at' => now(),
                ]);
                DB::table('contract_renewals')->where('id', $id)->update(['status' => 'Processed', 'updated_at' => now()]);

                return 'Renewal processed — contract updated';
            },
        ];
        $defs['contractRenewals']['rowActions'] = $renewal;

        // ---------------------------------------------------------------- assets
        $defs['assets']['rowActions'] = [
            'assign' => [
                'label' => 'Assign', 'icon' => 'arrow-up-circle', 'admin' => true,
                'visible' => fn (array $row) => $row['status'] === 'Available',
                'fields' => [
                    F::field('employee', 'Employee', 'select', ['required' => true, 'options' => self::people()]),
                    F::field('checkoutDate', 'Checkout date', 'date', ['required' => true]),
                    F::field('expectedReturn', 'Expected return', 'date'),
                    F::field('condition', 'Condition', 'select', ['options' => ['New', 'Good', 'Fair', 'Poor'], 'default' => 'Good']),
                    F::field('notes', 'Notes', 'textarea'),
                ],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $employee = $e->resolveUser((string) $input['employee'], 'employee');
                    DB::table('asset_assignments')->insert($e->autofill('asset_assignments', [
                        'asset_id' => $id, 'employee_id' => $employee, 'checkout_date' => $input['checkoutDate'],
                        'expected_return_date' => ($input['expectedReturn'] ?? '') ?: null,
                        'checkout_condition' => strtolower((string) ($input['condition'] ?? 'good')),
                        'notes' => $input['notes'] ?? null, 'assigned_by' => auth()->id(),
                    ]));
                    DB::table('assets')->where('id', $id)->update(['status' => 'assigned', 'updated_at' => now()]);

                    return "Assigned to {$input['employee']}";
                },
            ],
            'return' => [
                'label' => 'Return', 'icon' => 'check', 'admin' => true,
                'visible' => fn (array $row) => $row['status'] === 'Assigned',
                'fields' => [
                    F::field('checkinDate', 'Return date', 'date', ['required' => true]),
                    F::field('condition', 'Condition', 'select', ['options' => ['New', 'Good', 'Fair', 'Poor'], 'default' => 'Good']),
                    F::field('notes', 'Return notes', 'textarea'),
                ],
                'handle' => function (int $id, array $input) {
                    $assignment = DB::table('asset_assignments')->where('asset_id', $id)->whereNull('checkin_date')->orderByDesc('id')->first();
                    $condition = strtolower((string) ($input['condition'] ?? 'good'));
                    if ($assignment) {
                        DB::table('asset_assignments')->where('id', $assignment->id)->update([
                            'checkin_date' => $input['checkinDate'], 'checkin_condition' => $condition,
                            'notes' => trim(($assignment->notes ?? '') . "\n\nReturn notes: " . (($input['notes'] ?? '') ?: 'No notes provided.')),
                            'received_by' => auth()->id(), 'updated_at' => now(),
                        ]);
                    }
                    DB::table('assets')->where('id', $id)->update(['status' => 'available', 'condition' => $condition, 'updated_at' => now()]);

                    return 'Asset returned';
                },
            ],
            'maintenance' => [
                'label' => 'Schedule maintenance', 'icon' => 'power', 'admin' => true,
                'visible' => fn (array $row) => $row['status'] !== 'Disposed',
                'fields' => [
                    F::field('type', 'Maintenance type', 'text', ['required' => true]),
                    F::field('startDate', 'Start date', 'date', ['required' => true]),
                    F::field('endDate', 'End date', 'date'),
                    F::field('cost', 'Cost', 'money'),
                    F::field('supplier', 'Supplier', 'text'),
                    F::field('details', 'Details', 'textarea'),
                ],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    DB::table('asset_maintenances')->insert($e->autofill('asset_maintenances', [
                        'asset_id' => $id, 'maintenance_type' => $input['type'], 'start_date' => $input['startDate'],
                        'end_date' => ($input['endDate'] ?? '') ?: null, 'cost' => is_numeric($input['cost'] ?? null) ? (float) $input['cost'] : null,
                        'status' => 'scheduled', 'details' => $input['details'] ?? null, 'supplier' => $input['supplier'] ?? null,
                    ]));
                    if ($input['startDate'] <= now()->toDateString()) {
                        DB::table('assets')->where('id', $id)->update(['status' => 'under_maintenance', 'updated_at' => now()]);
                    }

                    return 'Maintenance scheduled';
                },
            ],
        ];

        // ---------------------------------------------------------------- recruitment & documents
        $defs['jobPostings']['rowActions'] = [
            'publish' => [
                'label' => 'Publish', 'icon' => 'check', 'tone' => 'primary', 'admin' => true,
                'visible' => fn (array $row) => $row['status'] !== 'Published',
                'handle' => fn (int $id) => tap('Job posting published', fn () => DB::table('job_postings')->where('id', $id)->update(['status' => 'Published', 'is_published' => true, 'publish_date' => now(), 'updated_at' => now()])),
            ],
            'unpublish' => [
                'label' => 'Unpublish', 'icon' => 'x', 'admin' => true,
                'visible' => fn (array $row) => $row['status'] === 'Published',
                'handle' => fn (int $id) => tap('Job posting unpublished', fn () => DB::table('job_postings')->where('id', $id)->update(['status' => 'Draft', 'is_published' => false, 'updated_at' => now()])),
            ],
        ];

        $defs['documentAcknowledgments']['rowActions'] = [
            'acknowledge' => [
                'label' => 'Acknowledge', 'icon' => 'check', 'tone' => 'primary',
                'visible' => fn (array $row, ModuleEngine $e) => in_array($row['status'], ['Pending', 'Overdue'], true)
                    && ($e->ctx->isTenantAdmin() || $row['employee'] === $e->ctx->user->name),
                'fields' => [F::field('note', 'Note (optional)', 'textarea')],
                'handle' => function (int $id, array $input) {
                    DB::table('document_acknowledgments')->where('id', $id)->update([
                        'status' => 'Acknowledged', 'acknowledged_at' => now(), 'acknowledgment_note' => $input['note'] ?? null,
                        'ip_address' => request()->ip(), 'user_agent' => substr((string) request()->userAgent(), 0, 255), 'updated_at' => now(),
                    ]);

                    return 'Document acknowledged';
                },
            ],
        ];

        // ---------------------------------------------------------------- payroll
        $defs['employeeSalaries']['fields']['components'] = F::expr(
            "(select string_agg(c.name, ', ' order by c.name) from salary_components c where c.id::text in (select jsonb_array_elements_text(coalesce(t.components::jsonb, '[]'::jsonb))))"
        );
        $defs['employeeSalaries']['form'] = [
            F::field('employee', 'Employee', 'select', ['required' => true, 'options' => self::people()]),
            F::field('gross', 'Basic salary', 'money', ['required' => true]),
            F::field('components', 'Salary components', 'multiselect', ['options' => self::labels('salary_components'), 'help' => 'Earnings and deductions applied on payroll.']),
            F::field('band', 'Notes', 'textarea'),
            $statusSelect(['Active', 'Inactive'], 'Active'),
        ];
        $defs['employeeSalaries']['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e) {
            if (array_key_exists('components', $input)) {
                $names = array_filter(array_map('trim', explode(',', (string) $input['components'])));
                $q = DB::table('salary_components as r');
                $e->applyTenantScope($q, 'salary_components', 'r');
                $ids = $names ? $q->whereIn('r.name', $names)->pluck('r.id')->map(fn ($v) => (int) $v)->all() : [];
                $row['components'] = json_encode($ids);
            }
            if ($creating) {
                $row['calculation_status'] = 'pending';
            }

            return $row;
        };

        $defs['payrollRuns']['statusLocked'] = true;
        $defs['payrollRuns']['fields']['payslips'] = F::expr('(select count(*) from payslips p join payroll_entries pe on pe.id = p.payroll_entry_id where pe.payroll_run_id = t.id)', 'int');
        $defs['payrollRuns']['form'] = [
            F::field('period', 'Title', 'text', ['required' => true, 'placeholder' => 'Payroll November 2026']),
            F::field('periodStart', 'Pay period start', 'date', ['required' => true]),
            F::field('periodEnd', 'Pay period end', 'date', ['required' => true]),
            F::field('payDate', 'Pay date', 'date', ['required' => true]),
        ];
        $defs['payrollRuns']['rowActions'] = [
            'process' => [
                'label' => 'Process payroll', 'icon' => 'arrow-up-circle', 'tone' => 'primary', 'admin' => true,
                'confirm' => 'Calculate salaries for every employee with an active salary, from attendance in this period?',
                'visible' => fn (array $row) => $row['status'] === 'Draft',
                'handle' => function (int $id) {
                    $run = \App\Models\PayrollRun::findOrFail($id);
                    $run->processPayroll();
                    $run->refresh();

                    return "Payroll processed for {$run->employee_count} employee(s)";
                },
            ],
            'generatePayslips' => [
                'label' => 'Generate payslips', 'icon' => 'check', 'admin' => true,
                'visible' => fn (array $row) => $row['status'] === 'Completed',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $made = 0;
                    $failed = [];
                    foreach (\App\Models\PayrollEntry::where('payroll_run_id', $id)->with('payrollRun')->get() as $entry) {
                        if (\App\Models\Payslip::where('payroll_entry_id', $entry->id)->exists()) {
                            continue;
                        }
                        $payslip = \App\Models\Payslip::create([
                            'payroll_entry_id' => $entry->id, 'employee_id' => $entry->employee_id,
                            'payslip_number' => \App\Models\Payslip::generatePayslipNumber($entry->employee_id, $entry->payrollRun->pay_date),
                            'pay_period_start' => $entry->payrollRun->pay_period_start, 'pay_period_end' => $entry->payrollRun->pay_period_end,
                            'pay_date' => $entry->payrollRun->pay_date, 'status' => 'generated', 'created_by' => auth()->id(),
                        ]);
                        try {
                            $payslip->generatePDF();
                        } catch (\Throwable $pdfError) {
                            $failed[] = $payslip->payslip_number;
                            report($pdfError);
                        }
                        try {
                            app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser(
                                (int) $entry->employee_id,
                                'payroll.payslip_ready',
                                [
                                    'from' => \Illuminate\Support\Carbon::parse($entry->payrollRun->pay_period_start)->format('F Y'),
                                    'to' => \Illuminate\Support\Carbon::parse($entry->payrollRun->pay_period_end)->format('d M Y'),
                                    'url' => url('/pay'),
                                ],
                                ['email', 'sms']
                            );
                        } catch (\Throwable $notifyError) {
                            report($notifyError);
                        }
                        $made++;
                    }

                    return $made === 0 ? 'All payslips already exist' : "{$made} payslip(s) generated" . ($failed ? ' (' . count($failed) . ' PDF(s) will be created on download)' : '');
                },
            ],
        ];

        $defs['payroll']['rowActions'] = [
            'download' => [
                'label' => 'Download PDF', 'icon' => 'download', 'ability' => 'read',
                'handle' => fn (int $id) => ['message' => 'Preparing payslip…', 'data' => ['download' => "/payslips/{$id}/download"]],
            ],
            'markSent' => [
                'label' => 'Mark as sent', 'icon' => 'check', 'admin' => true,
                'visible' => fn (array $row) => $row['status'] === 'Generated',
                'handle' => fn (int $id) => tap('Payslip marked as sent', fn () => DB::table('payslips')->where('id', $id)->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()])),
            ],
        ];

        // ---------------------------------------------------------------- webhooks (old Settings → Webhooks)
        $defs['webhooks'] = [
            'title' => 'Webhooks', 'table' => 'webhooks', 'self' => null, 'employee' => 'hidden',
            'scope' => function ($q, ModuleEngine $e) {
                if (! $e->ctx->isSuperAdmin()) {
                    $q->where('t.user_id', $e->ctx->companyId);
                } else {
                    $q->where('t.user_id', $e->ctx->user->id);
                }
            },
            'fields' => [
                'module' => F::col('module'),
                'method' => F::col('method'),
                'url' => F::col('url'),
                'created' => F::expr('t.created_at::date', 'date'),
            ],
            'status' => F::statusConst('Active'),
            'form' => [
                F::field('module', 'Event', 'select', ['required' => true, 'options' => ['New User', 'New Appointment']]),
                F::field('method', 'HTTP method', 'select', ['required' => true, 'options' => ['POST', 'GET'], 'default' => 'POST']),
                F::field('url', 'URL', 'text', ['required' => true, 'placeholder' => 'https://example.com/hooks/hrms']),
            ],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                if (isset($row['url']) && ! filter_var($row['url'], FILTER_VALIDATE_URL)) {
                    throw ValidationException::withMessages(['url' => 'Enter a valid URL (https://…).']);
                }
                if ($creating) {
                    $row['user_id'] = $e->ctx->companyId ?? $e->ctx->user->id;
                }

                return $row;
            },
        ];

        // ---------------------------------------------------------------- permissions per row action
        // HR / Manager / custom roles need these (old routes' `permission:` middleware); the
        // company owner always passes. See ModuleEngine::actionAllowed().
        $actionPermissions = [
            'users' => ['resetPassword' => 'reset-password-users', 'toggleLogin' => 'toggle-status-users', 'signOut' => 'edit-users'],
            'staff' => ['resetPassword' => 'reset-password-users', 'toggleLogin' => 'toggle-status-users', 'signOut' => 'edit-users'],
            'employees' => ['resetPassword' => 'edit-employees', 'toggleLogin' => 'edit-employees'],
            'leave' => ['approve' => 'approve-leave-applications', 'reject' => 'reject-leave-applications'],
            'wfh' => ['approve' => 'approve-wfh-applications', 'reject' => 'reject-wfh-applications'],
            'attendanceRegularizations' => ['approve' => 'approve-attendance-regularizations', 'reject' => 'reject-attendance-regularizations'],
            'timeEntries' => ['approve' => 'approve-time-entries', 'reject' => 'reject-time-entries'],
            'leaveBalances' => ['adjust' => 'adjust-leave-balances'],
            'transfers' => ['approve' => 'approve-employee-transfers', 'reject' => 'reject-employee-transfers'],
            'promotions' => ['approve' => 'approve-promotions', 'reject' => 'reject-promotions'],
            'complaints' => ['assign' => 'assign-complaints', 'resolve' => 'resolve-complaints'],
            'contractRenewals' => ['approve' => 'approve-contract-renewals', 'reject' => 'reject-contract-renewals', 'process' => 'approve-contract-renewals'],
            'assets' => ['assign' => 'assign-assets', 'return' => 'assign-assets', 'maintenance' => 'manage-asset-maintenance'],
            'jobPostings' => ['publish' => 'publish-job-postings', 'unpublish' => 'publish-job-postings'],
            'documentAcknowledgments' => ['acknowledge' => 'acknowledge-document-acknowledgments'],
            'payrollRuns' => ['process' => 'process-payroll-runs', 'generatePayslips' => 'create-payslips'],
            'payroll' => ['download' => 'download-payslips', 'markSent' => 'send-payslips'],
        ];
        foreach ($actionPermissions as $module => $map) {
            foreach ($map as $action => $permission) {
                if (isset($defs[$module]['rowActions'][$action])) {
                    $defs[$module]['rowActions'][$action]['permission'] = $permission;
                }
            }
        }

        return $defs;
    }
}
