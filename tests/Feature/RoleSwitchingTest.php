<?php

use App\Api\ActiveRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| Multi-role switching
|--------------------------------------------------------------------------
| One account, several assigned roles, one active role at a time. These tests exercise the real
| HTTP endpoints (login → switch → modules/dashboard/attendance) so the permission isolation is
| verified end to end, not just at the model layer.
*/

function rsCompany(string $email = 'owner@acme.test'): User
{
    return User::create([
        'name' => 'Acme Owner',
        'email' => $email,
        'password' => Hash::make('password'),
        'type' => 'company',
        'status' => 'active',
        'created_by' => 0,
        'lang' => 'en',
    ]);
}

function rsRole(User $company, string $name, array $permissions = []): Role
{
    $role = Role::create([
        'name' => $name,
        'label' => ucwords(str_replace(['-', '_'], ' ', $name)),
        'guard_name' => 'web',
        'created_by' => $company->id,
    ]);

    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    if ($permissions) {
        $role->syncPermissions($permissions);
    }

    return $role;
}

function rsUser(User $company, string $type, array $roles = [], array $attributes = []): User
{
    $user = User::create(array_merge([
        'name' => ucfirst($type) . ' User',
        'email' => $type . uniqid() . '@acme.test',
        'password' => Hash::make('password'),
        'type' => $type,
        'status' => 'active',
        'created_by' => $company->id,
        'lang' => 'en',
    ], $attributes));

    foreach ($roles as $role) {
        $user->assignRole($role);
    }

    return $user;
}

