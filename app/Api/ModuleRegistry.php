<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * One definition per module key of the React SPA (client/src/features/modules/registry/*).
 * Keys of `fields` are the SPA field keys; values are F::* specs.
 *
 * Definition keys:
 *   title, table, fields, status        – required
 *   actions      – subset of read/create/update/delete the module supports (default: all)
 *   platform     – true for super-admin modules; `tenantActions` lists what company users may do
 *   employee     – 'hidden' hides the module from employee-tier users
 *   selfService  – employees may create (and edit/delete their own) rows
 *   self         – column linking a row to its employee (default employee_id when it FKs users)
 *   scope        – 'tenant' (default), 'global', or Closure($query, ModuleEngine)
 *   join         – Closure($query, ModuleEngine) adding joins (aliases other than `t`)
 *   derive       – Closure(array $row, array $input, bool $creating, ModuleEngine, ?int $id): array
 *   afterSave    – Closure(int $id, array $input, bool $creating, ModuleEngine)
 *   create/update/delete – full custom handlers
 */
class ModuleRegistry
{
    private static ?array $defs = null;

    /** SPA key → employees column for the extended employee profile. */
    public const EMPLOYEE_COLUMNS = [
        'gender' => 'gender', 'dateOfBirth' => 'date_of_birth',
        'address1' => 'address_line_1', 'address2' => 'address_line_2', 'city' => 'city', 'state' => 'state',
        'country' => 'country', 'postalCode' => 'postal_code',
        'emergencyName' => 'emergency_contact_name', 'emergencyRelation' => 'emergency_contact_relationship',
        'emergencyPhone' => 'emergency_contact_number',
        'bankName' => 'bank_name', 'accountHolder' => 'account_holder_name', 'accountNumber' => 'account_number',
        'bankCode' => 'bank_identifier_code', 'bankBranch' => 'bank_branch', 'taxId' => 'tax_payer_id',
    ];

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function all(): array
    {
        return self::$defs ??= self::build();
    }

    /** Simple reference table (name / code / description / status). */
    private static function ref(string $title, string $table, array $overrides = []): array
    {
        $status = SchemaCache::hasColumn($table, 'status')
            ? F::statusCol('status', SchemaCache::enum($table, 'status') ? null : ['active', 'inactive'])
            : (SchemaCache::hasColumn($table, 'is_active') ? F::statusBool('is_active') : F::statusConst('Active'));

        return array_replace([
            'title' => $title,
            'table' => $table,
            'fields' => [
                'name' => SchemaCache::hasColumn($table, 'name') ? F::col('name') : F::none(),
                'code' => SchemaCache::hasColumn($table, 'code') ? F::col('code') : F::none(),
                'description' => F::col(SchemaCache::hasColumn($table, 'description') ? 'description' : 'notes'),
            ],
            // reference data must not repeat inside one tenant
            'unique' => SchemaCache::hasColumn($table, 'name') ? [['name']] : [],
            'status' => $status,
        ], $overrides);
    }

    private static function splitName(string $full): array
    {
        $parts = preg_split('/\s+/', trim($full), 2);

        return ['first_name' => $parts[0] ?: 'Unknown', 'last_name' => $parts[1] ?? '-'];
    }

    private static function employeeName(string $fkSql): string
    {
        return "(select u.name from users u where u.id = {$fkSql})";
    }

    private static function build(): array
    {
        $APPROVAL = ['pending', 'approved', 'rejected'];
        $ACTIVE = ['active', 'inactive'];
        $planNames = fn () => DB::table('plans')->orderBy('price')->pluck('name')->all();
        $onOff = fn ($value) => in_array(F::normalize((string) $value), ['yes', 'true', '1', 'on', 'active', 'enabled'], true);

        // ---------- users table helpers (users / staff / companies)
        $roleMap = ['Company Admin' => 'company', 'HR' => 'hr', 'Manager' => 'manager', 'Employee' => 'employee', 'Super Admin' => 'superadmin'];

        $userCreate = function (string $defaultType) use ($roleMap) {
            return function (array $input, ModuleEngine $e) use ($defaultType, $roleMap): int {
                $email = trim((string) ($input['email'] ?? ''));
                $name = trim((string) ($input['name'] ?? ''));
                if ($name === '' || $email === '') {
                    throw ValidationException::withMessages(['email' => 'Name and email are required.']);
                }
                if (DB::table('users')->whereRaw('lower(email) = lower(?)', [$email])->exists()) {
                    throw ValidationException::withMessages(['email' => "A user with email {$email} already exists."]);
                }
                $type = $roleMap[$input['role'] ?? ''] ?? $defaultType;
                if ($type === 'superadmin' || ($type === 'company' && ! $e->ctx->isSuperAdmin())) {
                    $type = $defaultType;
                }
                $user = new User();
                $user->name = $name;
                $user->email = $email;
                if (! empty($input['password'])) {
                    PasswordPolicy::assert((string) $input['password'], $e->ctx->companyId);
                }
                $user->password = Hash::make((string) (empty($input['password']) ? Str::random(16) : $input['password']));
                $user->type = $type;
                $user->lang = $e->ctx->user->lang ?? 'en';
                $user->status = isset($input['status']) ? strtolower((string) $input['status']) : 'active';
                $user->created_by = $type === 'company' ? $e->ctx->user->id : $e->ctx->companyId;
                if ($type === 'company') {
                    $plan = DB::table('plans')->where('is_default', true)->first();
                    if ($plan) {
                        $user->plan_id = $plan->id;
                        $user->plan_expire_date = $plan->duration === 'yearly' ? now()->addYear() : now()->addMonth();
                        $user->plan_is_active = 1;
                    }
                }
                $user->save();
                if ($type === 'company') {
                    defaultRoleAndSetting($user);
                } elseif ($role = TenantRoles::find($e->ctx, $type)) { // never another company's role
                    $user->assignRole($role);
                }

                return $user->id;
            };
        };

        $userUpdate = function (int $id, array $input, ModuleEngine $e) use ($roleMap): void {
            $row = [];
            if (! empty($input['name'])) {
                $row['name'] = trim((string) $input['name']);
            }
            if (! empty($input['email'])) {
                $email = trim((string) $input['email']);
                if (DB::table('users')->whereRaw('lower(email) = lower(?)', [$email])->where('id', '!=', $id)->exists()) {
                    throw ValidationException::withMessages(['email' => "A user with email {$email} already exists."]);
                }
                $row['email'] = $email;
            }
            if (! empty($input['status'])) {
                $row['status'] = strtolower((string) $input['status']);
            }
            if (! empty($input['role']) && isset($roleMap[$input['role']])) {
                $type = $roleMap[$input['role']];
                if ($type !== 'superadmin' && ($type !== 'company' || $e->ctx->isSuperAdmin())) {
                    $row['type'] = $type;
                    $model = User::find($id);
                    $role = Role::where('name', $type)
                        ->where(fn ($q) => $q->whereNull('created_by')->orWhereIn('created_by', $e->ctx->companyUserIds))
                        ->first();
                    if ($model && $role) {
                        // multi-role: add the chosen role, keep the ones already assigned
                        $model->assignRole($role);
                    }
                }
            }
            if ($row) {
                $row['updated_at'] = now();
                DB::table('users')->where('id', $id)->update($row);
            }
        };

        $userDelete = function (int $id, ModuleEngine $e): void {
            if ($id === $e->ctx->user->id) {
                throw ValidationException::withMessages(['id' => 'You cannot delete your own account.']);
            }
            DB::table('employees')->where('user_id', $id)->delete();
            User::find($id)?->delete();
        };

        $tenantUsers = function ($q, ModuleEngine $e) {
            if (! $e->ctx->isSuperAdmin()) {
                $companyId = $e->ctx->companyId;
                // the owner company row itself has no created_by, so include it explicitly
                $q->where(fn ($w) => $w->where('t.id', $companyId)->orWhere('t.created_by', $companyId));
            }
        };

        $userStatus = F::statusCol('status', ['active', 'inactive', 'suspended']);

        // ---------- employees (users + employees join)
        $employeeWrite = function (?int $id, array $input, ModuleEngine $e) use ($userCreate, $userUpdate): int {
            $empRow = [];
            $map = [
                'department' => F::ref('departments', 'department_id'),
                'designation' => F::ref('designations', 'designation_id'),
                'location' => F::ref('branches', 'branch_id'),
                'shift' => F::ref('shifts', 'shift_id', 'r.name', false),
                'attendancePolicy' => F::ref('attendance_policies', 'attendance_policy_id', 'r.name', false),
            ];
            foreach ($map as $key => $spec) {
                if (array_key_exists($key, $input) && ! $e->blank($input[$key])) {
                    $empRow[$spec['fk']] = $e->resolveRef($spec, (string) $input[$key], $key);
                }
            }
            if (array_key_exists('joined', $input)) {
                $empRow['date_of_joining'] = $e->convert('employees', 'date_of_joining', $input['joined'], 'joined');
            }
            if (array_key_exists('phone', $input)) {
                $empRow['phone'] = $e->blank($input['phone']) ? null : (string) $input['phone'];
            }
            if (array_key_exists('employmentType', $input)) {
                $empRow['employment_type'] = $e->blank($input['employmentType']) ? 'Full time' : (string) $input['employmentType'];
            } else {
                $empRow['employment_type'] = 'Full time';
            }
            // personal, address, emergency-contact and bank details (old employee form)
            foreach (self::EMPLOYEE_COLUMNS as $key => $column) {
                if (array_key_exists($key, $input)) {
                    $empRow[$column] = $e->convert('employees', $column, $input[$key], $key);
                }
            }
            $userInput = array_intersect_key($input, array_flip(['name', 'email', 'password']));
            if (! empty($input['status'])) {
                $userInput['status'] = str_replace(' ', '_', strtolower((string) $input['status']));
            }

            if ($id === null) {
                CompanyFeatures::assertPlanLimit($e, 'employees');
                $missing = [];
                if ($e->blank($input['department'] ?? null)) {
                    $missing['department'] = 'Department is required.';
                }
                if ($e->blank($input['designation'] ?? null)) {
                    $missing['designation'] = 'Designation is required.';
                }
                if ($missing) {
                    throw ValidationException::withMessages($missing);
                }
                // "Link existing user account": reuse the account instead of creating a new one
                $accountId = null;
                if (! $e->blank($input['account'] ?? null)) {
                    $accountId = $e->resolveUser((string) $input['account'], 'account');
                    if (DB::table('employees')->where('user_id', $accountId)->exists()) {
                        throw ValidationException::withMessages(['account' => 'That user already has an employee profile.']);
                    }
                    if (DB::table('users')->where('id', $accountId)->whereIn('type', ['superadmin', 'company'])->exists()) {
                        throw ValidationException::withMessages(['account' => 'The company owner account cannot be linked as an employee.']);
                    }
                }
                if ($accountId) {
                    $userId = $accountId;
                    $linked = User::find($accountId);
                    $employeeRole = TenantRoles::find($e->ctx, 'employee');
                    if ($linked && $employeeRole && ! $linked->hasRole('employee')) {
                        // additive: the person's HR/Manager role is preserved
                        $linked->assignRole($employeeRole);
                    }
                } else {
                    $userId = $userCreate('employee')($userInput + ['role' => 'Employee'], $e);
                }
                // numbering series: company / legal entity / business unit / branch / department / category
                // (legacy EMP{id}-0001 without one); codes are never reused (Phase 2)
                $code = EmployeeCode::next($e->ctx, $empRow['branch_id'] ?? null, $empRow['department_id'] ?? null, [
                    'business_unit_id' => $empRow['business_unit_id'] ?? null,
                    'employment_type' => $empRow['employment_type'] ?? null,
                ]);
                $empRow += ['user_id' => $userId, 'employee_id' => $code];
                $newId = (int) DB::table('employees')->insertGetId($e->autofill('employees', $empRow));
                EmployeeCode::attach($code, $newId);

                return $newId;
            }

            $userId = (int) DB::table('employees')->where('id', $id)->value('user_id');
            if (! empty($userInput['password'])) {
                PasswordPolicy::assert((string) $userInput['password'], $e->ctx->companyId);
                DB::table('users')->where('id', $userId)->update(['password' => Hash::make((string) $userInput['password'])]
                    + (AccessScope::ready() ? ['password_changed_at' => now()] : []));
            }
            unset($userInput['password']);
            $userUpdate($userId, $userInput, $e);
            if ($empRow) {
                $empRow['updated_at'] = now();
                DB::table('employees')->where('id', $id)->update($empRow);
            }

            return $id;
        };

        // ---------- shared derives
        $sameEndDate = fn (string $start, string $end, ?string $daysKey = null) => function (array $row, array $input) use ($start, $end, $daysKey) {
            if (isset($row[$start]) && empty($row[$end])) {
                $days = $daysKey && is_numeric($input[$daysKey] ?? null) ? max(1, (int) ceil((float) $input[$daysKey])) : 1;
                $row[$end] = date('Y-m-d', strtotime($row[$start] . ' +' . ($days - 1) . ' days'));
            }

            return $row;
        };

        $defs = [
            // ================================================================ People
            'users' => [
                'title' => 'Users', 'table' => 'users', 'self' => null, 'employee' => 'hidden',
                'scope' => $tenantUsers,
                'fields' => [
                    'name' => F::col('name'),
                    'email' => F::col('email'),
                    'role' => F::expr("case t.type when 'superadmin' then 'Super Admin' when 'company' then 'Company Admin' when 'hr' then 'HR' when 'manager' then 'Manager' else 'Employee' end"),
                    'phone' => F::expr('(select e.phone from employees e where e.user_id = t.id limit 1)'),
                    'lastLogin' => F::expr('coalesce(t.last_login_at::date, (select to_timestamp(max(s.last_activity))::date from sessions s where s.user_id = t.id))', 'date'),
                ],
                'status' => $userStatus,
                'create' => $userCreate('employee'), 'update' => $userUpdate, 'delete' => $userDelete,
            ],
            'staff' => [
                'title' => 'Staff', 'table' => 'users', 'self' => null, 'employee' => 'hidden',
                'scope' => function ($q, ModuleEngine $e) use ($tenantUsers) {
                    $tenantUsers($q, $e);
                    $q->whereIn('t.type', ['hr', 'manager']);
                },
                'fields' => [
                    'name' => F::col('name'),
                    'department' => F::expr('(select d.name from employees e join departments d on d.id = e.department_id where e.user_id = t.id limit 1)'),
                    'designation' => F::expr("coalesce((select g.name from employees e join designations g on g.id = e.designation_id where e.user_id = t.id limit 1), initcap(t.type))"),
                    'email' => F::col('email'),
                    'phone' => F::expr('(select e.phone from employees e where e.user_id = t.id limit 1)'),
                    'joined' => F::expr('t.created_at::date', 'date'),
                ],
                'status' => $userStatus,
                'create' => fn (array $input, ModuleEngine $e) => $userCreate('hr')($input + ['role' => 'HR'], $e),
                'update' => $userUpdate, 'delete' => $userDelete,
            ],
            'employees' => [
                'title' => 'Employees', 'table' => 'employees', 'self' => 'user_id',
                'join' => fn ($q) => $q->join('users as u', 'u.id', '=', 't.user_id'),
                'fields' => [
                    'name' => F::col('u.name'),
                    'department' => F::ref('departments', 'department_id'),
                    'designation' => F::ref('designations', 'designation_id'),
                    'location' => F::ref('branches', 'branch_id'),
                    'joined' => F::date('date_of_joining'),
                    'email' => F::col('u.email'),
                    'phone' => F::col('phone'),
                    'manager' => F::none(),
                    'employmentType' => F::col('employment_type'),
                    'salaryBand' => F::expr('(select s.basic_salary from employee_salaries s where s.employee_id = t.user_id and s.is_active order by s.id desc limit 1)', 'number'),
                    'employeeCode' => F::col('employee_id'),
                ],
                'status' => F::statusCol('u.status', ['active', 'on_leave', 'probation', 'inactive']),
                'create' => fn (array $input, ModuleEngine $e) => $employeeWrite(null, $input, $e),
                'update' => fn (int $id, array $input, ModuleEngine $e) => $employeeWrite($id, $input, $e),
                'delete' => function (int $id, ModuleEngine $e) use ($userDelete) {
                    $userId = (int) DB::table('employees')->where('id', $id)->value('user_id');
                    DB::table('employees')->where('id', $id)->delete();
                    if ($userId) {
                        $userDelete($userId, $e);
                    }
                },
            ],

            // ================================================================ Organization
            'branches' => self::ref('Branches', 'branches', ['fields' => [
                'name' => F::col('name'), 'code' => F::col('zip_code'), 'description' => F::col('address'),
            ]]),
            'departments' => self::ref('Departments', 'departments'),
            'designations' => self::ref('Designations', 'designations'),
            'documentTypes' => self::ref('Document Types', 'document_types'),
            'holidays' => [
                'title' => 'Holidays', 'table' => 'holidays',
                'fields' => [
                    'name' => F::col('name'),
                    'date' => F::date('start_date'),
                    'type' => F::col('category'),
                    'branch' => F::expr("coalesce((select string_agg(b.name, ', ') from holiday_branch hb join branches b on b.id = hb.branch_id where hb.holiday_id = t.id), 'All branches')"),
                    'description' => F::col('description'),
                ],
                'status' => F::statusExpr("case when t.end_date < current_date or (t.end_date is null and t.start_date < current_date) then 'Past' else 'Upcoming' end", ['Upcoming', 'Past']),
                'derive' => $sameEndDate('start_date', 'end_date'),
            ],
            'announcements' => [
                'title' => 'Announcements', 'table' => 'announcements',
                'fields' => [
                    'title' => F::col('title'),
                    'category' => F::col('category'),
                    'audience' => F::expr("case when t.is_company_wide then 'Everyone' else coalesce((select string_agg(d.name, ', ') from announcement_department ad join departments d on d.id = ad.department_id where ad.announcement_id = t.id), 'Selected') end"),
                    'publishedAt' => F::date('start_date'),
                    'body' => F::col('content'),
                ],
                'status' => F::statusExpr("case when t.start_date > current_date then 'Scheduled' when t.end_date < current_date then 'Archived' else 'Published' end", ['Published', 'Scheduled', 'Archived']),
                'derive' => function (array $row, array $input, bool $creating) {
                    if ($creating) {
                        $row['is_company_wide'] = ($input['audience'] ?? 'Everyone') === 'Everyone' || empty($input['audience']);
                        $row['description'] ??= Str::limit((string) ($row['content'] ?? ''), 180);
                    }

                    return $row;
                },
            ],

            // ================================================================ Lifecycle
            'awardTypes' => self::ref('Award Types', 'award_types'),
            'awards' => [
                'title' => 'Awards', 'table' => 'awards',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'award' => F::ref('award_types', 'award_type_id'),
                    'date' => F::date('award_date'),
                    'givenBy' => F::expr(self::employeeName('t.created_by')),
                    'gift' => F::col('gift'),
                    'value' => F::num('monetary_value'),
                    'description' => F::col('description'),
                ],
                'status' => F::statusConst('Published'),
            ],
            'promotions' => [
                'title' => 'Promotions', 'table' => 'promotions',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'fromDesignation' => F::col('previous_designation'),
                    'toDesignation' => F::ref('designations', 'designation_id'),
                    'effectiveDate' => F::date('effective_date'),
                    'salaryAdjustment' => F::num('salary_adjustment'),
                    'document' => F::col('document'),
                    'reason' => F::col('reason'),
                ],
                'status' => F::statusCol('status', $APPROVAL),
                'derive' => function (array $row, array $input, bool $creating) {
                    if ($creating && isset($row['effective_date'])) {
                        $row['promotion_date'] ??= $row['effective_date'];
                    }

                    return $row;
                },
            ],
            'resignations' => [
                'title' => 'Resignations', 'table' => 'resignations', 'selfService' => true,
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'resignationDate' => F::date('resignation_date'),
                    'lastDay' => F::date('last_working_day'),
                    'noticeDays' => F::col('notice_period'),
                    'reason' => F::col('reason'),
                ],
                'status' => F::statusCol('status', ['pending', 'approved', 'rejected', 'completed']),
            ],
            'terminations' => [
                'title' => 'Terminations', 'table' => 'terminations', 'employee' => 'hidden',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'type' => F::col('termination_type'),
                    'terminationDate' => F::date('termination_date'),
                    'settlement' => F::none(),
                    'reason' => F::col('reason'),
                ],
                'status' => F::statusCol('status', ['planned', 'in progress', 'completed']),
            ],
            'warnings' => [
                'title' => 'Warnings', 'table' => 'warnings',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'subject' => F::col('subject'),
                    'severity' => F::enum('severity', ['verbal', 'written', 'final']),
                    'issuedOn' => F::date('warning_date'),
                    'improvementPlan' => F::col('improvement_plan_goals'),
                ],
                'status' => F::statusCol('status', ['draft', 'issued', 'acknowledged', 'expired']),
            ],
            'transfers' => [
                'title' => 'Transfers', 'table' => 'employee_transfers',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'fromBranch' => F::ref('branches', 'from_branch_id'),
                    'toBranch' => F::ref('branches', 'to_branch_id'),
                    'effectiveDate' => F::date('effective_date'),
                    'reason' => F::col('reason'),
                ],
                'status' => F::statusCol('status', $APPROVAL),
                'derive' => function (array $row, array $input, bool $creating) {
                    if ($creating && isset($row['effective_date'])) {
                        $row['transfer_date'] ??= $row['effective_date'];
                    }

                    return $row;
                },
            ],
            'contractTypes' => self::ref('Contract Types', 'contract_types'),
            'employeeContracts' => [
                'title' => 'Employee Contracts', 'table' => 'employee_contracts',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'type' => F::ref('contract_types', 'contract_type_id'),
                    'startDate' => F::date('start_date'),
                    'endDate' => F::date('end_date'),
                    'salary' => F::num('basic_salary'),
                    'contractNumber' => F::col('contract_number'),
                ],
                'status' => F::statusCol(),
            ],
            'contractRenewals' => [
                'title' => 'Contract Renewals', 'table' => 'contract_renewals', 'self' => null,
                'scope' => function ($q, ModuleEngine $e) {
                    $e->applyTenantScope($q, 'contract_renewals', 't');
                    if ($e->ctx->isEmployee()) {
                        $q->whereExists(fn ($x) => $x->from('employee_contracts as c')->whereColumn('c.id', 't.contract_id')->where('c.employee_id', $e->ctx->user->id));
                    }
                },
                'fields' => [
                    'employee' => F::expr(self::employeeName('(select c.employee_id from employee_contracts c where c.id = t.contract_id)')),
                    'contract' => F::ref('employee_contracts', 'contract_id', 'r.contract_number', false),
                    'renewalDate' => F::date('new_start_date'),
                    'newEndDate' => F::date('new_end_date'),
                    'newSalary' => F::num('new_basic_salary'),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row, array $input, bool $creating) {
                    if ($creating && isset($row['contract_id'])) {
                        $c = DB::table('employee_contracts')->find($row['contract_id']);
                        $row['current_end_date'] ??= $c->end_date ?? now()->toDateString();
                        $row['new_basic_salary'] ??= $c->basic_salary ?? 0;
                    }

                    return $row;
                },
            ],
            'contractTemplates' => self::ref('Contract Templates', 'contract_templates'),

            // ================================================================ Attendance & leave
            'shifts' => [
                'title' => 'Shifts', 'table' => 'shifts',
                'fields' => [
                    'team' => F::col('description'),
                    'shift' => F::col('name'),
                    'hours' => F::expr("to_char(t.start_time, 'HH24:MI') || ' - ' || to_char(t.end_time, 'HH24:MI')"),
                    'staff' => F::expr('(select count(*) from employees e where e.shift_id = t.id)', 'int'),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row, array $input) {
                    if (! empty($input['hours']) && preg_match('/(\d{1,2}[:.]?\d{0,2}\s*[ap]?m?)\s*[-–to]+\s*(\d{1,2}[:.]?\d{0,2}\s*[ap]?m?)/i', (string) $input['hours'], $m)) {
                        $row['start_time'] = date('H:i:s', strtotime(str_replace('.', ':', $m[1])));
                        $row['end_time'] = date('H:i:s', strtotime(str_replace('.', ':', $m[2])));
                    }

                    return $row;
                },
            ],
            'attendancePolicies' => self::ref('Attendance Policies', 'attendance_policies'),
            'attendance' => [
                'title' => 'Attendance Records', 'table' => 'attendance_records',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'department' => F::expr('(select d.name from employees e join departments d on d.id = e.department_id where e.user_id = t.employee_id limit 1)'),
                    'date' => F::date('date'),
                    'checkIn' => F::time('clock_in'),
                    'checkOut' => F::time('clock_out'),
                    'hours' => F::num('total_hours'),
                    // read-only: the place name, else the GPS point captured at clock in
                    'location' => F::expr("coalesce(t.clock_in_location, case when t.clock_in_latitude is not null then concat(round(t.clock_in_latitude, 5), ', ', round(t.clock_in_longitude, 5)) end)"),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row) {
                    if (! empty($row['clock_in']) && ! empty($row['clock_out'])) {
                        $row['total_hours'] = round(max(0, strtotime($row['clock_out']) - strtotime($row['clock_in'])) / 3600, 2);
                    }

                    return $row;
                },
            ],
            'attendanceRegularizations' => [
                'title' => 'Regularizations', 'table' => 'attendance_regularizations', 'selfService' => true,
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'date' => F::date('date'),
                    'requestedIn' => F::time('requested_clock_in'),
                    'requestedOut' => F::time('requested_clock_out'),
                    'reason' => F::col('reason'),
                ],
                'status' => F::statusCol(),
                'lockAfterDecision' => true,
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                    LeaveRules::assertRegularization($row, $id, $e);
                    if ($creating) {
                        $emp = $row['employee_id'] ?? $e->ctx->user->id;
                        $date = $row['date'] ?? now()->toDateString();
                        $rec = DB::table('attendance_records')->where('employee_id', $emp)->where('date', $date)->first();
                        if (! $rec) {
                            $id = DB::table('attendance_records')->insertGetId($e->autofill('attendance_records', [
                                'employee_id' => $emp, 'date' => $date, 'status' => 'absent', 'is_absent' => true,
                            ]));
                            $rec = DB::table('attendance_records')->find($id);
                        }
                        $row['attendance_record_id'] = $rec->id;
                        $row['original_clock_in'] = $rec->clock_in;
                        $row['original_clock_out'] = $rec->clock_out;
                        $row['reason'] ??= '';
                    }

                    return $row;
                },
            ],
            'timeEntries' => [
                'title' => 'Time Entries', 'table' => 'time_entries', 'selfService' => true,
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'project' => F::col('project'),
                    'task' => F::col('description'),
                    'date' => F::date('date'),
                    'hours' => F::num('hours'),
                    'billable' => F::none(),
                ],
                'status' => F::statusCol(),
                'lockAfterDecision' => true,
            ],
            'leave' => [
                'title' => 'Leave Applications', 'table' => 'leave_applications', 'selfService' => true,
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'type' => F::ref('leave_types', 'leave_type_id'),
                    'dayType' => F::enum('day_type', LeaveRules::DAY_TYPES),
                    'from' => F::date('start_date'),
                    'to' => F::date('end_date'),
                    'startTime' => F::time('start_time'),
                    'endTime' => F::time('end_time'),
                    // computed from the dates and day type (weekends/holidays excluded, 0.5 for a half day)
                    'days' => F::expr('t.total_days', 'number'),
                    'reason' => F::col('reason'),
                ],
                'status' => F::statusCol(),
                'lockAfterDecision' => true,
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                    $row = LeaveRules::deriveLeave($row, $input, $creating, $e, $id);
                    if (isset($row['leave_type_id'])) {
                        $policy = DB::table('leave_policies')->where('leave_type_id', $row['leave_type_id'])->value('id');
                        if (! $policy) {
                            $policy = DB::table('leave_policies')->insertGetId($e->autofill('leave_policies', [
                                'name' => 'Default policy', 'leave_type_id' => $row['leave_type_id'], 'status' => 'active',
                            ]));
                        }
                        $row['leave_policy_id'] = $policy;
                    }
                    if ($creating) {
                        $row['reason'] ??= '';
                    }

                    return $row;
                },
            ],
            'leaveTypes' => self::ref('Leave Types', 'leave_types', ['fields' => [
                'name' => F::col('name'), 'code' => F::none(), 'description' => F::col('description'),
                'maxDays' => F::num('max_days_per_year'), 'paid' => F::bool('is_paid'),
            ]]),
            'leavePolicies' => self::ref('Leave Policies', 'leave_policies', ['fields' => [
                'name' => F::col('name'), 'code' => F::none(), 'description' => F::col('description'),
                'leaveType' => F::ref('leave_types', 'leave_type_id'),
            ]]),
            'wfh' => [
                'title' => 'WFH Applications', 'table' => 'wfh_application', 'selfService' => true,
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'date' => F::date('start_date'),
                    'to' => F::date('end_date'),
                    'days' => F::num('total_days'),
                    'reason' => F::col('reason'),
                ],
                'status' => F::statusCol(),
                'lockAfterDecision' => true,
                'derive' => fn (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) => LeaveRules::deriveWfh($row, $input, $creating, $e, $id),
            ],
            'leaveBalances' => [
                'title' => 'Leave Balances', 'table' => 'leave_balances',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'type' => F::ref('leave_types', 'leave_type_id'),
                    'year' => F::col('year', 'int'),
                    'allocated' => F::num('allocated_days'),
                    'used' => F::num('used_days'),
                    'remaining' => F::num('remaining_days'),
                ],
                'status' => F::statusConst('Active'),
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
                    $current = $id ? DB::table('leave_balances')->find($id) : null;
                    $alloc = $row['allocated_days'] ?? $current->allocated_days ?? 0;
                    $used = $row['used_days'] ?? $current->used_days ?? 0;
                    $row['remaining_days'] = (float) $alloc - (float) $used;
                    if (isset($row['leave_type_id'])) {
                        $row['leave_policy_id'] = DB::table('leave_policies')->where('leave_type_id', $row['leave_type_id'])->value('id')
                            ?? $e->ensureParent('leave_policies');
                    }
                    if ($creating) {
                        $row['year'] ??= (int) date('Y');
                    }

                    return $row;
                },
            ],

            // ================================================================ Payroll
            'salaryComponents' => [
                'title' => 'Salary Components', 'table' => 'salary_components', 'employee' => 'hidden',
                'fields' => [
                    'name' => F::col('name'),
                    'type' => F::col('type'),
                    'calc' => F::col('calculation_type'),
                    'value' => F::expr("case when t.calculation_type = 'percentage' then t.percentage_of_basic else t.default_amount end", 'number'),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
                    if (isset($input['value']) && is_numeric($input['value'])) {
                        $calc = $row['calculation_type'] ?? ($id ? DB::table('salary_components')->where('id', $id)->value('calculation_type') : 'fixed');
                        $row[$calc === 'percentage' ? 'percentage_of_basic' : 'default_amount'] = (float) $input['value'];
                    }

                    return $row;
                },
            ],
            'employeeSalaries' => [
                'title' => 'Employee Salaries', 'table' => 'employee_salaries', 'employee' => 'hidden',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'band' => F::col('notes'),
                    'gross' => F::num('basic_salary'),
                    'effectiveFrom' => F::expr('t.created_at::date', 'date'),
                ],
                'status' => F::statusBool('is_active'),
            ],
            'payrollRuns' => [
                'title' => 'Payroll Runs', 'table' => 'payroll_runs', 'employee' => 'hidden',
                'fields' => [
                    'period' => F::col('title'),
                    'month' => F::expr("to_char(t.pay_period_start, 'Mon YYYY')"),
                    'periodStart' => F::date('pay_period_start'),
                    'periodEnd' => F::date('pay_period_end'),
                    'payDate' => F::date('pay_date'),
                    'employees' => F::col('employee_count', 'int'),
                    'gross' => F::num('total_gross_pay'),
                    'net' => F::num('total_net_pay'),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row, array $input, bool $creating) {
                    if ($creating) {
                        $row['pay_period_start'] ??= now()->startOfMonth()->toDateString();
                        $row['pay_period_end'] ??= now()->endOfMonth()->toDateString();
                        $row['pay_date'] ??= now()->endOfMonth()->toDateString();
                    }

                    return $row;
                },
            ],
            'payroll' => [
                'title' => 'Payslips', 'table' => 'payslips', 'actions' => ['read', 'update', 'delete'],
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'month' => F::expr("to_char(t.pay_period_start, 'YYYY-MM')"),
                    'gross' => F::expr('(select p.gross_pay from payroll_entries p where p.id = t.payroll_entry_id)', 'number'),
                    'net' => F::expr('(select p.net_pay from payroll_entries p where p.id = t.payroll_entry_id)', 'number'),
                    'deductions' => F::expr('(select p.total_deductions from payroll_entries p where p.id = t.payroll_entry_id)', 'number'),
                    'payslipNumber' => F::col('payslip_number'),
                ],
                'status' => F::statusCol(),
            ],

            // ================================================================ Recruitment
            'recruitment' => [
                'title' => 'Candidates', 'table' => 'candidates', 'employee' => 'hidden',
                'fields' => [
                    'name' => F::expr("trim(t.first_name || ' ' || t.last_name)"),
                    'role' => F::col('current_position'),
                    'stage' => F::expr("t.status"),
                    'experience' => F::ranged('experience_years', 0, 80, true),
                    'source' => F::ref('candidate_sources', 'source_id'),
                    'email' => F::col('email'),
                    'phone' => F::col('phone'),
                ],
                // the display name is computed, but the form must still capture it
                'form' => [
                    F::field('name', 'Full name', 'text', ['required' => 'create']),
                    F::field('email', 'Email', 'email'),
                    F::field('phone', 'Phone', 'text'),
                    F::field('role', 'Current position', 'text'),
                    F::field('experience', 'Experience (years)', 'number'),
                    F::field('source', 'Source', 'select', ['options' => fn (ModuleEngine $e) => $e->optionValues('source')]),
                    F::field('stage', 'Stage', 'select', ['options' => fn (ModuleEngine $e) => $e->statusValues()]),
                    F::field('status', 'Status', 'select', ['options' => fn (ModuleEngine $e) => $e->statusValues()]),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row, array $input, bool $creating) {
                    if (! empty($input['name'])) {
                        $row += self::splitName((string) $input['name']);
                    }
                    if (! empty($input['stage']) && empty($input['status'])) {
                        $row['status'] = F::matchValue((string) $input['stage'], SchemaCache::enum('candidates', 'status') ?? []) ?? ($row['status'] ?? null);
                    }
                    if ($creating) {
                        $row['email'] ??= '';
                        $row['application_date'] ??= now()->toDateString();
                    }

                    return $row;
                },
            ],
            'jobRequisitions' => [
                'title' => 'Job Requisitions', 'table' => 'job_requisitions', 'employee' => 'hidden',
                'fields' => [
                    'title' => F::col('title'),
                    'department' => F::ref('departments', 'department_id'),
                    'location' => F::none(),
                    'category' => F::ref('job_categories', 'job_category_id'),
                    'openings' => F::col('positions_count', 'int'),
                    'budget' => F::num('budget_max'),
                    'priority' => F::enum('priority', ['Low', 'Medium', 'High']),
                ],
                'status' => F::statusCol('status', ['Draft', 'Pending', 'Approved', 'Rejected', 'Closed', 'On Hold']),
            ],
            'jobPostings' => [
                'title' => 'Job Postings', 'table' => 'job_postings', 'employee' => 'hidden',
                'fields' => [
                    'title' => F::col('title'),
                    'category' => F::ref('departments', 'department_id'),
                    'location' => F::ref('job_locations', 'location_id'),
                    'type' => F::ref('job_types', 'job_type_id'),
                    'applicants' => F::expr('(select count(*) from recruitment_applications a where a.job_posting_id = t.id and a.deleted_at is null)', 'int'),
                    'closes' => F::date('application_deadline'),
                    'description' => F::col('description'),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row, array $input, bool $creating) {
                    if (isset($row['status'])) {
                        $row['is_published'] = $row['status'] === 'Published';
                    }

                    return $row;
                },
            ],
            'jobCategories' => self::ref('Job Categories', 'job_categories'),
            'jobTypes' => self::ref('Job Types', 'job_types'),
            'jobLocations' => self::ref('Job Locations', 'job_locations', ['fields' => [
                'name' => F::col('name'), 'code' => F::col('city'), 'description' => F::col('address'),
            ]]),
            'candidateSources' => self::ref('Candidate Sources', 'candidate_sources'),
            'applications' => [
                'title' => 'Applications', 'table' => 'recruitment_applications', 'employee' => 'hidden', 'self' => null,
                'fields' => [
                    'candidate' => F::ref('candidate_profiles', 'candidate_profile_id', "trim(r.first_name || ' ' || r.last_name)") + [
                        'make' => fn (string $v) => self::splitName($v) + ['email' => ''],
                    ],
                    'posting' => F::ref('job_postings', 'job_posting_id', 'r.title', false),
                    'appliedOn' => F::date('applied_at'),
                    'stage' => F::expr('(select s.name from pipeline_stages s where s.id = t.current_stage_id)'),
                    'rating' => F::ranged('overall_score', 0, 100),
                ],
                'status' => F::statusCol('status', ['Applied', 'Screening', 'Interview', 'Offer', 'Hired', 'Rejected', 'Withdrawn']),
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                    if ($creating) {
                        $row['applied_at'] ??= now()->toDateString();
                        // default pipeline + first stage so the application is usable in the board
                        $row['pipeline_id'] ??= DB::table('hiring_pipelines')->whereIn('created_by', $e->ctx->companyUserIds)->orderBy('id')->value('id');
                        $row['current_stage_id'] ??= $row['pipeline_id']
                            ? DB::table('pipeline_stages')->where('pipeline_id', $row['pipeline_id'])->orderBy('sort_order')->value('id')
                            : null;
                    }
                    if (($row['status'] ?? null) === 'Hired' && empty($row['hired_at'])) {
                        $row['hired_at'] = now();
                    }

                    return $row;
                },
            ],
            'pipelines' => self::ref('Pipelines', 'hiring_pipelines'),
            'campusDrives' => [
                'title' => 'Campus Drives', 'table' => 'campus_drives', 'employee' => 'hidden',
                'fields' => [
                    'college' => F::ref('recruitment_colleges', 'college_id'),
                    'role' => F::col('title'),
                    'date' => F::date('drive_date'),
                    'candidates' => F::expr('(select count(*) from recruitment_applications a where a.campus_drive_id = t.id)', 'int'),
                    'hired' => F::expr("(select count(*) from recruitment_applications a where a.campus_drive_id = t.id and a.status = 'Hired')", 'int'),
                    'venue' => F::col('venue'),
                ],
                'status' => F::statusCol('status', ['draft', 'published', 'registration_open', 'registration_closed', 'completed', 'cancelled']),
            ],
            'colleges' => self::ref('Colleges', 'recruitment_colleges'),
            'interviewTypes' => self::ref('Interview Types', 'interview_types'),
            'interviewRounds' => [
                'title' => 'Interview Rounds', 'table' => 'interview_rounds', 'employee' => 'hidden',
                'fields' => [
                    'name' => F::col('name'),
                    'type' => F::col('stage_type'),
                    'order' => F::col('sequence_number', 'int'),
                    'job' => F::ref('job_postings', 'job_id', 'r.title', false),
                    'duration' => F::none(),
                ],
                'status' => F::statusCol('status', $ACTIVE),
                'derive' => function (array $row, array $input, bool $creating) {
                    if ($creating) {
                        $row['sequence_number'] ??= 1;
                    }

                    return $row;
                },
            ],
            'interviews' => [
                'title' => 'Interviews', 'table' => 'interviews', 'employee' => 'hidden',
                'fields' => [
                    'candidate' => F::ref('candidates', 'candidate_id', "trim(r.first_name || ' ' || r.last_name)") + [
                        'make' => fn (string $v) => self::splitName($v) + ['email' => '', 'application_date' => now()->toDateString()],
                    ],
                    'round' => F::ref('interview_rounds', 'round_id', 'r.name', false),
                    'interviewer' => F::expr("(select string_agg(u.name, ', ') from users u where u.id::text in (select jsonb_array_elements_text(coalesce(t.interviewers::jsonb, '[]'::jsonb))))"),
                    'date' => F::date('scheduled_date'),
                    'time' => F::time('scheduled_time'),
                    'mode' => F::col('mode'),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                    if (! empty($input['interviewer'])) {
                        $ids = [];
                        foreach (preg_split('/\s*,\s*/', (string) $input['interviewer']) as $name) {
                            if ($name !== '') {
                                $ids[] = $e->resolveUser($name, 'interviewer');
                            }
                        }
                        $row['interviewers'] = json_encode($ids);
                    }

                    return $row;
                },
            ],
                            'assessments' => [
                'title' => 'Assessments', 'table' => 'candidate_assessments', 'employee' => 'hidden',
                'fields' => [
                    'candidate' => F::ref('candidates', 'candidate_id', "trim(r.first_name || ' ' || r.last_name)", false),
                    'assessment' => F::col('assessment_name'),
                    'score' => F::ranged('score', 0, 10000, true),
                    'maxScore' => F::ranged('max_score', 1, 10000, true),
                    'takenOn' => F::date('assessment_date'),
                ],
                'status' => F::statusCol('pass_fail_status'),
                'derive' => function (array $row, array $input, bool $creating) {
                    if (isset($row['score']) && isset($row['max_score']) && $row['score'] > $row['max_score']) {
                        throw ValidationException::withMessages(['score' => 'Score cannot exceed the maximum score.']);
                    }

                    return $row;
                },
            ],
            'offerTemplates' => self::ref('Offer Templates', 'offer_templates', ['fields' => [
                'name' => F::col('name'), 'designation' => F::none(), 'subject' => F::none(), 'body' => F::col('template_content'),
            ]]),
            'offers' => [
                'title' => 'Offers', 'table' => 'offers', 'employee' => 'hidden',
                'fields' => [
                    'candidate' => F::ref('candidates', 'candidate_id', "trim(r.first_name || ' ' || r.last_name)", false),
                    'designation' => F::col('position'),
                    'ctc' => F::ranged('salary', 0.01, 999999999),
                    'joining' => F::date('start_date'),
                    'expires' => F::date('expiration_date'),
                    'releasedOn' => F::date('released_at'),
                    'responseDate' => F::date('response_date'),
                ],
                'status' => F::statusCol('status', ['Draft', 'Pending Approval', 'Approved', 'Released', 'Accepted', 'Rejected', 'Expired']),
                'derive' => function (array $row, array $input, bool $creating) {
                    if ($creating) {
                        $row['offer_date'] ??= now()->toDateString();
                        $row['expiration_date'] ??= now()->addDays(14)->toDateString();
                        $row['position'] ??= '';
                    }

                    return $row;
                },
            ],
            'vendors' => self::ref('Vendors', 'recruitment_vendors', ['status' => F::statusCol('status', $ACTIVE)]),
            'onboardingChecklists' => self::ref('Onboarding Checklists', 'onboarding_checklists'),
            'checklistItems' => self::ref('Checklist Items', 'checklist_items', ['fields' => [
                'name' => F::col('task_name'), 'code' => F::col('category'), 'description' => F::col('description'),
                'checklist' => F::ref('onboarding_checklists', 'checklist_id'),
            ]]),
            'candidateOnboarding' => [
                'title' => 'Candidate Onboarding', 'table' => 'candidate_onboarding', 'employee' => 'hidden',
                'fields' => [
                    'candidate' => F::ref('candidates', 'candidate_id', "trim(r.first_name || ' ' || r.last_name)", false),
                    'checklist' => F::ref('onboarding_checklists', 'checklist_id'),
                    'owner' => F::user('buddy_employee_id'),
                    'startDate' => F::date('start_date'),
                    'progress' => F::none(),
                ],
                'status' => F::statusCol(),
            ],

            // ================================================================ Performance & training
            'indicatorCategories' => self::ref('Indicator Categories', 'performance_indicator_categories'),
            'indicators' => [
                'title' => 'Indicators', 'table' => 'performance_indicators',
                'fields' => [
                    'name' => F::col('name'),
                    'category' => F::ref('performance_indicator_categories', 'category_id'),
                    'weight' => F::col('target_value'),
                    'unit' => F::col('measurement_unit'),
                    'description' => F::col('description'),
                ],
                'status' => F::statusCol('status', $ACTIVE),
            ],
            'goalTypes' => self::ref('Goal Types', 'goal_types'),
            'employeeGoals' => [
                'title' => 'Employee Goals', 'table' => 'employee_goals',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'goal' => F::col('title'),
                    'cycle' => F::ref('goal_types', 'goal_type_id'),
                    'progress' => F::ranged('progress', 0, 100, true),
                    'due' => F::date('end_date'),
                    'start' => F::date('start_date'),
                    'description' => F::col('description'),
                ],
                'status' => F::statusCol('status', ['not_started', 'in_progress', 'completed']),
                'unique' => [['employee_id', 'goal_type_id', 'title']],
                'derive' => function (array $row, array $input, bool $creating) {
                    if ($creating) {
                        $row['start_date'] ??= now()->toDateString();
                        $row['end_date'] ??= now()->addMonths(3)->toDateString();
                    }

                    return $row;
                },
            ],
            'reviewCycles' => [
                'title' => 'Review Cycles', 'table' => 'review_cycles',
                'fields' => [
                    'name' => F::col('name'),
                    'frequency' => F::enum('frequency', ['Monthly', 'Quarterly', 'Semi-Annual', 'Annual']),
                    'startDate' => F::date('start_date'),
                    'endDate' => F::date('end_date'),
                    'reviews' => F::expr('(select count(*) from employee_reviews r where r.review_cycle_id = t.id)', 'int'),
                    'description' => F::col('description'),
                ],
                'status' => F::statusCol('status', $ACTIVE),
                'protect' => ['employee_reviews' => 'review_cycle_id'],
                'derive' => function (array $row, array $input, bool $creating) {
                    if (isset($row['start_date'], $row['end_date']) && $row['end_date'] < $row['start_date']) {
                        throw ValidationException::withMessages(['endDate' => 'End date must be on or after the start date.']);
                    }

                    return $row;
                },
            ],
            'performance' => [
                'title' => 'Performance Reviews', 'table' => 'employee_reviews',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'cycle' => F::ref('review_cycles', 'review_cycle_id', 'r.name', false),
                    'rating' => F::ranged('overall_rating', 1, 5),
                    'reviewer' => F::user('reviewer_id'),
                    'reviewDate' => F::date('review_date'),
                    'completionDate' => F::date('completion_date'),
                    'comments' => F::col('comments'),
                ],
                'status' => F::statusCol('status', ['scheduled', 'in_progress', 'completed']),
                'unique' => [['employee_id', 'review_cycle_id']],
                'derive' => function (array $row, array $input, bool $creating) {
                    if (($row['status'] ?? null) === 'completed') {
                        $row['completion_date'] ??= now()->toDateString();
                    }

                    return $row;
                },
            ],
            'trainingTypes' => self::ref('Training Types', 'training_types'),
            'trainingPrograms' => [
                'title' => 'Training Programs', 'table' => 'training_programs',
                'fields' => [
                    'name' => F::col('name'),
                    'type' => F::ref('training_types', 'training_type_id'),
                    'description' => F::col('description'),
                    'duration' => F::ranged('duration', 1, 10000, true),
                    'cost' => F::ranged('cost', 0, 999999999),
                    'capacity' => F::ranged('capacity', 1, 100000, true),
                    'prerequisites' => F::col('prerequisites'),
                    'mandatory' => F::bool('is_mandatory', ['Yes', 'No']),
                    'selfEnrollment' => F::bool('is_self_enrollment', ['Yes', 'No']),
                    'enrolled' => F::expr('(select count(*) from employee_trainings et where et.training_program_id = t.id)', 'int'),
                    'startDate' => F::expr('(select min(s.start_date)::date from training_sessions s where s.training_program_id = t.id)', 'date'),
                ],
                'status' => F::statusCol('status', ['draft', 'active', 'completed', 'cancelled']),
                'protect' => ['training_sessions' => 'training_program_id', 'employee_trainings' => 'training_program_id'],
            ],
            'trainingSessions' => [
                'title' => 'Training Sessions', 'table' => 'training_sessions',
                'fields' => [
                    'program' => F::ref('training_programs', 'training_program_id'),
                    'name' => F::col('name'),
                    'date' => F::expr('t.start_date::date', 'date', true),
                    'time' => F::expr("to_char(t.start_date, 'HH24:MI')", null, true),
                    'venue' => F::col('location'),
                    'seats' => F::expr('(select p.capacity from training_programs p where p.id = t.training_program_id)', 'int'),
                ],
                'status' => F::statusCol('status', ['scheduled', 'in_progress', 'completed', 'cancelled']),
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
                    if (! empty($input['date']) || ! empty($input['time'])) {
                        $cur = $id ? DB::table('training_sessions')->find($id) : null;
                        $date = $input['date'] ?? ($cur ? substr($cur->start_date, 0, 10) : now()->toDateString());
                        $time = $input['time'] ?? ($cur ? substr($cur->start_date, 11, 5) : '10:00');
                        $start = strtotime("{$date} {$time}") ?: time();
                        $row['start_date'] = date('Y-m-d H:i:s', $start);
                        $row['end_date'] = date('Y-m-d H:i:s', $start + 7200);
                    }

                    return $row;
                },
            ],
            'employeeTrainings' => [
                'title' => 'Employee Trainings', 'table' => 'employee_trainings',
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'program' => F::ref('training_programs', 'training_program_id'),
                    'enrolledOn' => F::date('assigned_date'),
                    'progress' => F::ranged('score', 0, 100, true),
                    'completedOn' => F::date('completion_date'),
                ],
                'status' => F::statusCol('status', ['assigned', 'in_progress', 'completed', 'failed']),
                'unique' => [['employee_id', 'training_program_id']],
                'derive' => function (array $row, array $input, bool $creating) {
                    if (($row['status'] ?? null) === 'completed') {
                        $row['completion_date'] ??= now()->toDateString();
                        $row['score'] = 100;
                    }

                    return $row;
                },
            ],
            'trainingAssessments' => [
                'title' => 'Training Assessments', 'table' => 'employee_assessment_results', 'self' => null,
                'actions' => ['read', 'update', 'delete'],
                'scope' => function ($q, ModuleEngine $e) {
                    $q->whereExists(function ($x) use ($e) {
                        $x->from('employee_trainings as et')->whereColumn('et.id', 't.employee_training_id');
                        if (! $e->ctx->isSuperAdmin()) {
                            $x->whereIn('et.created_by', $e->ctx->companyUserIds);
                        }
                        if ($e->ctx->isEmployee()) {
                            $x->where('et.employee_id', $e->ctx->user->id);
                        }
                    });
                },
                'fields' => [
                    'employee' => F::expr(self::employeeName('(select et.employee_id from employee_trainings et where et.id = t.employee_training_id)')),
                    'program' => F::expr('(select p.name from employee_trainings et join training_programs p on p.id = et.training_program_id where et.id = t.employee_training_id)'),
                    'score' => F::num('score'),
                    'takenOn' => F::date('assessment_date'),
                ],
                'status' => F::statusBool('is_passed', ['Passed', 'Failed']),
            ],

            // ================================================================ Workplace
            'meetings' => [
                'title' => 'Meetings', 'table' => 'meetings',
                // employees only see meetings they organise or are invited to
                'scope' => function ($q, ModuleEngine $e) {
                    $e->applyTenantScope($q, 'meetings', 't');
                    if ($e->ctx->isEmployee()) {
                        $uid = $e->ctx->user->id;
                        $q->where(fn ($w) => $w->where('t.organizer_id', $uid)
                            ->orWhereExists(fn ($x) => $x->from('meeting_attendees as ma')
                                ->whereColumn('ma.meeting_id', 't.id')->where('ma.user_id', $uid)));
                    }
                },
                'fields' => [
                    'title' => F::col('title'),
                    'type' => F::ref('meeting_types', 'type_id', 'r.name', false),
                    'room' => F::ref('meeting_rooms', 'room_id', 'r.name', false),
                    'organizer' => F::user('organizer_id'),
                    'date' => F::date('meeting_date'),
                    'time' => F::time('start_time'),
                    'endTime' => F::time('end_time'),
                    'recurrence' => F::enum('recurrence', ['None', 'Daily', 'Weekly', 'Monthly']),
                    'recurrenceEnd' => F::date('recurrence_end_date'),
                    'description' => F::col('description'),
                    'agenda' => F::col('agenda'),
                ],
                'status' => F::statusCol(),
                'protect' => ['meeting_attendees' => 'meeting_id', 'meeting_minutes' => 'meeting_id', 'action_items' => 'meeting_id'],
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                    if ($creating) {
                        $row['organizer_id'] ??= $e->ctx->user->id;
                    }
                    if (isset($row['start_time'], $row['end_time'])) {
                        if (strtotime((string) $row['end_time']) <= strtotime((string) $row['start_time'])) {
                            throw ValidationException::withMessages(['endTime' => 'End time must be after the start time.']);
                        }
                        $row['duration'] = (int) round((strtotime((string) $row['end_time']) - strtotime((string) $row['start_time'])) / 60);
                    } elseif (isset($row['start_time'])) {
                        $row['end_time'] = date('H:i:s', strtotime((string) $row['start_time']) + 3600);
                        $row['duration'] = 60;
                    }

                    return $row;
                },
            ],
            'meetingTypes' => self::ref('Meeting Types', 'meeting_types', [
                'protect' => ['meetings' => 'type_id'],
            ]),
            'meetingRooms' => self::ref('Meeting Rooms', 'meeting_rooms', ['fields' => [
                'name' => F::col('name'), 'code' => F::col('location'), 'description' => F::col('description'),
                'capacity' => F::ranged('capacity', 1, 100000, true),
                'type' => F::enum('type', ['Physical', 'Virtual']),
                'equipment' => F::col('equipment'),
                'bookingUrl' => F::col('booking_url'),
            ]]),
            'meetingAttendees' => [
                'title' => 'Meeting Attendees', 'table' => 'meeting_attendees',
                'fields' => [
                    'meeting' => F::ref('meetings', 'meeting_id', 'r.title', false),
                    'name' => F::user('user_id'),
                    'email' => F::expr('(select u.email from users u where u.id = t.user_id)'),
                    'attendance' => F::enum('attendance_status', ['Not Attended', 'Present', 'Late', 'Left Early']),
                    'rsvpDate' => F::col('rsvp_date', 'datetime'),
                ],
                'status' => F::statusCol('rsvp_status'),
                'unique' => [['meeting_id', 'user_id']],
                'derive' => function (array $row, array $input, bool $creating) {
                    if (isset($row['rsvp_status'])) {
                        $row['rsvp_date'] = now();
                    }

                    return $row;
                },
            ],
            'meetingMinutes' => [
                'title' => 'Meeting Minutes', 'table' => 'meeting_minutes',
                'fields' => [
                    'meeting' => F::ref('meetings', 'meeting_id', 'r.title', false),
                    'author' => F::user('recorded_by'),
                    'date' => F::col('recorded_at', 'date'),
                    'topic' => F::col('topic'),
                    'type' => F::enum('type', ['Discussion', 'Decision', 'Action Item', 'Note']),
                    'notes' => F::col('content'),
                ],
                'status' => F::statusConst('Published'),
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                    if ($creating) {
                        $row['recorded_by'] ??= $e->ctx->user->id;
                        $row['recorded_at'] ??= now();
                    }

                    return $row;
                },
            ],
            'actionItems' => [
                'title' => 'Action Items', 'table' => 'action_items', 'selfService' => true, 'self' => 'assigned_to',
                'fields' => [
                    'title' => F::col('title'),
                    'owner' => F::user('assigned_to'),
                    'meeting' => F::ref('meetings', 'meeting_id', 'r.title', false),
                    'due' => F::date('due_date'),
                    'priority' => F::enum('priority', ['Low', 'Medium', 'High', 'Critical']),
                    'progress' => F::ranged('progress_percentage', 0, 100, true),
                    'completedDate' => F::date('completed_date'),
                    'notes' => F::col('notes'),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                    if ($creating) {
                        $row['assigned_to'] ??= $e->ctx->user->id;
                    }
                    $status = $row['status'] ?? null;
                    if ($status === 'Completed') {
                        $row['completed_date'] ??= now()->toDateString();
                        $row['progress_percentage'] = 100;
                    }
                    $due = $row['due_date'] ?? null;
                    if ($status && $status !== 'Completed' && $due && $due < now()->toDateString()) {
                        $row['status'] = 'Overdue';
                    }

                    return $row;
                },
            ],
            'travel' => [
                'title' => 'Trips', 'table' => 'trips', 'selfService' => true,
                'fields' => [
                    'employee' => F::user('employee_id'),
                    'from' => F::date('start_date'),
                    'to' => F::col('destination'),
                    'dates' => F::expr("to_char(t.start_date, 'DD Mon') || ' – ' || to_char(t.end_date, 'DD Mon YYYY')"),
                    'endDate' => F::date('end_date'),
                    'purpose' => F::col('purpose'),
                    'advance' => F::num('advance_amount'),
                ],
                'status' => F::statusCol('status', ['planned', 'ongoing', 'completed', 'cancelled']),
                'derive' => $sameEndDate('start_date', 'end_date'),
            ],
            'expenses' => [
                'title' => 'Trip Expenses', 'table' => 'trip_expenses', 'selfService' => true, 'self' => null,
                'scope' => function ($q, ModuleEngine $e) {
                    $e->applyTenantScope($q, 'trip_expenses', 't');
                    if ($e->ctx->isEmployee()) {
                        $q->whereExists(fn ($x) => $x->from('trips as tr')->whereColumn('tr.id', 't.trip_id')->where('tr.employee_id', $e->ctx->user->id));
                    }
                },
                'fields' => [
                    'employee' => F::expr(self::employeeName('(select tr.employee_id from trips tr where tr.id = t.trip_id)')),
                    'trip' => F::ref('trips', 'trip_id', "r.purpose || ' — ' || r.destination", false),
                    'category' => F::col('expense_type'),
                    'amount' => F::num('amount'),
                    'date' => F::date('expense_date'),
                ],
                'status' => F::statusCol('status', $APPROVAL),
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                    if ($creating && empty($row['trip_id'])) {
                        $emp = $e->ctx->isEmployee() || empty($input['employee'])
                            ? $e->ctx->user->id : $e->resolveUser((string) $input['employee'], 'employee');
                        $row['trip_id'] = DB::table('trips')->where('employee_id', $emp)->orderByDesc('start_date')->value('id')
                            ?? DB::table('trips')->insertGetId($e->autofill('trips', [
                                'employee_id' => $emp, 'purpose' => 'General expenses', 'destination' => '—',
                                'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'status' => 'ongoing',
                            ]));
                    }

                    return $row;
                },
            ],
            'complaints' => [
                'title' => 'Complaints', 'table' => 'complaints', 'selfService' => true,
                'fields' => [
                    'subject' => F::col('subject'),
                    'employee' => F::user('employee_id'),
                    'priority' => F::col('complaint_type'),
                    'assignee' => F::user('assigned_to'),
                    'opened' => F::date('complaint_date'),
                    'description' => F::col('description'),
                ],
                'status' => F::statusCol('status', ['submitted', 'under investigation', 'resolved', 'dismissed']),
            ],
            'assets' => [
                'title' => 'Assets', 'table' => 'assets', 'self' => null,
                'fields' => [
                    'asset' => F::col('name'),
                    'type' => F::ref('asset_types', 'asset_type_id'),
                    'assignee' => F::expr('(select u.name from asset_assignments a join users u on u.id = a.employee_id where a.asset_id = t.id and a.checkin_date is null order by a.id desc limit 1)'),
                    'assignedOn' => F::expr('(select a.checkout_date from asset_assignments a where a.asset_id = t.id and a.checkin_date is null order by a.id desc limit 1)', 'date'),
                    'value' => F::num('purchase_cost'),
                    'serial' => F::col('serial_number'),
                ],
                'status' => F::statusCol('status', ['available', 'assigned', 'under_maintenance', 'disposed']),
                'afterSave' => function (int $id, array $input, bool $creating, ModuleEngine $e) {
                    if (empty($input['assignee'])) {
                        if (F::normalize((string) ($input['status'] ?? '')) === 'available') {
                            DB::table('asset_assignments')->where('asset_id', $id)->whereNull('checkin_date')
                                ->update(['checkin_date' => now()->toDateString(), 'updated_at' => now()]);
                        }

                        return;
                    }
                    $emp = $e->resolveUser((string) $input['assignee'], 'assignee');
                    $open = DB::table('asset_assignments')->where('asset_id', $id)->whereNull('checkin_date')->orderByDesc('id')->first();
                    if ($open && (int) $open->employee_id === $emp) {
                        return;
                    }
                    if ($open) {
                        DB::table('asset_assignments')->where('id', $open->id)->update(['checkin_date' => now()->toDateString(), 'updated_at' => now()]);
                    }
                    DB::table('asset_assignments')->insert($e->autofill('asset_assignments', [
                        'asset_id' => $id, 'employee_id' => $emp, 'assigned_by' => $e->ctx->user->id,
                        'checkout_date' => $input['assignedOn'] ?? now()->toDateString(),
                    ]));
                    DB::table('assets')->where('id', $id)->update(['status' => 'assigned']);
                },
            ],
            'assetTypes' => self::ref('Asset Types', 'asset_types'),
            'assetMaintenance' => [
                'title' => 'Asset Maintenance', 'table' => 'asset_maintenances',
                'fields' => [
                    'asset' => F::ref('assets', 'asset_id', 'r.name', false),
                    'vendor' => F::col('supplier'),
                    'type' => F::col('maintenance_type'),
                    'date' => F::date('start_date'),
                    'cost' => F::num('cost'),
                ],
                'status' => F::statusCol('status', ['scheduled', 'in_progress', 'completed', 'cancelled']),
            ],
            'assetDepreciation' => [
                'title' => 'Asset Depreciation', 'table' => 'asset_depreciations',
                'fields' => [
                    'asset' => F::ref('assets', 'asset_id', 'r.name', false),
                    'method' => F::col('method'),
                    'year' => F::col('useful_life_years', 'int'),
                    'amount' => F::num('salvage_value'),
                    'bookValue' => F::num('current_value'),
                ],
                'status' => F::statusConst('Active'),
            ],

            // ================================================================ Documents
            'documents' => [
                'title' => 'HR Documents', 'table' => 'hr_documents', 'self' => null,
                'fields' => [
                    'name' => F::col('title'),
                    'owner' => F::user('uploaded_by'),
                    'category' => F::ref('document_categories', 'category_id'),
                    'size' => F::expr("case when t.file_size > 1048576 then round(t.file_size / 1048576.0, 1) || ' MB' when t.file_size > 0 then round(t.file_size / 1024.0) || ' KB' else '—' end"),
                    'updated' => F::expr('t.updated_at::date', 'date'),
                    'version' => F::col('version'),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row, array $input, bool $creating) {
                    if ($creating) {
                        $row += ['file_name' => '', 'file_path' => '', 'file_type' => '', 'file_size' => 0];
                    }

                    return $row;
                },
            ],
            'documentCategories' => self::ref('Document Categories', 'document_categories'),
            'documentAcknowledgments' => [
                'title' => 'Document Acknowledgments', 'table' => 'document_acknowledgments', 'self' => 'user_id',
                'selfService' => true,
                'fields' => [
                    'document' => F::ref('hr_documents', 'document_id', 'r.title', false),
                    'employee' => F::user('user_id'),
                    'due' => F::date('due_date'),
                    'acknowledgedOn' => F::col('acknowledged_at', 'date'),
                ],
                'status' => F::statusCol(),
                'derive' => function (array $row) {
                    if (($row['status'] ?? null) === 'Acknowledged') {
                        $row['acknowledged_at'] ??= now();
                    }

                    return $row;
                },
            ],
            'documentTemplates' => self::ref('Document Templates', 'document_templates'),

            // ================================================================ Business & platform
            // Mirrors the old super-admin screens: Companies, Plans, Plan Requests, Plan Orders,
            // Coupons, Currencies, Referral Program (+ payouts), Landing custom pages, Email templates.
            'companies' => [
                'title' => 'Companies', 'table' => 'users', 'platform' => true, 'self' => null,
                'scope' => fn ($q) => $q->where('t.type', 'company'),
                'dateFilter' => ['column' => 'created_at', 'label' => 'Created'],
                'fields' => [
                    'name' => F::col('name'),
                    'email' => F::col('email'),
                    'plan' => F::expr('(select p.name from plans p where p.id = t.plan_id)'),
                    'planExpires' => F::date('plan_expire_date'),
                    'people' => F::expr('(select count(*) from employees e where e.created_by = t.id or e.created_by in (select x.id from users x where x.created_by = t.id))', 'int'),
                    'users' => F::expr('(select count(*) from users x where x.created_by = t.id)', 'int'),
                    'created' => F::expr('t.created_at::date', 'date'),
                    'loginEnabled' => F::expr("case when t.status = 'active' then 'Yes' else 'No' end"),
                    'referralCode' => F::col('referral_code'),
                    'trial' => F::expr("case when t.is_trial = 'on' then 'Yes, until ' || coalesce(t.trial_expire_date::text, '—') else 'No' end"),
                    // tenant lifecycle & usage (Tenants)
                    'state' => F::expr("case coalesce(t.tenant_state, 'active') when 'active' then 'Active' when 'suspended' then 'Suspended' when 'archived' then 'Archived' when 'closing' then 'Deletion scheduled' else 'Deleted' end"),
                    'stateReason' => F::col('tenant_state_reason'),
                    'deletionDue' => F::expr('t.deletion_due_at::date', 'date'),
                    'lastActivity' => F::expr('(select max(x.last_login_at) from users x where x.id = t.id or x.created_by = t.id)::date', 'date'),
                    'activeUsers30d' => F::expr("(select count(*) from users x where (x.id = t.id or x.created_by = t.id) and x.last_login_at >= now() - interval '30 days')", 'int'),
                    'storageMb' => F::expr('round((coalesce((select sum(m.size) from media m where m.created_by in (select x.id from users x where x.id = t.id or x.created_by = t.id)), 0)'
                        . ' + coalesce((select sum(d.file_size) from employee_documents d where d.company_id = t.id and d.deleted_at is null), 0)) / 1048576.0, 1)', 'number'),
                    'backups' => F::expr('(select count(*) from tenant_backups b where b.company_id = t.id)', 'int'),
                    'apiKeys' => F::expr("(select count(*) from personal_access_tokens k where k.tokenable_id = t.id and k.name like 'api-key:%')", 'int'),
                    'extraModules' => F::expr("(select string_agg(v, ', ') from json_array_elements_text(coalesce(t.feature_overrides::json -> 'on', '[]'::json)) v)"),
                    'disabledModules' => F::expr("(select string_agg(v, ', ') from json_array_elements_text(coalesce(t.feature_overrides::json -> 'off', '[]'::json)) v)"),
                ],
                'status' => F::statusCol('status', ['active', 'inactive']),
                'form' => [
                    F::field('name', 'Company name', 'text', ['required' => true]),
                    F::field('email', 'Email', 'email', ['required' => true]),
                    F::field('loginEnabled', 'Enable login', 'switch', ['default' => 'Yes', 'help' => 'Disabled companies cannot sign in.']),
                    F::field('password', 'Password', 'password', [
                        'required' => 'create', 'showIf' => ['loginEnabled' => 'Yes'],
                        'help' => 'At least 8 characters. When editing, leave blank to keep the current password.',
                    ]),
                    F::field('plan', 'Plan', 'select', ['mode' => 'create', 'options' => $planNames, 'help' => 'Defaults to the default plan.']),
                    F::field('billing', 'Billing cycle', 'select', ['mode' => 'create', 'options' => ['Monthly', 'Yearly'], 'default' => 'Monthly']),
                    F::field('loadDefaults', 'Load Indian starter setup', 'switch', ['mode' => 'create', 'default' => 'Yes',
                        'help' => 'Departments, designations, leave types (CL, SL, EL, maternity, LOP), national holidays and standard allowances. The company can edit or remove them.']),
                ],
                'create' => function (array $input, ModuleEngine $e) use ($onOff): int {
                    $name = trim((string) ($input['name'] ?? ''));
                    $email = trim((string) ($input['email'] ?? ''));
                    if ($name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        throw ValidationException::withMessages(['email' => 'A company name and a valid email are required.']);
                    }
                    if (DB::table('users')->whereRaw('lower(email) = lower(?)', [$email])->exists()) {
                        throw ValidationException::withMessages(['email' => "A user with email {$email} already exists."]);
                    }
                    $loginEnabled = $onOff($input['loginEnabled'] ?? 'Yes');
                    $password = (string) ($input['password'] ?? '');
                    if ($loginEnabled && mb_strlen($password) < 8) {
                        throw ValidationException::withMessages(['password' => 'Password must be at least 8 characters.']);
                    }

                    $company = new User();
                    $company->name = $name;
                    $company->email = $email;
                    $company->password = Hash::make($password !== '' ? $password : Str::random(24));
                    $company->type = 'company';
                    $company->status = $loginEnabled ? 'active' : 'inactive';
                    $company->lang = $e->ctx->user->lang ?? 'en';
                    $company->created_by = $e->ctx->user->id;
                    $company->email_verified_at = now();

                    $plan = ! empty($input['plan'])
                        ? DB::table('plans')->whereRaw('lower(name) = lower(?)', [$input['plan']])->first()
                        : DB::table('plans')->where('is_default', true)->first();
                    if (! empty($input['plan']) && ! $plan) {
                        throw ValidationException::withMessages(['plan' => "Plan '{$input['plan']}' does not exist."]);
                    }
                    if ($plan) {
                        $yearly = F::normalize((string) ($input['billing'] ?? '')) === 'yearly' || $plan->duration === 'yearly';
                        $company->plan_id = $plan->id;
                        $company->plan_expire_date = $yearly ? now()->addYear() : now()->addMonth();
                        $company->plan_is_active = 1;
                    }
                    $company->save();
                    defaultRoleAndSetting($company);
                    if ($onOff($input['loadDefaults'] ?? 'Yes')) {
                        TenantAdmin::provision((int) $company->id, $e->ctx->user);   // tenant provisioning
                    }

                    try { // welcome email (same event as the old CompanyController); mail may not be configured
                        event(new \App\Events\UserCreated($company, $password));
                    } catch (\Throwable $mailError) {
                        report($mailError);
                    }

                    return $company->id;
                },
                'update' => function (int $id, array $input, ModuleEngine $e) use ($onOff): void {
                    $row = [];
                    if (array_key_exists('name', $input) && trim((string) $input['name']) !== '') {
                        $row['name'] = trim((string) $input['name']);
                    }
                    if (array_key_exists('email', $input) && trim((string) $input['email']) !== '') {
                        $email = trim((string) $input['email']);
                        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            throw ValidationException::withMessages(['email' => 'Enter a valid email.']);
                        }
                        if (DB::table('users')->whereRaw('lower(email) = lower(?)', [$email])->where('id', '!=', $id)->exists()) {
                            throw ValidationException::withMessages(['email' => "A user with email {$email} already exists."]);
                        }
                        $row['email'] = $email;
                    }
                    if (array_key_exists('loginEnabled', $input)) {
                        $row['status'] = $onOff($input['loginEnabled']) ? 'active' : 'inactive';
                    } elseif (! empty($input['status'])) {
                        $row['status'] = F::normalize((string) $input['status']) === 'active' ? 'active' : 'inactive';
                    }
                    if (! empty($input['password'])) {
                        if (mb_strlen((string) $input['password']) < 8) {
                            throw ValidationException::withMessages(['password' => 'Password must be at least 8 characters.']);
                        }
                        $row['password'] = Hash::make((string) $input['password']);
                    }
                    if ($row) {
                        $row['updated_at'] = now();
                        DB::table('users')->where('id', $id)->update($row);
                    }
                },
                // a company is never hard-deleted in one click: Delete schedules it (grace period), the
                // daily tenants:maintain job then purges all of its data (Tenants::purge)
                'delete' => function (int $id, ModuleEngine $e): void {
                    Tenants::scheduleDeletion($id, 'Deleted from the Companies list', $e->ctx->user);
                },
                'rowActions' => [
                    // client confidentiality: only with the client's support access grant (SupportAccess)
                    'loginAs' => [
                        'label' => 'Open support session', 'icon' => 'log-in',
                        'confirm' => 'Open a support session in this client account? Sensitive data stays masked and every action is shown in the client audit log.',
                        'visible' => fn (array $row) => $row['status'] === 'Active' && ($row['state'] ?? 'Active') === 'Active' && ! empty($row['supportAccess']),
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            $session = SupportAccess::openSession($e->ctx, $id);

                            return [
                                'message' => "Support session opened in {$session['company']->name} (until " . date('d M H:i', strtotime($session['expiresAt'])) . ')',
                                'data' => ['impersonate' => ['token' => $session['token'], 'support' => true, 'supportUntil' => $session['expiresAt']]
                                    + \App\Http\Controllers\Api\V1\AuthController::payloadFor($session['company'])],
                            ];
                        },
                    ],
                    'upgradePlan' => [
                        'label' => 'Upgrade plan', 'icon' => 'arrow-up-circle',
                        'fields' => [
                            F::field('plan', 'Plan', 'select', ['required' => true, 'options' => $planNames]),
                            F::field('billing', 'Billing cycle', 'select', ['required' => true, 'options' => ['Monthly', 'Quarterly', 'Yearly'], 'default' => 'Monthly']),
                        ],
                        'visible' => fn (array $row) => ! in_array($row['state'] ?? 'Active', ['Deleted', 'Deletion scheduled'], true),
                        'handle' => function (int $id, array $input) {
                            $plan = \App\Models\Plan::whereRaw('lower(name) = lower(?)', [(string) $input['plan']])->first();
                            if (! $plan) {
                                throw ValidationException::withMessages(['plan' => 'Choose an existing plan.']);
                            }
                            $cycle = F::normalize((string) ($input['billing'] ?? ''));
                            $cycle = in_array($cycle, ['quarterly', 'yearly'], true) ? $cycle : 'monthly';
                            $yearly = $cycle === 'yearly';
                            $price = (float) Subscriptions::priceFor($plan, $cycle);
                            \App\Models\PlanOrder::create([
                                'user_id' => $id, 'plan_id' => $plan->id,
                                'billing_cycle' => $cycle,
                                'original_price' => $price, 'discount_amount' => 0, 'final_price' => $price,
                                'payment_method' => 'admin_upgrade', 'status' => 'approved',
                                'ordered_at' => now(), 'processed_at' => now(), 'processed_by' => auth()->id(),
                                'notes' => 'Plan upgraded by super admin',
                            ]);
                            DB::table('users')->where('id', $id)->update([
                                'plan_id' => $plan->id, 'plan_is_active' => 1,
                                'plan_expire_date' => $yearly ? now()->addYear() : ($cycle === 'quarterly' ? now()->addMonths(3) : now()->addMonth()), 'updated_at' => now(),
                            ]);

                            return "Plan changed to {$plan->name} ({$cycle})";
                        },
                    ],
                    'resetPassword' => [
                        'label' => 'Reset password', 'icon' => 'key',
                        'fields' => [F::field('password', 'New password', 'password', ['required' => true, 'help' => 'At least 8 characters.'])],
                        'handle' => function (int $id, array $input) {
                            DB::table('users')->where('id', $id)->update(['password' => Hash::make((string) $input['password']), 'updated_at' => now()]);
                            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $id)->delete();

                            return 'Password reset. Existing sessions of this company were signed out.';
                        },
                    ],
                    'toggleStatus' => [
                        'label' => 'Enable / disable login', 'icon' => 'power', 'confirm' => 'Change whether this company can sign in?',
                        'handle' => function (int $id) {
                            $status = DB::table('users')->where('id', $id)->value('status') === 'active' ? 'inactive' : 'active';
                            DB::table('users')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
                            if ($status === 'inactive') {
                                DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $id)->delete();
                            }

                            return $status === 'active' ? 'Login enabled' : 'Login disabled';
                        },
                    ],

                    // ---- multi-tenant administration (TenantAdmin)
                    'provision' => [
                        'label' => 'Load Indian starter setup', 'icon' => 'package-plus',
                        'confirm' => 'Add the standard departments, designations, leave types, national holidays and allowances this company does not have yet?',
                        'visible' => fn (array $row) => ($row['state'] ?? 'Active') === 'Active',
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            $r = TenantAdmin::provision($id, $e->ctx->user);

                            return $r['total'] ? "Starter setup loaded: {$r['total']} records added." : 'The company already has everything in the starter setup.';
                        },
                    ],
                    'backupNow' => [
                        'label' => 'Back up now', 'icon' => 'database-backup',
                        'confirm' => 'Take a full backup of this company now? Backups are listed under Company backups and can be restored there.',
                        'visible' => fn (array $row) => ($row['state'] ?? 'Active') !== 'Deleted',
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            $b = TenantAdmin::backup($id, $e->ctx->user, 'manual');

                            return "Backup #{$b->id} saved: {$b->tables} tables, {$b->rows} records.";
                        },
                    ],

                    // ---- tenant lifecycle (Tenants)
                    'suspend' => [
                        'label' => 'Suspend company', 'icon' => 'pause-circle',
                        'fields' => [F::field('reason', 'Reason', 'textarea', ['required' => true, 'help' => 'Emailed to the company owner and kept in the lifecycle log. Everyone in the company is signed out.'])],
                        'visible' => fn (array $row) => in_array($row['state'] ?? 'Active', ['Active', 'Archived'], true),
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            Tenants::suspend($id, (string) ($input['reason'] ?? ''), $e->ctx->user);

                            return 'Company suspended. Its users were signed out.';
                        },
                    ],
                    'archive' => [
                        'label' => 'Archive (read-only)', 'icon' => 'archive',
                        'fields' => [F::field('reason', 'Reason', 'textarea', ['help' => 'Only the owner can sign in, read-only, e.g. to export data.'])],
                        'visible' => fn (array $row) => in_array($row['state'] ?? 'Active', ['Active', 'Suspended'], true),
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            Tenants::archive($id, $input['reason'] ?? null, $e->ctx->user);

                            return 'Company archived (read-only for the owner).';
                        },
                    ],
                    'reactivate' => [
                        'label' => 'Reactivate', 'icon' => 'play-circle', 'confirm' => 'Make this company active again?',
                        'visible' => fn (array $row) => in_array($row['state'] ?? 'Active', ['Suspended', 'Archived'], true),
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            Tenants::reactivate($id, $e->ctx->user);

                            return 'Company reactivated.';
                        },
                    ],
                    'scheduleDeletion' => [
                        'label' => 'Schedule deletion', 'icon' => 'trash-2',
                        'fields' => [
                            F::field('confirm', 'Type the company name to confirm', 'text', ['required' => true]),
                            F::field('days', 'Delete after (days)', 'number', ['required' => true, 'default' => Tenants::graceDays(), 'help' => 'Until then only the owner can sign in, read-only, to export data. You can cancel any time before.']),
                            F::field('reason', 'Reason', 'textarea'),
                        ],
                        'visible' => fn (array $row) => in_array($row['state'] ?? 'Active', ['Active', 'Suspended', 'Archived'], true),
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            $name = (string) DB::table('users')->where('id', $id)->value('name');
                            if (mb_strtolower(trim((string) ($input['confirm'] ?? ''))) !== mb_strtolower(trim($name))) {
                                throw ValidationException::withMessages(['confirm' => "Type \"{$name}\" to confirm."]);
                            }
                            $days = (int) ($input['days'] ?? 0);
                            if ($days < 0 || $days > 365) {
                                throw ValidationException::withMessages(['days' => 'Choose between 0 and 365 days.']);
                            }
                            $due = Tenants::scheduleDeletion($id, $input['reason'] ?? null, $e->ctx->user, $days);

                            return 'Deletion scheduled for ' . $due->format('d M Y') . '.';
                        },
                    ],
                    'cancelDeletion' => [
                        'label' => 'Cancel deletion', 'icon' => 'rotate-ccw', 'confirm' => 'Cancel the scheduled deletion and make the company active again?',
                        'visible' => fn (array $row) => ($row['state'] ?? '') === 'Deletion scheduled',
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            Tenants::cancelDeletion($id, $e->ctx->user);

                            return 'Deletion cancelled. The company is active again.';
                        },
                    ],
                    'deleteNow' => [
                        'label' => 'Delete all data now', 'icon' => 'alert-triangle',
                        'fields' => [F::field('confirm', 'Type the company name to confirm', 'text', ['required' => true, 'help' => 'Permanently deletes every employee, record and setting of this company. This cannot be undone. Invoices and payment orders are kept for tax records.'])],
                        'visible' => fn (array $row) => ($row['state'] ?? '') === 'Deletion scheduled',
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            $name = (string) DB::table('users')->where('id', $id)->value('name');
                            if (mb_strtolower(trim((string) ($input['confirm'] ?? ''))) !== mb_strtolower(trim($name))) {
                                throw ValidationException::withMessages(['confirm' => "Type \"{$name}\" to confirm."]);
                            }
                            $r = Tenants::purge($id, $e->ctx->user);

                            return "Company data deleted: {$r['rows']} records in {$r['tables']} tables" . ($r['failed'] ? ' (not deleted: ' . implode(', ', $r['failed']) . ')' : '') . '.';
                        },
                    ],
                    'exportData' => [
                        'label' => 'Export company data', 'icon' => 'download',
                        'confirm' => 'Build a zip of all this company\'s data (one CSV per table)? This is recorded in the lifecycle log.',
                        'visible' => fn (array $row) => ($row['state'] ?? 'Active') !== 'Deleted',
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            $x = Tenants::export($id, $e->ctx->user);

                            return ['message' => "Export ready: {$x->tables} tables, {$x->rows} records.", 'data' => [
                                'download' => "/account/exports/{$x->id}/download", 'fileName' => "company-{$id}-data-export.zip",
                            ]];
                        },
                    ],
                    'features' => [
                        'label' => 'Module switches', 'icon' => 'toggle-right',
                        'fields' => [
                            F::field('on', 'Also give (beyond the plan)', 'multiselect', ['options' => array_values(Billing::MODULE_GROUPS), 'help' => 'Module groups this company gets even if its plan does not include them.']),
                            F::field('off', 'Switch off', 'multiselect', ['options' => array_values(array_diff_key(Billing::MODULE_GROUPS, ['core' => 1])), 'help' => 'Module groups hidden for this company even if its plan includes them. Leave both empty to follow the plan.']),
                        ],
                        'visible' => fn (array $row) => ! in_array($row['state'] ?? 'Active', ['Deleted'], true),
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            $list = fn ($v) => array_values(array_filter(is_array($v) ? $v : preg_split('/\s*,\s*/', (string) $v)));
                            $r = Tenants::setOverrides($id, $list($input['on'] ?? []), $list($input['off'] ?? []), $e->ctx->user);

                            return ($r['on'] || $r['off']) ? 'Module switches saved.' : 'Switches cleared: the company follows its plan.';
                        },
                    ],
                ],
            ],

            // full per-company backups (TenantAdmin) — super admin only: they hold password hashes
            'tenantBackups' => [
                'title' => 'Company backups', 'table' => 'tenant_backups', 'platform' => true, 'self' => null,
                'scope' => 'global', 'actions' => ['read', 'delete'],
                'dateFilter' => ['column' => 'created_at', 'label' => 'Taken'],
                'fields' => [
                    'company' => F::expr('(select u.name from users u where u.id = t.company_id)'),
                    'kind' => F::expr('initcap(t.kind)'),
                    'taken' => F::expr("to_char(t.created_at, 'YYYY-MM-DD HH24:MI')"),
                    'records' => F::col('rows', 'int'),
                    'tables' => F::col('tables', 'int'),
                    'sizeKb' => F::expr('round(t.size / 1024.0)', 'int'),
                    'restored' => F::expr("to_char(t.restored_at, 'YYYY-MM-DD HH24:MI')"),
                    'note' => F::col('note'),
                ],
                'status' => F::statusExpr("case when t.restored_at is not null then 'Restored' else 'Available' end", ['Available', 'Restored']),
                'delete' => function (int $id): void {
                    TenantAdmin::deleteBackup($id);
                },
                'rowActions' => [
                    'restore' => [
                        'label' => 'Restore this backup', 'icon' => 'rotate-ccw',
                        'fields' => [F::field('confirm', 'Type the company name to confirm', 'text', ['required' => true,
                            'help' => 'Replaces all of the company\'s current data with this backup. Changes made since are lost (a backup of the current state is taken first). Everyone in the company is signed out.'])],
                        'handle' => function (int $id, array $input, ModuleEngine $e) {
                            $companyId = (int) DB::table('tenant_backups')->where('id', $id)->value('company_id');
                            $name = (string) DB::table('users')->where('id', $companyId)->value('name');
                            if (mb_strtolower(trim((string) ($input['confirm'] ?? ''))) !== mb_strtolower(trim($name))) {
                                throw ValidationException::withMessages(['confirm' => "Type \"{$name}\" to confirm."]);
                            }
                            $r = TenantAdmin::restore($id, $e->ctx->user);

                            return "Restored {$r['rows']} records" . ($r['failed'] ? ' (not restored: ' . implode(', ', $r['failed']) . ')' : '') . ". Backup #{$r['safetyBackupId']} holds the data from before the restore.";
                        },
                    ],
                    'download' => [
                        'label' => 'Download', 'icon' => 'download', 'ability' => 'read',
                        'handle' => fn (int $id) => ['message' => 'Downloading backup…', 'data' => ['download' => "/platform/backups/{$id}/download", 'fileName' => "backup-{$id}.json.gz"]],
                    ],
                ],
            ],

            // lifecycle log of every company (survives deletion) — super admin only
            'tenantEvents' => [
                'title' => 'Company lifecycle log', 'table' => 'tenant_events', 'platform' => true, 'self' => null,
                'scope' => 'global', 'actions' => ['read'],
                'dateFilter' => ['column' => 'created_at', 'label' => 'Date'],
                'fields' => [
                    'company' => F::col('company_name'),
                    'event' => F::expr("initcap(replace(t.event, '_', ' '))"),
                    'note' => F::col('note'),
                    'by' => F::col('actor_name'),
                    'at' => F::expr("to_char(t.created_at, 'YYYY-MM-DD HH24:MI')"),
                ],
                'status' => F::statusConst('Logged'),
            ],

            'subscriptionPlans' => [
                'title' => 'Plans', 'table' => 'plans', 'platform' => true, 'tenantActions' => ['read'],
                'scope' => 'global', 'self' => null,
                'fields' => [
                    'name' => F::col('name'),
                    'price' => F::num('price'),
                    'quarterlyPrice' => F::num('quarterly_price'),
                    'yearlyPrice' => F::num('yearly_price'),
                    'duration' => F::enum('duration', ['monthly', 'quarterly', 'yearly']),
                    'enterprise' => F::bool('is_enterprise'),
                    'sortOrder' => F::col('sort_order', 'int'),
                    'modules' => F::expr("coalesce((select string_agg(m, ', ') from json_array_elements_text(t.modules::json) m), 'All modules')"),
                    'employees' => F::col('max_employees', 'int'),
                    'users' => F::col('max_users', 'int'),
                    'storage' => F::num('storage_limit'),
                    'trial' => F::bool('is_trial', ['Yes', 'No'], ['on', 'off']),
                    'trialDays' => F::col('trial_day', 'int'),
                    'ai' => F::bool('enable_chatgpt', ['Yes', 'No'], ['on', 'off']),
                    'isDefault' => F::bool('is_default'),
                    'companies' => F::expr("(select count(*) from users u where u.plan_id = t.id and u.type = 'company')", 'int'),
                    'description' => F::col('description'),
                ],
                'status' => F::statusBool('is_plan_enable', ['Enabled', 'Disabled'], ['on', 'off']),
                'form' => [
                    F::field('name', 'Plan name', 'text', ['required' => true]),
                    F::field('description', 'Description', 'textarea'),
                    F::field('price', 'Monthly price (₹)', 'money', ['required' => true]),
                    F::field('quarterlyPrice', 'Quarterly price (₹)', 'money', ['help' => 'Empty = 3 × monthly']),
                    F::field('yearlyPrice', 'Yearly price (₹)', 'money', ['help' => 'Empty = 12 × monthly']),
                    F::field('duration', 'Default duration', 'select', ['options' => ['Monthly', 'Quarterly', 'Yearly'], 'default' => 'Monthly']),
                    F::field('enterprise', 'Enterprise plan (contact sales, no online checkout)', 'switch', ['default' => 'No']),
                    F::field('sortOrder', 'Display order', 'number', ['default' => '0']),
                    F::field('employees', 'Max employees', 'number', ['required' => true, 'help' => '0 = unlimited']),
                    F::field('users', 'Max users', 'number', ['required' => true, 'help' => '0 = unlimited']),
                    F::field('storage', 'Storage limit (GB)', 'number', ['required' => true]),
                    F::field('trial', 'Free trial', 'switch', ['default' => 'No']),
                    F::field('trialDays', 'Trial days', 'number', ['showIf' => ['trial' => 'Yes']]),
                    F::field('ai', 'AI integration (ChatGPT)', 'switch', ['default' => 'No']),
                    F::field('isDefault', 'Default plan for new companies', 'switch', ['default' => 'No']),
                    F::field('status', 'Status', 'select', ['options' => ['Enabled', 'Disabled'], 'default' => 'Enabled']),
                ],
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
                    if (isset($row['name'])) {
                        $dupe = DB::table('plans')->whereRaw('lower(name) = lower(?)', [$row['name']])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
                        if ($dupe) {
                            throw ValidationException::withMessages(['name' => "A plan named {$row['name']} already exists."]);
                        }
                    }
                    if (($row['is_trial'] ?? null) === 'off') {
                        $row['trial_day'] = 0;
                    }
                    if ($creating) {
                        $row['duration'] ??= 'monthly';
                        $row['is_plan_enable'] ??= 'on';
                    }

                    return $row;
                },
                'afterSave' => function (int $id) {
                    if (DB::table('plans')->where('id', $id)->value('is_default')) {
                        DB::table('plans')->where('id', '!=', $id)->update(['is_default' => false]);
                    }
                },
                'delete' => function (int $id) {
                    $plan = DB::table('plans')->find($id);
                    if ($plan->is_default) {
                        throw ValidationException::withMessages(['_' => 'The default plan cannot be deleted. Make another plan the default first.']);
                    }
                    if (DB::table('users')->where('plan_id', $id)->exists()) {
                        throw ValidationException::withMessages(['_' => 'Companies are on this plan. Move them to another plan first (or disable the plan).']);
                    }
                    DB::table('plans')->where('id', $id)->delete();
                },
            ],

            'planRequests' => [
                'title' => 'Plan Requests', 'table' => 'plan_requests', 'platform' => true,
                'tenantActions' => ['read', 'create'], 'self' => null,
                'scope' => function ($q, ModuleEngine $e) {
                    if (! $e->ctx->isSuperAdmin()) {
                        $q->where('t.user_id', $e->ctx->companyId);
                    }
                },
                'dateFilter' => ['column' => 'created_at', 'label' => 'Requested'],
                'fields' => [
                    'company' => F::expr(self::employeeName('t.user_id')),
                    'plan' => F::ref('plans', 'plan_id', 'r.name', false),
                    'requestedBy' => F::expr('(select u.email from users u where u.id = t.user_id)'),
                    'requestedOn' => F::expr('t.created_at::date', 'date'),
                    'note' => F::col('message'),
                    'decidedOn' => F::expr('coalesce(t.approved_at, t.rejected_at)::date', 'date'),
                ],
                'status' => F::statusCol('status', $APPROVAL),
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                    if ($creating) {
                        $row['user_id'] = $e->ctx->companyId ?? $e->ctx->user->id;
                        $row['status'] = 'pending';
                        if (DB::table('plan_requests')->where('user_id', $row['user_id'])->where('status', 'pending')->exists()) {
                            throw ValidationException::withMessages(['plan' => 'There is already a pending plan request for this company.']);
                        }
                    }

                    return $row;
                },
                'rowActions' => [
                    'approve' => [
                        'label' => 'Approve', 'icon' => 'check', 'tone' => 'primary',
                        'visible' => fn (array $row) => $row['status'] === 'Pending',
                        'handle' => function (int $id) {
                            $request = \App\Models\PlanRequest::findOrFail($id);
                            $plan = \App\Models\Plan::findOrFail($request->plan_id);
                            $request->update(['status' => 'approved', 'approved_at' => now(), 'approved_by' => auth()->id()]);
                            DB::table('users')->where('id', $request->user_id)->update([
                                'plan_id' => $plan->id, 'plan_is_active' => 1, 'updated_at' => now(),
                                'plan_expire_date' => $plan->duration === 'yearly' ? now()->addYear() : now()->addMonth(),
                            ]);
                            \App\Models\PlanOrder::create([
                                'user_id' => $request->user_id, 'plan_id' => $plan->id, 'billing_cycle' => $plan->duration === 'yearly' ? 'yearly' : 'monthly',
                                'original_price' => 0, 'discount_amount' => 0, 'final_price' => 0, 'payment_method' => 'plan_request',
                                'status' => 'approved', 'ordered_at' => now(), 'processed_at' => now(), 'processed_by' => auth()->id(),
                                'notes' => 'Approved plan request #' . $id,
                            ]);

                            return "Approved — company moved to {$plan->name}";
                        },
                    ],
                    'reject' => [
                        'label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'confirm' => 'Reject this plan request?',
                        'visible' => fn (array $row) => $row['status'] === 'Pending',
                        'handle' => function (int $id) {
                            DB::table('plan_requests')->where('id', $id)->update(['status' => 'rejected', 'rejected_at' => now(), 'rejected_by' => auth()->id(), 'updated_at' => now()]);

                            return 'Plan request rejected';
                        },
                    ],
                ],
            ],

            'planOrders' => [
                'title' => 'Plan Orders', 'table' => 'plan_orders', 'platform' => true,
                'tenantActions' => ['read'], 'actions' => ['read', 'delete'], 'self' => null,
                'scope' => function ($q, ModuleEngine $e) {
                    if (! $e->ctx->isSuperAdmin()) {
                        $q->where('t.user_id', $e->ctx->companyId);
                    }
                },
                'dateFilter' => ['column' => 'ordered_at', 'label' => 'Ordered'],
                'fields' => [
                    'company' => F::expr(self::employeeName('t.user_id')),
                    'plan' => F::expr('(select p.name from plans p where p.id = t.plan_id)'),
                    'invoice' => F::col('order_number'),
                    'billing' => F::col('billing_cycle'),
                    'original' => F::num('original_price'),
                    'discount' => F::num('discount_amount'),
                    'final' => F::num('final_price'),
                    'coupon' => F::col('coupon_code'),
                    'orderedOn' => F::col('ordered_at', 'date'),
                    'paymentMethod' => F::col('payment_method'),
                    'notes' => F::col('notes'),
                ],
                'status' => F::statusCol(),
                'rowActions' => [
                    'approve' => [
                        'label' => 'Approve order', 'icon' => 'check', 'tone' => 'primary', 'ability' => 'read',
                        'visible' => fn (array $row, ModuleEngine $e) => $e->ctx->isSuperAdmin() && $row['status'] === 'Pending',
                        'handle' => function (int $id) {
                            \App\Models\PlanOrder::findOrFail($id)->approve(auth()->id());

                            return 'Order approved and plan activated';
                        },
                    ],
                    'reject' => [
                        'label' => 'Reject order', 'icon' => 'x', 'tone' => 'danger', 'ability' => 'read',
                        'visible' => fn (array $row, ModuleEngine $e) => $e->ctx->isSuperAdmin() && $row['status'] === 'Pending',
                        'fields' => [F::field('notes', 'Reason (optional)', 'textarea')],
                        'handle' => function (int $id, array $input) {
                            \App\Models\PlanOrder::findOrFail($id)->reject(auth()->id(), $input['notes'] ?? null);

                            return 'Order rejected';
                        },
                    ],
                ],
            ],

            // GST tax invoices raised for paid / approved plan orders (read-only; PDF from the drawer)
            'invoices' => [
                'title' => 'Invoices', 'table' => 'invoices', 'platform' => true, 'tenantActions' => ['read'], 'actions' => ['read'], 'self' => null,
                'scope' => function ($q, ModuleEngine $e) {
                    if (! $e->ctx->isSuperAdmin()) {
                        $q->where('t.company_id', $e->ctx->companyId ?? 0);
                    }
                },
                'dateFilter' => ['column' => 'invoice_date', 'label' => 'Invoice date'],
                'fields' => [
                    'number' => F::col('number'),
                    'company' => F::expr("(t.buyer::json->>'name')"),
                    'gstin' => F::expr("coalesce(t.buyer::json->>'gstin', 'Unregistered')"),
                    'plan' => F::col('plan_name'),
                    'cycle' => F::col('billing_cycle'),
                    'date' => F::col('invoice_date', 'date'),
                    'period' => F::expr("to_char(t.period_start, 'DD Mon YYYY') || coalesce(' – ' || to_char(t.period_end, 'DD Mon YYYY'), '')"),
                    'taxable' => F::expr('t.taxable_value', 'number'),
                    'gst' => F::expr('t.cgst + t.sgst + t.igst', 'number'),
                    'total' => F::expr('t.total', 'number'),
                    'paidVia' => F::col('payment_method'),
                ],
                'status' => F::statusConst('Paid'),
            ],

            'coupons' => [
                'title' => 'Coupons', 'table' => 'coupons', 'platform' => true, 'scope' => 'global', 'self' => null,
                'fields' => [
                    'name' => F::col('name'),
                    'code' => F::col('code'),
                    'codeType' => F::col('code_type'),
                    'type' => F::col('type'),
                    'value' => F::num('discount_amount'),
                    'minSpend' => F::num('minimum_spend'),
                    'maxSpend' => F::num('maximum_spend'),
                    'used' => F::expr('(select count(*) from plan_orders o where o.coupon_id = t.id)', 'int'),
                    'limit' => F::col('use_limit_per_coupon', 'int'),
                    'perUser' => F::col('use_limit_per_user', 'int'),
                    'expires' => F::date('expiry_date'),
                ],
                'status' => F::statusBool('status'),
                'form' => [
                    F::field('name', 'Coupon name', 'text', ['required' => true]),
                    F::field('codeType', 'Code', 'select', ['options' => ['Manual', 'Auto'], 'default' => 'Manual', 'help' => 'Auto generates an 8-character code.']),
                    F::field('code', 'Coupon code', 'text', ['showIf' => ['codeType' => 'Manual']]),
                    F::field('type', 'Discount type', 'select', ['options' => ['Percentage', 'Flat'], 'default' => 'Percentage', 'required' => true]),
                    F::field('value', 'Discount', 'number', ['required' => true, 'help' => 'Percent for percentage coupons, amount for flat ones.']),
                    F::field('minSpend', 'Minimum spend', 'money'),
                    F::field('maxSpend', 'Maximum spend', 'money'),
                    F::field('limit', 'Uses per coupon', 'number'),
                    F::field('perUser', 'Uses per company', 'number'),
                    F::field('expires', 'Expiry date', 'date'),
                    F::field('status', 'Status', 'select', ['options' => ['Active', 'Inactive'], 'default' => 'Active']),
                ],
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
                    if (($row['code_type'] ?? null) === 'auto' && ($creating || empty($row['code']))) {
                        do {
                            $row['code'] = strtoupper(Str::random(8));
                        } while (DB::table('coupons')->where('code', $row['code'])->exists());
                    }
                    if ($creating) {
                        $row['code_type'] ??= 'manual';
                        if (empty($row['code'])) {
                            throw ValidationException::withMessages(['code' => 'Enter a coupon code or choose Auto.']);
                        }
                    }
                    if (! empty($row['code'])) {
                        $row['code'] = strtoupper($row['code']);
                        if (DB::table('coupons')->where('code', $row['code'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                            throw ValidationException::withMessages(['code' => "Coupon code {$row['code']} already exists."]);
                        }
                    }
                    if (($row['type'] ?? null) === 'percentage' && isset($row['discount_amount']) && $row['discount_amount'] > 100) {
                        throw ValidationException::withMessages(['value' => 'A percentage discount cannot exceed 100.']);
                    }
                    if ($creating) {
                        $row['name'] ??= $row['code'];
                    }

                    return $row;
                },
            ],

            'currencies' => [
                'title' => 'Currencies', 'table' => 'currencies', 'platform' => true, 'tenantActions' => ['read'],
                'scope' => 'global', 'self' => null,
                'fields' => [
                    'name' => F::col('name'),
                    'code' => F::col('code'),
                    'symbol' => F::col('symbol'),
                    'description' => F::col('description'),
                    'rate' => F::none(),
                ],
                'status' => F::statusBool('is_default', ['Default', 'Standard']),
                'form' => [
                    F::field('name', 'Name', 'text', ['required' => true]),
                    F::field('code', 'Code', 'text', ['required' => true, 'help' => 'ISO code, e.g. INR']),
                    F::field('symbol', 'Symbol', 'text', ['required' => true]),
                    F::field('description', 'Description', 'textarea'),
                    F::field('status', 'Default currency', 'select', ['options' => ['Standard', 'Default'], 'default' => 'Standard']),
                ],
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
                    if (! empty($row['code'])) {
                        $row['code'] = strtoupper($row['code']);
                        if (DB::table('currencies')->where('code', $row['code'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                            throw ValidationException::withMessages(['code' => "Currency {$row['code']} already exists."]);
                        }
                    }

                    return $row;
                },
                'afterSave' => function (int $id) {
                    if (DB::table('currencies')->where('id', $id)->value('is_default')) {
                        DB::table('currencies')->where('id', '!=', $id)->update(['is_default' => false]);
                    }
                },
                'delete' => function (int $id) {
                    if (DB::table('currencies')->where('id', $id)->value('is_default')) {
                        throw ValidationException::withMessages(['_' => 'The default currency cannot be deleted.']);
                    }
                    DB::table('currencies')->where('id', $id)->delete();
                },
            ],

            'referral' => [
                'title' => 'Referrals', 'table' => 'referrals', 'platform' => true, 'tenantActions' => ['read'],
                'actions' => ['read', 'delete'], 'self' => null,
                'scope' => function ($q, ModuleEngine $e) {
                    if (! $e->ctx->isSuperAdmin()) {
                        $q->where('t.company_id', $e->ctx->companyId); // commissions this company earned
                    }
                },
                'dateFilter' => ['column' => 'created_at', 'label' => 'Date'],
                'fields' => [
                    // referrals.company_id = the referring company, referrals.user_id = the referred company
                    'referrer' => F::expr(self::employeeName('t.company_id')),
                    'referee' => F::expr(self::employeeName('t.user_id')),
                    'plan' => F::expr('(select p.name from plans p where p.id = t.plan_id)'),
                    'commission' => F::num('commission_percentage'),
                    'reward' => F::num('amount'),
                    'date' => F::expr('t.created_at::date', 'date'),
                ],
                'status' => F::statusConst('Earned'),
            ],

            'payoutRequests' => [
                'title' => 'Payout Requests', 'table' => 'payout_requests', 'platform' => true,
                'tenantActions' => ['read', 'create'], 'self' => null,
                'scope' => function ($q, ModuleEngine $e) {
                    if (! $e->ctx->isSuperAdmin()) {
                        $q->where('t.company_id', $e->ctx->companyId);
                    }
                },
                'dateFilter' => ['column' => 'created_at', 'label' => 'Requested'],
                'fields' => [
                    'company' => F::expr(self::employeeName('t.company_id')),
                    'amount' => F::num('amount'),
                    'requestedOn' => F::expr('t.created_at::date', 'date'),
                    'notes' => F::col('notes'),
                    'balance' => F::expr("(select coalesce(sum(r.amount), 0) from referrals r where r.company_id = t.company_id) - (select coalesce(sum(p.amount), 0) from payout_requests p where p.company_id = t.company_id and p.status in ('pending', 'approved'))", 'number'),
                ],
                'status' => F::statusCol(),
                'form' => [F::field('amount', 'Amount', 'money', ['required' => true, 'help' => 'Must not exceed your available referral balance.'])],
                'create' => function (array $input, ModuleEngine $e): int {
                    if ($e->ctx->isSuperAdmin()) {
                        throw ValidationException::withMessages(['_' => 'Payout requests are filed by companies.']);
                    }
                    $amount = (float) ($input['amount'] ?? 0);
                    $settings = \App\Models\ReferralSetting::current();
                    $earned = (float) DB::table('referrals')->where('company_id', $e->ctx->companyId)->sum('amount');
                    $requested = (float) DB::table('payout_requests')->where('company_id', $e->ctx->companyId)->whereIn('status', ['pending', 'approved'])->sum('amount');
                    if ($amount < 1) {
                        throw ValidationException::withMessages(['amount' => 'Enter an amount of at least 1.']);
                    }
                    if ($amount > $earned - $requested) {
                        throw ValidationException::withMessages(['amount' => 'Insufficient balance. Available: ' . number_format($earned - $requested, 2)]);
                    }
                    if ($amount < (float) $settings->threshold_amount) {
                        throw ValidationException::withMessages(['amount' => 'The minimum payout is ' . number_format((float) $settings->threshold_amount, 2)]);
                    }

                    return (int) DB::table('payout_requests')->insertGetId([
                        'company_id' => $e->ctx->companyId, 'amount' => $amount, 'status' => 'pending',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                },
                'rowActions' => [
                    'approve' => [
                        'label' => 'Approve payout', 'icon' => 'check', 'tone' => 'primary',
                        'visible' => fn (array $row, ModuleEngine $e) => $e->ctx->isSuperAdmin() && $row['status'] === 'Pending',
                        'handle' => function (int $id) {
                            DB::table('payout_requests')->where('id', $id)->update(['status' => 'approved', 'updated_at' => now()]);

                            return 'Payout approved';
                        },
                    ],
                    'reject' => [
                        'label' => 'Reject payout', 'icon' => 'x', 'tone' => 'danger',
                        'visible' => fn (array $row, ModuleEngine $e) => $e->ctx->isSuperAdmin() && $row['status'] === 'Pending',
                        'fields' => [F::field('notes', 'Reason (optional)', 'textarea')],
                        'handle' => function (int $id, array $input) {
                            DB::table('payout_requests')->where('id', $id)->update(['status' => 'rejected', 'notes' => $input['notes'] ?? null, 'updated_at' => now()]);

                            return 'Payout rejected';
                        },
                    ],
                ],
            ],

            // public landing page: contact-form enquiries and newsletter sign-ups (read and delete only)
            'enquiries' => [
                'title' => 'Enquiries', 'table' => 'contacts', 'platform' => true, 'scope' => 'global', 'self' => null,
                'actions' => ['read', 'delete'],
                'fields' => [
                    'name' => F::col('name'),
                    'email' => F::col('email'),
                    'subject' => F::col('subject'),
                    'message' => F::col('message'),
                    'received' => F::expr('t.created_at::date', 'date'),
                ],
                'status' => F::statusConst('New'),
            ],
            'subscribers' => [
                'title' => 'Newsletter Subscribers', 'table' => 'newsletter_subscribers', 'platform' => true, 'scope' => 'global', 'self' => null,
                'actions' => ['read', 'delete'],
                'fields' => [
                    'email' => F::col('email'),
                    'source' => F::col('source'),
                    'subscribed' => F::expr('t.created_at::date', 'date'),
                ],
                'status' => F::statusConst('Subscribed'),
            ],

            'customPages' => [
                'title' => 'Custom Pages', 'table' => 'landing_page_custom_pages', 'platform' => true,
                'scope' => 'global', 'self' => null,
                'fields' => [
                    'title' => F::col('title'),
                    'slug' => F::col('slug'),
                    'metaTitle' => F::col('meta_title'),
                    'metaDescription' => F::col('meta_description'),
                    'sortOrder' => F::col('sort_order', 'int'),
                    'content' => F::col('content'),
                    'updated' => F::expr('t.updated_at::date', 'date'),
                ],
                'status' => F::statusBool('is_active', ['Published', 'Hidden']),
                'form' => [
                    F::field('title', 'Title', 'text', ['required' => true]),
                    F::field('slug', 'Slug', 'text', ['help' => 'URL part, e.g. privacy-policy. Generated from the title when empty.']),
                    F::field('content', 'Content (HTML allowed)', 'textarea', ['required' => true]),
                    F::field('metaTitle', 'Meta title', 'text'),
                    F::field('metaDescription', 'Meta description', 'textarea'),
                    F::field('sortOrder', 'Sort order', 'number', ['default' => '0']),
                    F::field('status', 'Visibility', 'select', ['options' => ['Published', 'Hidden'], 'default' => 'Published']),
                ],
                'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
                    if (array_key_exists('slug', $row) || $creating) {
                        $slug = Str::slug((string) ($row['slug'] ?? '') ?: (string) ($row['title'] ?? ''));
                        if ($slug === '') {
                            throw ValidationException::withMessages(['slug' => 'Enter a title or slug.']);
                        }
                        if (DB::table('landing_page_custom_pages')->where('slug', $slug)->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                            throw ValidationException::withMessages(['slug' => "The slug '{$slug}' is already used."]);
                        }
                        $row['slug'] = $slug;
                    }

                    return $row;
                },
            ],

            'emailTemplates' => [
                'title' => 'Email Templates', 'table' => 'email_templates', 'platform' => true, 'tenantActions' => ['read'],
                'actions' => ['read', 'update'], 'scope' => 'global', 'self' => null,
                'fields' => [
                    'name' => F::col('name'),
                    'category' => F::col('from'),
                    'subject' => F::expr("(select l.subject from email_template_langs l where l.parent_id = t.id order by (l.lang = 'en') desc limit 1)"),
                    'body' => F::expr("(select l.content from email_template_langs l where l.parent_id = t.id order by (l.lang = 'en') desc limit 1)"),
                    'languages' => F::expr("(select string_agg(l.lang, ', ' order by l.lang) from email_template_langs l where l.parent_id = t.id)"),
                ],
                'status' => F::statusConst('Active'),
                'form' => [
                    F::field('name', 'Template', 'text', ['required' => true]),
                    F::field('category', 'From (sender name)', 'text'),
                    F::field('lang', 'Language', 'select', ['options' => fn () => DB::table('email_template_langs')->distinct()->orderBy('lang')->pluck('lang')->all() ?: ['en'], 'default' => 'en', 'mode' => 'edit']),
                    F::field('subject', 'Subject', 'text', ['required' => true, 'help' => 'Placeholders such as {user_name} or {app_name} are replaced when the email is sent.']),
                    F::field('body', 'Body (HTML)', 'textarea', ['required' => true]),
                ],
                'update' => function (int $id, array $input) {
                    $tpl = array_filter(['name' => $input['name'] ?? null, 'from' => $input['category'] ?? null], fn ($v) => $v !== null && $v !== '');
                    if ($tpl) {
                        DB::table('email_templates')->where('id', $id)->update($tpl + ['updated_at' => now()]);
                    }
                    $lang = preg_match('/^[a-z]{2}(-[a-z]{2})?$/i', (string) ($input['lang'] ?? '')) ? (string) $input['lang'] : 'en';
                    $content = array_filter(['subject' => $input['subject'] ?? null, 'content' => $input['body'] ?? null], fn ($v) => $v !== null && $v !== '');
                    if ($content) {
                        $updated = DB::table('email_template_langs')->where('parent_id', $id)->where('lang', $lang)
                            ->update($content + ['updated_at' => now()]);
                        if (! $updated) {
                            DB::table('email_template_langs')->insert($content + [
                                'parent_id' => $id, 'lang' => $lang, 'subject' => $content['subject'] ?? '', 'content' => $content['content'] ?? '',
                                'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }
                    }
                },
            ],
            'permissions' => [
                'title' => 'Permissions', 'table' => 'permissions', 'platform' => true, 'actions' => ['read'],
                'scope' => 'global', 'self' => null,
                'fields' => [
                    'name' => F::col('name'),
                    'group' => F::col('module'),
                    'guard' => F::col('guard_name'),
                    'description' => F::expr('coalesce(t.description, t.label)'),
                ],
                'status' => F::statusConst('Active'),
            ],
        ];

        // Phase 2: effective-dated edits of policies / configuration wrap the final definitions
        return EffectiveDating::apply(RequestHistory::apply(Holidays::apply(EmployeePrivacy::apply(SupportAccess::apply(Privacy::apply(AssetManagement::apply(Performance::apply(TravelExpense::apply(Payroll::apply(LeaveEngine::apply(Attendance::apply(Lifecycle::apply(Onboarding::apply(DocumentCenter::apply(EmployeeMaster::apply(OrgSetup::apply(CompanyFeatures::apply($defs))))))))))))))))));
    }
}