function rsEmployee(User $user): void
{
    DB::table('employees')->insert([
        'user_id' => $user->id,
        'employee_id' => 'EMP-' . $user->id,
        'created_by' => $user->created_by,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/** Each test request is a fresh HTTP request on the server, so drop the cached guard. */
function rsFreshRequest(): void
{
    app('auth')->forgetGuards();
}

/** A bearer header for an existing user, primed exactly like a normal login. */
function rsAuth(User $user): array
{
    $token = $user->createToken('test');
    ActiveRole::primeSession($user, $token->accessToken);

    return ['Authorization' => 'Bearer ' . $token->plainTextToken];
}

// ------------------------------------------------------------------ A. existing single-role user

test('a single-role user keeps their access and sees no extra role', function () {
    $company = rsCompany();
    $hrRole = rsRole($company, 'hr', ['view-employees', 'manage-employees']);
    $hr = rsUser($company, 'hr', [$hrRole]);

    $login = $this->postJson('/api/v1/auth/login', ['email' => $hr->email, 'password' => 'password'])
        ->assertOk();

    expect($login->json('user.activeRole'))->toBe('hr')
        ->and($login->json('user.role'))->toBe('HR')
        ->and(collect($login->json('user.roles'))->pluck('name')->all())->toBe(['hr'])
        ->and($login->json('user.canClock'))->toBeFalse();

    $headers = ['Authorization' => 'Bearer ' . $login->json('token')];

    $this->getJson('/api/v1/modules', $headers)
        ->assertOk()
        ->assertJsonPath('modules.employees.read', true)
        ->assertJsonPath('pages.clock', false);

    // no employee profile → Employee mode is not even offered
    $this->putJson('/api/v1/auth/active-role', ['role' => 'employee'], $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors('role');
});

// ------------------------------------------------------------------ B. HR + Employee

test('an HR user can switch to Employee mode and back without logging out', function () {
    $company = rsCompany();
    $hrRole = rsRole($company, 'hr', [
        'view-employees', 'manage-employees', 'create-employees',
        'view-departments', 'manage-departments', 'create-departments', 'clock-in-out',
    ]);
    $employeeRole = rsRole($company, 'employee', ['clock-in-out']);
    $hr = rsUser($company, 'hr', [$hrRole, $employeeRole]);
    rsEmployee($hr);

    $headers = rsAuth($hr);

    // HR mode
    $this->getJson('/api/v1/auth/me', $headers)
        ->assertOk()
        ->assertJsonPath('user.activeRole', 'hr')
        ->assertJsonPath('user.role', 'HR')
        ->assertJsonPath('user.canClock', true)
        ->assertJsonCount(2, 'user.roles');

    $this->getJson('/api/v1/modules', $headers)
        ->assertOk()
        ->assertJsonPath('modules.departments.read', true)
        ->assertJsonPath('pages.clock', true);

    $this->getJson('/api/v1/dashboard', $headers)
        ->assertOk()
        ->assertJsonPath('kpis.0.label', 'Total employees');

    // switch
    $this->putJson('/api/v1/auth/active-role', ['role' => 'employee'], $headers)
        ->assertOk()
        ->assertJsonPath('user.activeRole', 'employee')
        ->assertJsonPath('user.role', 'Employee');

    // Employee mode genuinely uses the employee permission set: the HR *write* permissions do not
    // leak in (employees may read company master data, but every write needs the role's permission)
    $this->getJson('/api/v1/modules', $headers)
        ->assertOk()
        ->assertJsonPath('modules.departments.update', false)
        ->assertJsonPath('modules.departments.create', false)
        ->assertJsonPath('modules.users.read', false)
        ->assertJsonPath('pages.clock', true);

    // the personal dashboard replaces the company one
    $this->getJson('/api/v1/dashboard', $headers)
        ->assertOk()
        ->assertJsonPath('kpis.0.label', 'Days present');

    // attendance is recorded against the linked employee id
    $this->postJson('/api/v1/attendance/clock-in', [], $headers)->assertOk();
    expect(DB::table('attendance_records')->where('employee_id', $hr->id)->where('date', now()->toDateString())->exists())->toBeTrue();

    $this->getJson('/api/v1/attendance/today', $headers)
        ->assertOk()
        ->assertJsonPath('canClock', true);
    expect($this->getJson('/api/v1/attendance/today', $headers)->json('record.checkIn'))->not->toBeNull();

    // HR-only write is refused while Employee is active
    $this->postJson('/api/v1/modules/departments', ['name' => 'Finance'], $headers)->assertStatus(403);

    // switch back
    $this->putJson('/api/v1/auth/active-role', ['role' => 'hr'], $headers)
        ->assertOk()
        ->assertJsonPath('user.activeRole', 'hr')
        ->assertJsonPath('user.role', 'HR');

    $this->getJson('/api/v1/dashboard', $headers)
        ->assertOk()
        ->assertJsonPath('kpis.0.label', 'Total employees');

    // HR permissions are back
    $this->postJson('/api/v1/modules/departments', ['name' => 'Finance'], $headers)->assertCreated();
});

test('manager and employee roles keep their own scopes when switching', function () {
    $company = rsCompany();
    $managerRole = rsRole($company, 'manager', ['view-departments', 'manage-any-departments', 'edit-departments', 'view-leave-applications']);
    $employeeRole = rsRole($company, 'employee', ['clock-in-out']);
    $manager = rsUser($company, 'manager', [$managerRole, $employeeRole]);
    rsEmployee($manager);

    $headers = rsAuth($manager);

    $this->getJson('/api/v1/modules', $headers)->assertJsonPath('modules.departments.read', true);

    $this->putJson('/api/v1/auth/active-role', ['role' => 'employee'], $headers)
        ->assertOk()
        ->assertJsonPath('user.role', 'Employee');

    $this->getJson('/api/v1/modules', $headers)
        ->assertJsonPath('modules.departments.update', false)
        ->assertJsonPath('modules.users.read', false);

    $this->putJson('/api/v1/auth/active-role', ['role' => 'manager'], $headers)
        ->assertOk()
        ->assertJsonPath('user.role', 'HR'); // manager maps to the staff tier, like before
    $this->getJson('/api/v1/modules', $headers)
        ->assertJsonPath('modules.departments.update', true);
});

// ------------------------------------------------------------------ D. security

test('switching to a role the user does not hold is rejected', function () {
    $company = rsCompany();
    $hrRole = rsRole($company, 'hr', ['view-employees']);
    $managerRole = rsRole($company, 'manager', ['view-employees']);
    $hr = rsUser($company, 'hr', [$hrRole]);
    rsEmployee($hr);

    $this->putJson('/api/v1/auth/active-role', ['role' => 'manager'], rsAuth($hr))
        ->assertStatus(422)
        ->assertJsonValidationErrors('role');
});

test('switching to another company role is rejected', function () {
    $a = rsCompany('a@acme.test');
    $b = rsCompany('b@acme.test');
    $foreign = rsRole($b, 'accountant', ['view-employees']);

    $hr = rsUser($a, 'hr', [rsRole($a, 'hr', ['view-employees'])]);
    rsEmployee($hr);
    // simulate a stale cross-tenant assignment row
    DB::table('model_has_roles')->insert([
        'role_id' => $foreign->id,
        'model_type' => User::class,
        'model_id' => $hr->id,
    ]);

    $this->putJson('/api/v1/auth/active-role', ['role' => 'accountant'], rsAuth($hr))
        ->assertStatus(422)
        ->assertJsonValidationErrors('role');
});

test('disabled accounts and invalid role values cannot switch', function () {
    $company = rsCompany();
    $hr = rsUser($company, 'hr', [
        rsRole($company, 'hr', ['view-employees']),
        rsRole($company, 'employee', ['clock-in-out']),
    ]);
    rsEmployee($hr);
    $headers = rsAuth($hr);

    $this->putJson('/api/v1/auth/active-role', ['role' => ''], $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors('role');

    $this->putJson('/api/v1/auth/active-role', ['role' => 'nonsense'], $headers)
        ->assertStatus(422);

    DB::table('users')->where('id', $hr->id)->update(['status' => 'inactive']);

    $this->putJson('/api/v1/auth/active-role', ['role' => 'employee'], $headers)
        ->assertStatus(403);
});

test('an employee cannot reach HR data in employee mode', function () {
    $company = rsCompany();
    $hrRole = rsRole($company, 'hr', ['view-employees', 'manage-employees', 'view-users', 'manage-users']);
    $employeeRole = rsRole($company, 'employee', ['clock-in-out']);
    $hr = rsUser($company, 'hr', [$hrRole, $employeeRole]);
    rsEmployee($hr);
    $headers = rsAuth($hr);

    $this->putJson('/api/v1/auth/active-role', ['role' => 'employee'], $headers)->assertOk();

    // the company-wide user directory is hidden for employees
    $this->getJson('/api/v1/modules/users', $headers)->assertStatus(403);
    // and so is creating company structure
    $this->postJson('/api/v1/modules/departments', ['name' => 'Finance'], $headers)->assertStatus(403);
    // employees only ever read their own employee row
    $other = rsUser($company, 'employee', [$employeeRole]);
    rsEmployee($other);
    $rows = $this->getJson('/api/v1/modules/employees?pageSize=50', $headers)->assertOk()->json('items');
    expect(collect($rows)->pluck('email')->unique()->all())->toBe([$hr->email]);
});

test('an approver cannot approve their own leave request', function () {
    $company = rsCompany();
    $hrRole = rsRole($company, 'hr', ['edit-leave-applications', 'view-leave-applications', 'approve-leave-applications']);
    $hr = rsUser($company, 'hr', [$hrRole]);
    rsEmployee($hr);

    $leaveType = DB::table('leave_types')->insertGetId([
        'name' => 'Annual', 'created_by' => $company->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $policy = DB::table('leave_policies')->insertGetId([
        'name' => 'Default', 'leave_type_id' => $leaveType, 'created_by' => $company->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $leaveId = DB::table('leave_applications')->insertGetId([
        'employee_id' => $hr->id,
        'leave_type_id' => $leaveType,
        'leave_policy_id' => $policy,
        'start_date' => now()->toDateString(),
        'end_date' => now()->toDateString(),
        'total_days' => 1,
        'reason' => 'Family',
        'status' => 'pending',
        'created_by' => $hr->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->postJson("/api/v1/modules/leave/{$leaveId}/actions/approve", ['comments' => 'ok'], rsAuth($hr))
        ->assertStatus(422);

    expect(DB::table('leave_applications')->where('id', $leaveId)->value('status'))->toBe('pending');
});

// ------------------------------------------------------------------ E. persistence

test('the active role survives a refresh, a re-login and does not move another session', function () {
    $company = rsCompany();
    $hrRole = rsRole($company, 'hr', ['view-employees']);
    $employeeRole = rsRole($company, 'employee', ['clock-in-out']);
    $hr = rsUser($company, 'hr', [$hrRole, $employeeRole]);
    rsEmployee($hr);

    $first = rsAuth($hr);
    $otherDevice = rsAuth($hr);
    $firstToken = substr($first['Authorization'], 7);
    $secondToken = substr($otherDevice['Authorization'], 7);

    $this->putJson('/api/v1/auth/active-role', ['role' => 'employee'], $first)->assertOk();

    // the choice is stored on this session only
    $idOf = fn (string $plain) => (int) explode('|', $plain)[0];
    expect(DB::table('personal_access_tokens')->where('id', $idOf($firstToken))->value('active_role'))->toBe('employee')
        ->and(DB::table('personal_access_tokens')->where('id', $idOf($secondToken))->value('active_role'))->toBe('hr');

    // refresh of the first session
    rsFreshRequest();
    $this->getJson('/api/v1/auth/me', $first)->assertJsonPath('user.activeRole', 'employee');
    // the second session keeps its own role
    rsFreshRequest();
    $this->getJson('/api/v1/auth/me', $otherDevice)->assertJsonPath('user.activeRole', 'hr');
    // the saved preference is what a fresh login starts with
    rsFreshRequest();
    $this->postJson('/api/v1/auth/login', ['email' => $hr->email, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('user.activeRole', 'employee');
});

// ------------------------------------------------------------------ F. existing behaviour

test('company admins and super admins keep their single platform role', function () {
    $company = rsCompany();
    (function () use ($company) {
        $companyRole = Role::firstOrCreate(['name' => 'company', 'guard_name' => 'web'], ['label' => 'Company', 'created_by' => null]);
        $company->assignRole($companyRole);
    })();

    rsFreshRequest();
    $this->getJson('/api/v1/auth/me', rsAuth($company))
        ->assertOk()
        ->assertJsonPath('user.role', 'Company Admin')
        ->assertJsonPath('user.activeRole', 'company');

    $superadmin = User::create([
        'name' => 'Platform', 'email' => 'root@platform.test', 'password' => Hash::make('password'),
        'type' => 'superadmin', 'status' => 'active', 'created_by' => 0, 'lang' => 'en',
    ]);
    $superRole = Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web'], ['label' => 'Super Admin', 'created_by' => null]);
    $superadmin->assignRole($superRole);

    rsFreshRequest();
    $this->getJson('/api/v1/auth/me', rsAuth($superadmin))
        ->assertOk()
        ->assertJsonPath('user.role', 'Super Admin')
        ->assertJsonCount(1, 'user.roles');

    rsFreshRequest();
    $this->putJson('/api/v1/auth/active-role', ['role' => 'employee'], rsAuth($superadmin))
        ->assertStatus(403);
});

test('super admin impersonation still issues a working token', function () {
    $company = rsCompany();
    $superadmin = User::create([
        'name' => 'Platform', 'email' => 'root@platform.test', 'password' => Hash::make('password'),
        'type' => 'superadmin', 'status' => 'active', 'created_by' => 0, 'lang' => 'en',
    ]);
    $superRole = Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web'], ['label' => 'Super Admin', 'created_by' => null]);
    $superadmin->assignRole($superRole);

    rsFreshRequest();
    $res = $this->postJson('/api/v1/auth/impersonate/' . $company->id, [], rsAuth($superadmin))->assertOk();
    $headers = ['Authorization' => 'Bearer ' . $res->json('token')];

    rsFreshRequest();
    $this->getJson('/api/v1/auth/me', $headers)
        ->assertOk()
        ->assertJsonPath('user.id', $company->id)
        ->assertJsonPath('user.role', 'Company Admin');
});

// ------------------------------------------------------------------ 6. HR → employee linking

test('an HR user can be linked to a new employee profile without a second account', function () {
    $company = rsCompany();
    $hrRole = rsRole($company, 'hr', ['view-employees', 'manage-employees', 'create-employees']);
    $employeeRole = rsRole($company, 'employee', ['clock-in-out']);
    $hr = rsUser($company, 'hr', [$hrRole]);
    $usersBefore = DB::table('users')->count();

    $this->postJson('/api/v1/modules/employees', [
        'account' => $hr->name, // "Link existing user account"
        'name' => $hr->name,
        'email' => $hr->email,
        'department' => 'Operations',
        'designation' => 'HR Executive',
    ], rsAuth($hr))->assertCreated();

    // one account, one profile, and the HR role was preserved
    expect(DB::table('users')->count())->toBe($usersBefore)
        ->and(DB::table('employees')->where('user_id', $hr->id)->count())->toBe(1)
        ->and($hr->fresh()->hasRole('hr'))->toBeTrue()
        ->and($hr->fresh()->hasRole('employee'))->toBeTrue();

    // and the account can now switch into Employee mode
    $this->putJson('/api/v1/auth/active-role', ['role' => 'employee'], rsAuth($hr))
        ->assertOk()
        ->assertJsonPath('user.activeRole', 'employee');
});

test('editing a user with "Also an employee" links the profile and adds the role', function () {
    $company = rsCompany();
    $hrRole = rsRole($company, 'hr', ['view-users', 'manage-users', 'edit-users']);
    $employeeRole = rsRole($company, 'employee', ['clock-in-out']);
    $target = rsUser($company, 'hr', [$hrRole], ['name' => 'Dana HR']);

    $this->patchJson('/api/v1/modules/users/' . $target->id, [
        'alsoEmployee' => 'Yes',
        'department' => 'People',
        'designation' => 'HR Partner',
        'joined' => now()->toDateString(),
    ], rsAuth($target))->assertOk();

    $profile = DB::table('employees')->where('user_id', $target->id)->first();
    expect($profile)->not->toBeNull()
        ->and($target->fresh()->hasRole('hr'))->toBeTrue()
        ->and($target->fresh()->hasRole('employee'))->toBeTrue();

    // turning the switch off never deletes the profile
    $this->patchJson('/api/v1/modules/users/' . $target->id, ['alsoEmployee' => 'No'], rsAuth($target))->assertOk();
    expect(DB::table('employees')->where('user_id', $target->id)->count())->toBe(1);

    // the explicit unlink action is blocked while history exists… (none here, so it succeeds)
    $res = $this->postJson('/api/v1/modules/users/' . $target->id . '/actions/unlinkEmployee', [], rsAuth($target))
        ->assertOk();
    expect(DB::table('employees')->where('user_id', $target->id)->count())->toBe(0)
        ->and($target->fresh()->hasRole('hr'))->toBeTrue();
});
