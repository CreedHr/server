<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Demo data for EVERY module of ONE company: company@example.com.
 *
 *   php artisan db:seed --class=CompanyDemoDataSeeder --force
 *
 * - Only touches the company@example.com workspace. Other companies on the server are never read
 *   or written (unlike the per-module seeders, which loop over every company).
 * - Safe to re-run: every row is matched on a natural key (name, code, employee + date…) and
 *   skipped when it already exists, so a second run adds nothing.
 * - Schema tolerant: values for columns that do not exist on the server are dropped, a missing
 *   table skips that block, and one failing module is reported without stopping the others.
 * - All demo logins use the password "password".
 */
class CompanyDemoDataSeeder extends Seeder
{
    private const COMPANY_EMAIL = 'company@example.com';

    private const PASSWORD = 'password';

    /**
     * Demo people: [name, email, role, department, designation, basic salary, gender].
     * The first one keeps the employee@example.com login used elsewhere in the project.
     */
    private const PEOPLE = [
        ['Aarav Sharma', 'employee@example.com', 'employee', 'Information Technology', 'Software Engineer', 55000, 'male'],
        ['Priya Patel', 'priya.patel@example.com', 'hr', 'Human Resources', 'HR Manager', 70000, 'female'],
        ['Rohan Mehta', 'rohan.mehta@example.com', 'manager', 'Information Technology', 'Engineering Manager', 95000, 'male'],
        ['Ananya Iyer', 'ananya.iyer@example.com', 'employee', 'Finance', 'Accountant', 42000, 'female'],
        ['Vikram Singh', 'vikram.singh@example.com', 'employee', 'Sales', 'Sales Executive', 35000, 'male'],
        ['Sneha Reddy', 'sneha.reddy@example.com', 'employee', 'Marketing', 'Marketing Specialist', 45000, 'female'],
        ['Karan Malhotra', 'karan.malhotra@example.com', 'employee', 'Information Technology', 'Senior Software Engineer', 80000, 'male'],
        ['Neha Gupta', 'neha.gupta@example.com', 'hr', 'Human Resources', 'HR Executive', 38000, 'female'],
        ['Arjun Nair', 'arjun.nair@example.com', 'employee', 'Operations', 'Operations Executive', 32000, 'male'],
        ['Pooja Desai', 'pooja.desai@example.com', 'manager', 'Finance', 'Finance Manager', 85000, 'female'],
        ['Rahul Verma', 'rahul.verma@example.com', 'manager', 'Sales', 'Sales Manager', 75000, 'male'],
        ['Divya Kapoor', 'divya.kapoor@example.com', 'employee', 'Marketing', 'Content Writer', 30000, 'female'],
    ];

    private int $cid;

    private User $company;

    /** @var array<string, string[]> */
    private array $columns = [];

    /** @var array<string, int> rows inserted per table during this run */
    private array $inserted = [];

    public function run(): void
    {
        $company = User::where('email', self::COMPANY_EMAIL)->first();

        if (! $company) {
            $this->command?->error('No user with email ' . self::COMPANY_EMAIL . ' — nothing seeded.');

            return;
        }

        if ($company->type !== 'company') {
            $this->command?->warn(self::COMPANY_EMAIL . " has type '{$company->type}', expected 'company'. Seeding it anyway.");
        }

        $this->company = $company;
        $this->cid = (int) $company->id;

        $this->command?->info("Seeding demo data for {$company->name} <{$company->email}> (id {$this->cid})");

        $modules = [
            'Roles' => fn () => $this->seedRoles(),
            'Organisation (branches, departments, designations, document types)' => fn () => $this->seedOrganisation(),
            'People (users + employee profiles)' => fn () => $this->seedPeople(),
            'Attendance setup (shifts, policies)' => fn () => $this->seedAttendanceSetup(),
            'Attendance records, regularisations, time entries' => fn () => $this->seedAttendance(),
            'Leave (types, policies, balances, applications)' => fn () => $this->seedLeave(),
            'Work from home' => fn () => $this->seedWfh(),
            'Holidays' => fn () => $this->seedHolidays(),
            'Announcements' => fn () => $this->seedAnnouncements(),
            'Payroll (components, salaries, runs, payslips)' => fn () => $this->seedPayroll(),
            'Lifecycle (awards, promotions, resignations, terminations, warnings, trips, complaints, transfers)' => fn () => $this->seedLifecycle(),
            'Assets' => fn () => $this->seedAssets(),
            'Performance (indicators, goals, review cycles, reviews)' => fn () => $this->seedPerformance(),
            'Training' => fn () => $this->seedTraining(),
            'Recruitment setup (categories, types, locations, sources, pipeline)' => fn () => $this->seedRecruitmentSetup(),
            'Recruitment (requisitions, postings, candidates, interviews, offers, onboarding)' => fn () => $this->seedRecruitment(),
            'Campus hiring' => fn () => $this->seedCampus(),
            'Contracts' => fn () => $this->seedContracts(),
            'Documents' => fn () => $this->seedDocuments(),
            'Meetings' => fn () => $this->seedMeetings(),
        ];

        foreach ($modules as $label => $callback) {
            $this->module($label, $callback);
        }

        $this->summary();
    }

    // ------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------

    /** Run one module inside a transaction; a failure is rolled back and reported. */
    private function module(string $label, callable $callback): void
    {
        $before = array_sum($this->inserted);
        $snapshot = $this->inserted;

        try {
            DB::transaction(fn () => $callback());
            $added = array_sum($this->inserted) - $before;
            $this->command?->info("  ✓ {$label}" . ($added ? " (+{$added} rows)" : ' (already seeded)'));
        } catch (\Throwable $e) {
            $this->inserted = $snapshot;
            $this->command?->warn("  ✗ {$label}: " . Str::limit($e->getMessage(), 400));
        }
    }

    private function hasTable(string $table): bool
    {
        return Schema::hasTable($table);
    }

    /** @return string[] */
    private function cols(string $table): array
    {
        return $this->columns[$table] ??= Schema::getColumnListing($table);
    }

    private function hasCol(string $table, string $column): bool
    {
        return in_array($column, $this->cols($table), true);
    }

    /** Keep only real columns, add tenant + timestamps, encode arrays as JSON. */
    private function prepare(string $table, array $data): array
    {
        $cols = $this->cols($table);

        foreach (['created_by', 'company_id'] as $tenant) {
            if (in_array($tenant, $cols, true) && ! array_key_exists($tenant, $data)) {
                $data[$tenant] = $this->cid;
            }
        }

        $now = now();
        foreach (['created_at', 'updated_at'] as $stamp) {
            if (in_array($stamp, $cols, true) && ! array_key_exists($stamp, $data)) {
                $data[$stamp] = $now;
            }
        }

        $row = [];
        foreach ($data as $key => $value) {
            if (! in_array($key, $cols, true)) {
                continue;
            }
            $row[$key] = is_array($value) ? json_encode($value) : $value;
        }

        return $row;
    }

    /**
     * Insert a row unless one matching $match (scoped to this company) already exists.
     * Returns the row id, or null when the table does not exist.
     */
    private function put(string $table, array $match, array $values = []): ?int
    {
        if (! $this->hasTable($table)) {
            return null;
        }

        $query = DB::table($table);

        foreach ($match as $key => $value) {
            if ($this->hasCol($table, $key)) {
                $value === null ? $query->whereNull($key) : $query->where($key, $value);
            }
        }

        // scope the lookup to this company where the table is tenant-scoped
        if ($this->hasCol($table, 'company_id') && ! array_key_exists('company_id', $match)) {
            $query->where('company_id', $this->cid);
        } elseif ($this->hasCol($table, 'created_by') && ! array_key_exists('created_by', $match)) {
            $query->where('created_by', $values['created_by'] ?? $this->cid);
        }

        $existing = $query->value('id');

        if ($existing) {
            return (int) $existing;
        }

        $id = DB::table($table)->insertGetId($this->prepare($table, $match + $values));
        $this->inserted[$table] = ($this->inserted[$table] ?? 0) + 1;

        return (int) $id;
    }

    /** id of a company-scoped row by name (or another column). */
    private function idOf(string $table, string $value, string $column = 'name'): ?int
    {
        if (! $this->hasTable($table)) {
            return null;
        }

        $query = DB::table($table)->where($column, $value);
        $this->hasCol($table, 'company_id')
            ? $query->where('company_id', $this->cid)
            : $query->where('created_by', $this->cid);

        $id = $query->value('id');

        return $id ? (int) $id : null;
    }

    /** @return array<int, int> ids of every company row in a table */
    private function ids(string $table): array
    {
        if (! $this->hasTable($table)) {
            return [];
        }

        $query = DB::table($table)->orderBy('id');
        $this->hasCol($table, 'company_id')
            ? $query->where('company_id', $this->cid)
            : $query->where('created_by', $this->cid);

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The demo people that belong to this company, keyed by email.
     *
     * @return array<string, object{id:int,name:string,email:string,role:string,department:string,designation:string,salary:int,gender:string}>
     */
    private function staff(): array
    {
        $users = DB::table('users')
            ->whereIn('email', array_column(self::PEOPLE, 1))
            ->where('created_by', $this->cid)
            ->get()
            ->keyBy('email');

        $out = [];
        foreach (self::PEOPLE as [$name, $email, $role, $department, $designation, $salary, $gender]) {
            if (! isset($users[$email])) {
                continue;
            }
            $out[$email] = (object) [
                'id' => (int) $users[$email]->id,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'department' => $department,
                'designation' => $designation,
                'salary' => $salary,
                'gender' => $gender,
            ];
        }

        return $out;
    }

    /** @return array<int, object> staff as a list */
    private function staffList(): array
    {
        return array_values($this->staff());
    }

    private function user(string $email): ?int
    {
        return $this->staff()[$email]->id ?? null;
    }

    private function hrUser(): int
    {
        return $this->user('priya.patel@example.com') ?? $this->cid;
    }

    private function managerUser(): int
    {
        return $this->user('rohan.mehta@example.com') ?? $this->cid;
    }

    /** The n-th weekday before today (1 = last weekday). */
    private function weekdayAgo(int $n): Carbon
    {
        $date = now()->startOfDay();
        $count = 0;
        while ($count < $n) {
            $date = $date->copy()->subDay();
            if (! $date->isWeekend()) {
                $count++;
            }
        }

        return $date;
    }

    // ------------------------------------------------------------------------------------------
    // Roles & organisation
    // ------------------------------------------------------------------------------------------

    private function seedRoles(): void
    {
        foreach (['employee' => 'Employee', 'manager' => 'Manager', 'hr' => 'HR'] as $name => $label) {
            $role = Role::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web', 'created_by' => $this->cid],
                ['label' => $label, 'description' => $label . ' role']
            );

            if ($role->wasRecentlyCreated) {
                $this->inserted['roles'] = ($this->inserted['roles'] ?? 0) + 1;
            }

            if ($role->permissions()->count() > 0) {
                continue;
            }

            // copy the permission set another company already uses for this role
            $template = Role::query()
                ->where('name', $name)
                ->where('id', '!=', $role->id)
                ->with('permissions')
                ->get()
                ->sortByDesc(fn (Role $r) => $r->permissions->count())
                ->first();

            if ($template && $template->permissions->isNotEmpty()) {
                $role->syncPermissions($template->permissions);
            }
        }
    }

    private function seedOrganisation(): void
    {
        $branches = [
            'Head Office' => ['address' => '5th Floor, Nariman Point', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'zip_code' => '400021', 'phone' => '+91 22 4000 1000', 'email' => 'mumbai@company.example.com'],
            'Bengaluru Tech Center' => ['address' => 'Outer Ring Road, Bellandur', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'zip_code' => '560103', 'phone' => '+91 80 4000 2000', 'email' => 'bengaluru@company.example.com'],
            'Delhi NCR Office' => ['address' => 'Cyber City, DLF Phase 2', 'city' => 'Gurugram', 'state' => 'Haryana', 'zip_code' => '122002', 'phone' => '+91 124 400 3000', 'email' => 'delhi@company.example.com'],
        ];

        $branchIds = [];
        foreach ($branches as $name => $data) {
            $branchIds[$name] = $this->put('branches', ['name' => $name], $data + ['country' => 'India', 'status' => 'active']);
        }

        $departments = [
            'Human Resources' => ['Head Office', 'Recruitment, people operations and employee relations'],
            'Finance' => ['Head Office', 'Accounting, payroll and compliance'],
            'Operations' => ['Head Office', 'Facilities, administration and vendor management'],
            'Information Technology' => ['Bengaluru Tech Center', 'Product engineering and internal IT'],
            'Sales' => ['Delhi NCR Office', 'Business development and key accounts'],
            'Marketing' => ['Delhi NCR Office', 'Brand, content and digital marketing'],
        ];

        $departmentIds = [];
        foreach ($departments as $name => [$branch, $description]) {
            $departmentIds[$name] = $this->put('departments', ['name' => $name, 'branch_id' => $branchIds[$branch]], [
                'description' => $description,
                'status' => 'active',
            ]);
        }

        $designations = [
            'HR Manager' => 'Human Resources', 'HR Executive' => 'Human Resources',
            'Accountant' => 'Finance', 'Finance Manager' => 'Finance',
            'Operations Executive' => 'Operations',
            'Software Engineer' => 'Information Technology', 'Senior Software Engineer' => 'Information Technology',
            'Engineering Manager' => 'Information Technology',
            'Sales Executive' => 'Sales', 'Sales Manager' => 'Sales',
            'Marketing Specialist' => 'Marketing', 'Content Writer' => 'Marketing',
        ];

        foreach ($designations as $name => $department) {
            $this->put('designations', ['name' => $name, 'department_id' => $departmentIds[$department]], [
                'description' => "{$name} in the {$department} department",
                'status' => 'active',
            ]);
        }

        foreach ([
            ['Aadhaar Card', true, 'Government issued identity proof'],
            ['PAN Card', true, 'Permanent Account Number for tax purposes'],
            ['Educational Certificates', true, 'Highest qualification certificates'],
            ['Previous Employment Letter', false, 'Relieving / experience letter from the last employer'],
            ['Bank Passbook / Cancelled Cheque', false, 'Bank details for salary credit'],
        ] as [$name, $required, $description]) {
            $this->put('document_types', ['name' => $name], ['is_required' => $required, 'description' => $description]);
        }
    }

    private function seedPeople(): void
    {
        $branchByDepartment = DB::table('departments')->where('created_by', $this->cid)->pluck('branch_id', 'name');
        $departmentIds = DB::table('departments')->where('created_by', $this->cid)->pluck('id', 'name');
        $designationIds = DB::table('designations')->where('created_by', $this->cid)->pluck('id', 'name');
        $roles = Role::where('created_by', $this->cid)->whereIn('name', ['employee', 'manager', 'hr'])->get()->keyBy('name');

        $cities = ['Mumbai', 'Bengaluru', 'Gurugram', 'Pune', 'Hyderabad', 'Chennai'];
        $banks = ['HDFC Bank', 'ICICI Bank', 'State Bank of India', 'Axis Bank', 'Kotak Mahindra Bank'];

        foreach (self::PEOPLE as $i => [$name, $email, $role, $department, $designation, $salary, $gender]) {
            $user = User::where('email', $email)->first();

            if ($user && (int) $user->created_by !== $this->cid) {
                $this->command?->warn("    {$email} already belongs to another account — skipped.");

                continue;
            }

            if (! $user) {
                $attributes = [
                    'name' => $name,
                    'email' => $email,
                    'password' => Hash::make(self::PASSWORD),
                    'type' => $role,
                    'lang' => 'en',
                    'status' => 'active',
                    'email_verified_at' => now(),
                    'created_by' => $this->cid,
                ];
                $attributes = array_intersect_key($attributes, array_flip($this->cols('users')));
                $user = User::forceCreate($attributes);
                $this->inserted['users'] = ($this->inserted['users'] ?? 0) + 1;
            }

            if (isset($roles[$role]) && ! $user->roles()->where('roles.id', $roles[$role]->id)->exists()) {
                $user->assignRole($roles[$role]);
            }

            if (! $this->hasTable('employees') || DB::table('employees')->where('user_id', $user->id)->exists()) {
                continue;
            }

            $employeeCode = sprintf('EMP%d%03d', $this->cid, $i + 1);
            if (DB::table('employees')->where('employee_id', $employeeCode)->exists()) {
                $employeeCode .= '-' . $user->id;
            }

            $first = Str::before($name, ' ');
            $city = $cities[$i % count($cities)];

            $this->put('employees', ['user_id' => $user->id], [
                'employee_id' => $employeeCode,
                'phone' => '+91 98' . str_pad((string) (20010000 + $i * 731), 8, '0', STR_PAD_LEFT),
                'date_of_birth' => now()->subYears(24 + ($i * 3) % 18)->subDays($i * 37)->toDateString(),
                'gender' => $gender,
                'branch_id' => $branchByDepartment[$department] ?? null,
                'department_id' => $departmentIds[$department] ?? null,
                'designation_id' => $designationIds[$designation] ?? null,
                'date_of_joining' => now()->subMonths(6 + $i * 4)->startOfMonth()->addDays($i)->toDateString(),
                'employment_type' => 'Full-time',
                'address_line_1' => (12 + $i) . ', ' . ['MG Road', 'Park Street', 'Linking Road', 'Brigade Road', 'Ring Road', 'Anna Salai'][$i % 6],
                'city' => $city,
                'state' => ['Maharashtra', 'Karnataka', 'Haryana', 'Maharashtra', 'Telangana', 'Tamil Nadu'][$i % 6],
                'country' => 'India',
                'postal_code' => (string) (400001 + $i * 1111),
                'emergency_contact_name' => 'Parent of ' . $first,
                'emergency_contact_relationship' => 'Parent',
                'emergency_contact_number' => '+91 97' . str_pad((string) (30020000 + $i * 517), 8, '0', STR_PAD_LEFT),
                'bank_name' => $banks[$i % count($banks)],
                'account_holder_name' => $name,
                'account_number' => (string) (50100012340000 + $i * 7919),
                'bank_identifier_code' => strtoupper(substr(str_replace(' ', '', $banks[$i % count($banks)]), 0, 4)) . '0001' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'bank_branch' => $city,
                'tax_payer_id' => strtoupper(substr($first, 0, 3)) . 'PS' . (1234 + $i) . 'K',
            ]);
        }

        // employee documents (metadata; the files themselves are uploaded through the app)
        $docTypes = DB::table('document_types')->where('created_by', $this->cid)->pluck('id', 'name');
        foreach ($this->staffList() as $i => $person) {
            foreach (['Aadhaar Card', 'PAN Card'] as $type) {
                if (! isset($docTypes[$type])) {
                    continue;
                }
                $this->put('employee_documents', ['employee_id' => $person->id, 'document_type_id' => $docTypes[$type]], [
                    'file_path' => 'employee-documents/' . Str::slug($person->name . ' ' . $type) . '.pdf',
                    'verification_status' => $i % 4 === 3 ? 'pending' : 'verified',
                    'notes' => $type . ' submitted at onboarding',
                ]);
            }
        }
    }

    // ------------------------------------------------------------------------------------------
    // Attendance, leave, WFH, holidays, announcements
    // ------------------------------------------------------------------------------------------

    private function seedAttendanceSetup(): void
    {
        $general = $this->put('shifts', ['name' => 'General Shift'], [
            'description' => 'Standard office hours', 'start_time' => '09:30:00', 'end_time' => '18:30:00',
            'break_duration' => 60, 'break_start_time' => '13:30:00', 'break_end_time' => '14:30:00',
            'grace_period' => 15, 'is_night_shift' => false, 'status' => 'active',
        ]);
        $this->put('shifts', ['name' => 'Morning Shift'], [
            'description' => 'Early shift for operations', 'start_time' => '07:00:00', 'end_time' => '16:00:00',
            'break_duration' => 45, 'break_start_time' => '11:30:00', 'break_end_time' => '12:15:00',
            'grace_period' => 10, 'is_night_shift' => false, 'status' => 'active',
        ]);
        $this->put('shifts', ['name' => 'Night Shift'], [
            'description' => 'Support shift', 'start_time' => '21:00:00', 'end_time' => '06:00:00',
            'break_duration' => 60, 'break_start_time' => '01:00:00', 'break_end_time' => '02:00:00',
            'grace_period' => 15, 'is_night_shift' => true, 'status' => 'active',
        ]);

        $policy = $this->put('attendance_policies', ['name' => 'Standard Attendance Policy'], [
            'description' => '15 minutes grace, half day under 4 hours, overtime at ₹150/hour',
            'late_arrival_grace' => 15, 'early_departure_grace' => 15, 'half_day_threshold' => 4.00,
            'overtime_rate_per_hour' => 150.00, 'status' => 'active',
        ]);
        $this->put('attendance_policies', ['name' => 'Flexible Attendance Policy'], [
            'description' => 'Flexible timings for engineering teams',
            'late_arrival_grace' => 60, 'early_departure_grace' => 30, 'half_day_threshold' => 4.50,
            'overtime_rate_per_hour' => 200.00, 'status' => 'active',
        ]);

        if ($this->hasTable('employees') && $general && $policy) {
            DB::table('employees')
                ->whereIn('user_id', array_column($this->staffList(), 'id'))
                ->whereNull('shift_id')
                ->update(['shift_id' => $general, 'updated_at' => now()]);
            DB::table('employees')
                ->whereIn('user_id', array_column($this->staffList(), 'id'))
                ->whereNull('attendance_policy_id')
                ->update(['attendance_policy_id' => $policy, 'updated_at' => now()]);
        }
    }

    private function seedAttendance(): void
    {
        $shift = $this->idOf('shifts', 'General Shift');
        $policy = $this->idOf('attendance_policies', 'Standard Attendance Policy');
        $staff = $this->staffList();
        $hasWfh = $this->hasTable('attendance_records') && $this->hasCol('attendance_records', 'is_wfh');

        foreach ($staff as $p => $person) {
            for ($n = 1; $n <= 22; $n++) {
                $date = $this->weekdayAgo($n);
                $pattern = ($p * 7 + $n) % 23;

                $row = [
                    'shift_id' => $shift, 'attendance_policy_id' => $policy,
                    'clock_in' => sprintf('09:%02d:00', 15 + ($p + $n) % 14),
                    'clock_out' => sprintf('18:%02d:00', 30 + ($p * 3 + $n) % 25),
                    'total_hours' => 8.5, 'break_hours' => 1.0, 'overtime_hours' => 0, 'overtime_amount' => 0,
                    'is_late' => false, 'is_early_departure' => false, 'is_absent' => false,
                    'is_holiday' => false, 'is_weekend' => false, 'status' => 'present', 'notes' => null,
                    'clock_in_location' => 'Office', 'clock_out_location' => 'Office',
                ];

                if ($pattern === 3) {          // late arrival
                    $row['clock_in'] = '10:05:00';
                    $row['total_hours'] = 7.75;
                    $row['is_late'] = true;
                    $row['notes'] = 'Traffic delay';
                } elseif ($pattern === 9) {    // half day
                    $row['clock_out'] = '13:30:00';
                    $row['total_hours'] = 4.0;
                    $row['status'] = 'half_day';
                    $row['is_early_departure'] = true;
                } elseif ($pattern === 14) {   // on leave
                    $row = array_merge($row, ['clock_in' => null, 'clock_out' => null, 'total_hours' => 0, 'break_hours' => 0, 'status' => 'on_leave', 'clock_in_location' => null, 'clock_out_location' => null]);
                } elseif ($pattern === 19) {   // absent
                    $row = array_merge($row, ['clock_in' => null, 'clock_out' => null, 'total_hours' => 0, 'break_hours' => 0, 'status' => 'absent', 'is_absent' => true, 'clock_in_location' => null, 'clock_out_location' => null]);
                } elseif ($pattern === 6) {    // overtime
                    $row['clock_out'] = '20:30:00';
                    $row['total_hours'] = 10.5;
                    $row['overtime_hours'] = 2.0;
                    $row['overtime_amount'] = 300.00;
                } elseif ($pattern === 11 && $hasWfh) {
                    $row['is_wfh'] = true;
                    $row['clock_in_location'] = 'Home';
                    $row['clock_out_location'] = 'Home';
                }

                $this->put('attendance_records', ['employee_id' => $person->id, 'date' => $date->toDateString()], $row);
            }
        }

        // regularisations for a few late arrivals
        if ($this->hasTable('attendance_regularizations')) {
            $late = DB::table('attendance_records')
                ->whereIn('employee_id', array_column($staff, 'id'))
                ->where('is_late', true)
                ->orderBy('date', 'desc')
                ->limit(4)
                ->get();

            foreach ($late as $k => $record) {
                $status = ['approved', 'pending', 'rejected', 'pending'][$k];
                $this->put('attendance_regularizations', ['attendance_record_id' => $record->id], [
                    'employee_id' => $record->employee_id,
                    'date' => $record->date,
                    'requested_clock_in' => '09:30:00', 'requested_clock_out' => $record->clock_out,
                    'original_clock_in' => $record->clock_in, 'original_clock_out' => $record->clock_out,
                    'reason' => 'Was in the office on time but forgot to clock in from the app.',
                    'status' => $status,
                    'manager_comments' => $status === 'pending' ? null : ($status === 'approved' ? 'Verified with access logs.' : 'No access log entry found.'),
                    'approved_by' => $status === 'pending' ? null : $this->managerUser(),
                    'approved_at' => $status === 'pending' ? null : now()->subDays(1),
                ]);
            }
        }

        // timesheets
        $projects = [
            ['HRMS Portal', 'Built dashboard widgets and fixed layout issues'],
            ['Client Onboarding', 'Prepared onboarding documents and kickoff deck'],
            ['API Integration', 'Integrated the leave module with payroll'],
            ['Quarterly Close', 'Reconciled vendor payments and ledgers'],
            ['Campaign Launch', 'Drafted social media and email campaign content'],
        ];

        foreach (array_slice($staff, 0, 8) as $p => $person) {
            for ($n = 1; $n <= 6; $n++) {
                [$project, $description] = $projects[($p + $n) % count($projects)];
                $status = $n === 1 ? 'pending' : ($n === 5 && $p % 3 === 0 ? 'rejected' : 'approved');
                $this->put('time_entries', ['employee_id' => $person->id, 'date' => $this->weekdayAgo($n)->toDateString()], [
                    'hours' => [8.0, 7.5, 8.5, 6.0, 7.0, 8.0][$n - 1],
                    'description' => $description,
                    'project' => $project,
                    'status' => $status,
                    'manager_comments' => $status === 'approved' ? 'Approved' : ($status === 'rejected' ? 'Please split the hours per task.' : null),
                    'approved_by' => $status === 'pending' ? null : $this->managerUser(),
                    'approved_at' => $status === 'pending' ? null : now()->subDays($n - 1),
                ]);
            }
        }
    }

    private function seedLeave(): void
    {
        $types = [
            'Casual Leave' => [12, true, '#3B82F6', 'For personal errands and short breaks'],
            'Sick Leave' => [10, true, '#EF4444', 'For illness or medical appointments'],
            'Earned Leave' => [15, true, '#10B981', 'Accrued leave that can be carried forward'],
            'Maternity Leave' => [182, true, '#EC4899', 'As per the Maternity Benefit Act'],
            'Loss of Pay' => [0, false, '#6B7280', 'Unpaid leave once the paid balance is exhausted'],
        ];

        $typeIds = [];
        $policyIds = [];
        foreach ($types as $name => [$days, $paid, $color, $description]) {
            $typeIds[$name] = $this->put('leave_types', ['name' => $name], [
                'description' => $description, 'max_days_per_year' => $days, 'is_paid' => $paid,
                'color' => $color, 'status' => 'active',
            ]);
            $policyIds[$name] = $this->put('leave_policies', ['name' => $name . ' Policy'], [
                'leave_type_id' => $typeIds[$name],
                'description' => "Rules for {$name}",
                'accrual_type' => $name === 'Earned Leave' ? 'monthly' : 'yearly',
                'accrual_rate' => $name === 'Earned Leave' ? 1.25 : $days,
                'carry_forward_limit' => $name === 'Earned Leave' ? 30 : 0,
                'min_days_per_application' => 1,
                'max_days_per_application' => $name === 'Maternity Leave' ? 182 : ($days ?: 30),
                'requires_approval' => true,
                'status' => 'active',
            ]);
        }

        $staff = $this->staffList();
        $year = (int) now()->year;

        $applications = [
            ['Casual Leave', -40, 2, 'approved', 'Family function in my hometown'],
            ['Sick Leave', -21, 1, 'approved', 'Viral fever, doctor advised rest'],
            ['Earned Leave', 12, 3, 'pending', 'Planned family vacation'],
            ['Casual Leave', -9, 1, 'rejected', 'Personal work'],
            ['Sick Leave', -3, 2, 'approved', 'Dental surgery and recovery'],
            ['Casual Leave', 5, 1, 'pending', 'Bank and documentation work'],
        ];

        foreach ($staff as $p => $person) {
            $used = [];

            foreach ($applications as $a => [$type, $offset, $days, $status, $reason]) {
                if (($p + $a) % 3 === 2 || ! isset($typeIds[$type])) {
                    continue; // not everyone applies for everything
                }

                $start = now()->addDays($offset + $p)->startOfDay();
                while ($start->isWeekend()) {
                    $start->addDay();
                }

                $this->put('leave_applications', ['employee_id' => $person->id, 'start_date' => $start->toDateString()], [
                    'leave_type_id' => $typeIds[$type],
                    'leave_policy_id' => $policyIds[$type],
                    'end_date' => $start->copy()->addDays($days - 1)->toDateString(),
                    'day_type' => 'full',
                    'total_days' => $days,
                    'reason' => $reason,
                    'status' => $status,
                    'manager_comments' => $status === 'approved' ? 'Approved, enjoy your time off.' : ($status === 'rejected' ? 'Critical release this week, please reschedule.' : null),
                    'approved_by' => $status === 'pending' ? null : $this->hrUser(),
                    'approved_at' => $status === 'pending' ? null : $start->copy()->subDays(2),
                ]);

                if ($status === 'approved') {
                    $used[$type] = ($used[$type] ?? 0) + $days;
                }
            }

            foreach (['Casual Leave', 'Sick Leave', 'Earned Leave'] as $type) {
                if (! isset($typeIds[$type])) {
                    continue;
                }
                $allocated = (float) $types[$type][0];
                $carried = $type === 'Earned Leave' ? (float) ($p % 4) * 2 : 0.0;
                $usedDays = (float) ($used[$type] ?? 0);

                $this->put('leave_balances', ['employee_id' => $person->id, 'leave_type_id' => $typeIds[$type], 'year' => $year], [
                    'leave_policy_id' => $policyIds[$type],
                    'allocated_days' => $allocated,
                    'used_days' => $usedDays,
                    'carried_forward' => $carried,
                    'manual_adjustment' => 0,
                    'remaining_days' => $allocated + $carried - $usedDays,
                ]);
            }
        }
    }

    private function seedWfh(): void
    {
        $rows = [
            ['employee@example.com', -15, 2, 'approved', 'Internet installation at the new flat'],
            ['karan.malhotra@example.com', -6, 1, 'approved', 'Waiting for a home appliance delivery'],
            ['sneha.reddy@example.com', 3, 1, 'pending', 'Plumbing repair scheduled at home'],
            ['ananya.iyer@example.com', 8, 3, 'pending', 'Taking care of a family member after surgery'],
            ['divya.kapoor@example.com', -10, 1, 'rejected', 'Prefer to work from home'],
        ];

        foreach ($rows as [$email, $offset, $days, $status, $reason]) {
            $user = $this->user($email);
            if (! $user) {
                continue;
            }
            $start = now()->addDays($offset)->startOfDay();
            while ($start->isWeekend()) {
                $start->addDay();
            }
            $this->put('wfh_application', ['employee_id' => $user, 'start_date' => $start->toDateString()], [
                'end_date' => $start->copy()->addDays($days - 1)->toDateString(),
                'total_days' => $days,
                'reason' => $reason,
                'status' => $status,
                'manager_comments' => $status === 'approved' ? 'Approved' : ($status === 'rejected' ? 'Team offsite planned that day.' : null),
                'approved_by' => $status === 'pending' ? null : $this->managerUser(),
                'approved_at' => $status === 'pending' ? null : $start->copy()->subDay(),
            ]);
        }
    }

    private function seedHolidays(): void
    {
        $y = now()->year;
        $holidays = [
            ["New Year's Day", "{$y}-01-01", 'company-specific', true],
            ['Republic Day', "{$y}-01-26", 'national', true],
            ['Holi', "{$y}-03-04", 'religious', false],
            ['Good Friday', "{$y}-04-03", 'religious', false],
            ['Labour Day', "{$y}-05-01", 'national', true],
            ['Independence Day', "{$y}-08-15", 'national', true],
            ['Ganesh Chaturthi', "{$y}-09-14", 'religious', false],
            ['Gandhi Jayanti', "{$y}-10-02", 'national', true],
            ['Dussehra', "{$y}-10-20", 'religious', false],
            ['Diwali', "{$y}-11-08", 'religious', false],
            ['Christmas', "{$y}-12-25", 'religious', true],
        ];

        $branches = $this->ids('branches');

        foreach ($holidays as [$name, $date, $category, $recurring]) {
            $id = $this->put('holidays', ['name' => $name, 'start_date' => $date], [
                'end_date' => $date,
                'category' => $category,
                'description' => "{$name} holiday",
                'is_recurring' => $recurring,
                'is_paid' => true,
                'is_half_day' => false,
            ]);

            foreach ($branches as $branch) {
                $this->put('holiday_branch', ['holiday_id' => $id, 'branch_id' => $branch]);
            }
        }
    }

    private function seedAnnouncements(): void
    {
        $rows = [
            ['Welcome to the new HRMS portal', 'Company News', 'Apply for leave, mark attendance and download payslips in one place.', true, true, true, -20, 60],
            ['Updated leave policy for ' . now()->year, 'Policy Updates', 'Earned leave now accrues at 1.25 days per month and can be carried forward up to 30 days.', true, false, true, -12, 90],
            ['Quarterly town hall', 'Events', 'Leadership will share quarterly results and the roadmap. Join in person or online.', false, false, true, 4, 4],
            ['Annual health check-up camp', 'Health & Wellness', 'Free health check-ups for all employees and their families at the Head Office.', false, false, true, 10, 12],
            ['Bengaluru office Wi-Fi upgrade', 'IT Updates', 'Wi-Fi will be unavailable on Saturday from 10 AM to 2 PM while the network is upgraded.', false, true, false, -2, 5],
        ];

        $staff = $this->staffList();
        $bengaluru = $this->idOf('branches', 'Bengaluru Tech Center');
        $it = $this->idOf('departments', 'Information Technology');

        foreach ($rows as $i => [$title, $category, $content, $featured, $priority, $companyWide, $start, $end]) {
            $id = $this->put('announcements', ['title' => $title], [
                'category' => $category,
                'description' => Str::limit($content, 120),
                'content' => $content,
                'start_date' => now()->addDays($start)->toDateString(),
                'end_date' => now()->addDays($end)->toDateString(),
                'is_featured' => $featured,
                'is_high_priority' => $priority,
                'is_company_wide' => $companyWide,
            ]);

            if (! $companyWide) {
                if ($bengaluru) {
                    $this->put('announcement_branch', ['announcement_id' => $id, 'branch_id' => $bengaluru]);
                }
                if ($it) {
                    $this->put('announcement_department', ['announcement_id' => $id, 'department_id' => $it]);
                }
            }

            if ($start <= 0) {
                foreach (array_slice($staff, 0, 6 - $i) as $person) {
                    $this->put('announcement_views', ['announcement_id' => $id, 'employee_id' => $person->id], ['viewed_at' => now()->subDays(1)]);
                }
            }
        }
    }

    // ------------------------------------------------------------------------------------------
    // Payroll
    // ------------------------------------------------------------------------------------------

    private function seedPayroll(): void
    {
        $components = [
            'House Rent Allowance (HRA)' => ['earning', 'percentage', 0, 40, true, true],
            'Transport Allowance' => ['earning', 'fixed', 1600, null, false, false],
            'Medical Allowance' => ['earning', 'fixed', 1250, null, false, false],
            'Special Allowance' => ['earning', 'fixed', 3000, null, true, false],
            'Provident Fund (PF)' => ['deduction', 'percentage', 0, 12, false, true],
            'Professional Tax' => ['deduction', 'fixed', 200, null, false, true],
            'Income Tax (TDS)' => ['deduction', 'percentage', 0, 5, false, false],
        ];

        $componentIds = [];
        foreach ($components as $name => [$type, $calc, $amount, $percent, $taxable, $mandatory]) {
            $componentIds[$name] = $this->put('salary_components', ['name' => $name], [
                'description' => $name,
                'type' => $type,
                'calculation_type' => $calc,
                'default_amount' => $amount,
                'percentage_of_basic' => $percent,
                'is_taxable' => $taxable,
                'is_mandatory' => $mandatory,
                'status' => 'active',
            ]);
        }

        $staff = $this->staffList();

        foreach ($staff as $person) {
            $this->put('employee_salaries', ['employee_id' => $person->id], [
                'basic_salary' => $person->salary,
                'components' => array_values(array_filter($componentIds)),
                'is_active' => true,
                'calculation_status' => 'calculated',
                'notes' => 'Annual CTC as per the offer letter',
            ]);
        }

        // two completed months and the current month in draft
        foreach ([2, 1, 0] as $monthsAgo) {
            $start = now()->subMonthsNoOverflow($monthsAgo)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $completed = $monthsAgo > 0;

            $runId = $this->put('payroll_runs', ['title' => 'Payroll ' . $start->format('F Y')], [
                'payroll_frequency' => 'monthly',
                'pay_period_start' => $start->toDateString(),
                'pay_period_end' => $end->toDateString(),
                'pay_date' => $end->toDateString(),
                'status' => $completed ? 'completed' : 'draft',
                'notes' => $completed ? 'Processed and paid' : 'Draft — review before processing',
            ]);

            if (! $completed || ! $runId) {
                continue;
            }

            $totals = ['gross' => 0, 'deductions' => 0, 'net' => 0];

            foreach ($staff as $p => $person) {
                $basic = (float) $person->salary;
                $earnings = [
                    'House Rent Allowance (HRA)' => round($basic * 0.40, 2),
                    'Transport Allowance' => 1600.00,
                    'Medical Allowance' => 1250.00,
                    'Special Allowance' => 3000.00,
                ];
                $componentEarnings = array_sum($earnings);
                $overtime = $p % 4 === 0 ? 600.00 : 0.00;
                $gross = $basic + $componentEarnings + $overtime;

                $deductions = [
                    'Provident Fund (PF)' => round($basic * 0.12, 2),
                    'Professional Tax' => 200.00,
                    'Income Tax (TDS)' => round($basic * 0.05, 2),
                ];
                $unpaidDays = $p % 5 === 4 ? 1 : 0;
                $workingDays = 22;
                $perDay = round($basic / $workingDays, 2);
                $unpaidDeduction = $unpaidDays * $perDay;
                $totalDeductions = array_sum($deductions) + $unpaidDeduction;
                $net = $gross - $totalDeductions;

                $entryId = $this->put('payroll_entries', ['payroll_run_id' => $runId, 'employee_id' => $person->id], [
                    'basic_salary' => $basic,
                    'component_earnings' => $componentEarnings,
                    'total_earnings' => $gross,
                    'total_deductions' => $totalDeductions,
                    'gross_pay' => $gross,
                    'net_pay' => $net,
                    'overtime_amount' => $overtime,
                    'per_day_salary' => $perDay,
                    'unpaid_leave_deduction' => $unpaidDeduction,
                    'working_days' => $workingDays,
                    'present_days' => $workingDays - 1 - $unpaidDays,
                    'full_present_days' => $workingDays - 1 - $unpaidDays,
                    'half_days' => 0,
                    'holiday_days' => 1,
                    'paid_leave_days' => 1,
                    'unpaid_leave_days' => $unpaidDays,
                    'absent_days' => 0,
                    'overtime_hours' => $overtime > 0 ? 4 : 0,
                    'earnings_breakdown' => $earnings,
                    'deductions_breakdown' => $deductions,
                ]);

                $totals['gross'] += $gross;
                $totals['deductions'] += $totalDeductions;
                $totals['net'] += $net;

                $this->put('payslips', ['payroll_entry_id' => $entryId], [
                    'employee_id' => $person->id,
                    'payslip_number' => sprintf('PS-%d-%s-%d', $this->cid, $start->format('Ym'), $person->id),
                    'pay_period_start' => $start->toDateString(),
                    'pay_period_end' => $end->toDateString(),
                    'pay_date' => $end->toDateString(),
                    'status' => $monthsAgo === 2 ? 'sent' : 'generated',
                    'sent_at' => $monthsAgo === 2 ? $end->copy()->addDay() : null,
                ]);
            }

            DB::table('payroll_runs')->where('id', $runId)->update([
                'total_gross_pay' => round($totals['gross'], 2),
                'total_deductions' => round($totals['deductions'], 2),
                'total_net_pay' => round($totals['net'], 2),
                'employee_count' => count($staff),
                'updated_at' => now(),
            ]);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Lifecycle
    // ------------------------------------------------------------------------------------------

    private function seedLifecycle(): void
    {
        $hr = $this->hrUser();
        $manager = $this->managerUser();

        // awards
        $awardTypes = [
            'Employee of the Month' => 'Recognises outstanding contribution in a month',
            'Best Performer of the Quarter' => 'Top performer across the company each quarter',
            'Innovation Award' => 'For ideas that improved a process or product',
            'Customer Champion' => 'For exceptional customer feedback',
        ];
        foreach ($awardTypes as $name => $description) {
            $this->put('award_types', ['name' => $name], ['description' => $description, 'status' => 'active']);
        }

        foreach ([
            ['employee@example.com', 'Employee of the Month', -25, 'Gift voucher', 5000, 'Delivered the attendance module ahead of schedule.'],
            ['karan.malhotra@example.com', 'Innovation Award', -60, 'Trophy', 10000, 'Automated the release pipeline, cutting deploy time by 70%.'],
            ['vikram.singh@example.com', 'Customer Champion', -40, 'Gift hamper', 3000, 'Highest customer satisfaction score in the region.'],
            ['sneha.reddy@example.com', 'Best Performer of the Quarter', -90, 'Certificate and bonus', 15000, 'Campaign generated 2x the planned leads.'],
        ] as [$email, $type, $offset, $gift, $value, $description]) {
            if (! ($user = $this->user($email)) || ! ($typeId = $this->idOf('award_types', $type))) {
                continue;
            }
            $this->put('awards', ['employee_id' => $user, 'award_type_id' => $typeId], [
                'award_date' => now()->addDays($offset)->toDateString(),
                'gift' => $gift, 'monetary_value' => $value, 'description' => $description,
            ]);
        }

        // promotions
        foreach ([
            ['karan.malhotra@example.com', 'Senior Software Engineer', 'Software Engineer', -120, 15000, 'approved', 'Consistently exceeded goals for four quarters.'],
            ['employee@example.com', 'Senior Software Engineer', 'Software Engineer', 20, 12000, 'pending', 'Recommended by the engineering manager in the annual review.'],
        ] as [$email, $designation, $previous, $offset, $raise, $status, $reason]) {
            if (! ($user = $this->user($email)) || ! ($designationId = $this->idOf('designations', $designation))) {
                continue;
            }
            $this->put('promotions', ['employee_id' => $user, 'designation_id' => $designationId], [
                'previous_designation' => $previous,
                'promotion_date' => now()->addDays($offset)->toDateString(),
                'effective_date' => now()->addDays($offset + 15)->toDateString(),
                'salary_adjustment' => $raise, 'reason' => $reason, 'status' => $status,
            ]);
        }

        // resignation
        if ($user = $this->user('divya.kapoor@example.com')) {
            $this->put('resignations', ['employee_id' => $user], [
                'resignation_date' => now()->subDays(10)->toDateString(),
                'last_working_day' => now()->addDays(20)->toDateString(),
                'notice_period' => '30 days',
                'reason' => 'Higher studies',
                'description' => 'I have been accepted into a full-time master\'s programme starting next month.',
                'status' => 'pending',
            ]);
        }
        if ($user = $this->user('arjun.nair@example.com')) {
            $this->put('resignations', ['employee_id' => $user], [
                'resignation_date' => now()->subDays(45)->toDateString(),
                'last_working_day' => now()->subDays(15)->toDateString(),
                'notice_period' => '30 days',
                'reason' => 'Relocation',
                'description' => 'Relocating to Kochi for family reasons. Withdrawn after a transfer was offered.',
                'status' => 'rejected',
                'approved_by' => $hr, 'approved_at' => now()->subDays(40),
            ]);
        }

        // termination (planned)
        if ($user = $this->user('vikram.singh@example.com')) {
            $this->put('terminations', ['employee_id' => $user], [
                'termination_type' => 'involuntary',
                'termination_date' => now()->addDays(30)->toDateString(),
                'notice_date' => now()->toDateString(),
                'notice_period' => '30 days',
                'reason' => 'Performance',
                'description' => 'Performance improvement plan not met. Termination planned pending final review.',
                'status' => 'planned',
            ]);
        }

        // warnings
        foreach ([
            ['vikram.singh@example.com', 'performance', 'Sales target shortfall', 'written', -30, 'issued', true],
            ['arjun.nair@example.com', 'attendance', 'Repeated late arrivals', 'verbal', -14, 'acknowledged', false],
        ] as [$email, $type, $subject, $severity, $offset, $status, $plan]) {
            if (! ($user = $this->user($email))) {
                continue;
            }
            $this->put('warnings', ['employee_id' => $user, 'subject' => $subject], [
                'warning_by' => $manager,
                'warning_type' => $type, 'severity' => $severity,
                'warning_date' => now()->addDays($offset)->toDateString(),
                'description' => "{$subject} noted during the review period.",
                'status' => $status,
                'acknowledgment_date' => $status === 'acknowledged' ? now()->addDays($offset + 2)->toDateString() : null,
                'employee_response' => $status === 'acknowledged' ? 'I understand and will improve my punctuality.' : null,
                'expiry_date' => now()->addDays($offset + 180)->toDateString(),
                'has_improvement_plan' => $plan,
                'improvement_plan_goals' => $plan ? 'Achieve 80% of the monthly target for the next 2 months' : null,
                'improvement_plan_start_date' => $plan ? now()->addDays($offset)->toDateString() : null,
                'improvement_plan_end_date' => $plan ? now()->addDays($offset + 60)->toDateString() : null,
            ]);
        }

        // trips + expenses
        foreach ([
            ['rahul.verma@example.com', 'Client meeting with Tata Motors', 'Pune', -20, 3, 'completed', 25000, 21850],
            ['rohan.mehta@example.com', 'Tech conference', 'Hyderabad', 15, 2, 'planned', 15000, null],
            ['sneha.reddy@example.com', 'Marketing expo', 'New Delhi', -5, 2, 'ongoing', 12000, null],
        ] as [$email, $purpose, $destination, $offset, $days, $status, $advance, $spent]) {
            if (! ($user = $this->user($email))) {
                continue;
            }
            $tripId = $this->put('trips', ['employee_id' => $user, 'purpose' => $purpose], [
                'destination' => $destination,
                'start_date' => now()->addDays($offset)->toDateString(),
                'end_date' => now()->addDays($offset + $days)->toDateString(),
                'description' => "{$purpose} in {$destination}",
                'expected_outcomes' => 'Strengthen relationships and gather requirements',
                'status' => $status,
                'advance_amount' => $advance,
                'advance_status' => $status === 'planned' ? 'requested' : 'paid',
                'total_expenses' => $spent,
                'reimbursement_status' => $status === 'completed' ? 'approved' : null,
                'approved_by' => $manager, 'approved_at' => now()->addDays($offset - 5),
                'trip_report' => $status === 'completed' ? 'Signed a 12-month renewal; follow-up demo scheduled.' : null,
            ]);

            if ($status === 'completed' && $tripId) {
                foreach ([['transportation', 8450, 'Flight tickets'], ['accommodation', 9600, 'Hotel, 3 nights'], ['meals', 3800, 'Meals with the client']] as $k => [$type, $amount, $description]) {
                    $this->put('trip_expenses', ['trip_id' => $tripId, 'expense_type' => $type], [
                        'expense_date' => now()->addDays($offset + $k)->toDateString(),
                        'amount' => $amount, 'currency' => 'INR', 'description' => $description,
                        'is_reimbursable' => true, 'status' => 'approved',
                    ]);
                }
            }
        }

        // complaints
        foreach ([
            ['ananya.iyer@example.com', null, 'workplace conditions', 'Air conditioning not working in the finance bay', -12, 'resolved', false],
            ['divya.kapoor@example.com', 'vikram.singh@example.com', 'harassment', 'Inappropriate comments during team meetings', -6, 'under investigation', true],
        ] as [$email, $against, $type, $subject, $offset, $status, $anonymous]) {
            if (! ($user = $this->user($email))) {
                continue;
            }
            $this->put('complaints', ['employee_id' => $user, 'subject' => $subject], [
                'against_employee_id' => $against ? $this->user($against) : null,
                'complaint_type' => $type,
                'complaint_date' => now()->addDays($offset)->toDateString(),
                'description' => $subject . '. Raised with HR for action.',
                'status' => $status,
                'is_anonymous' => $anonymous,
                'assigned_to' => $hr,
                'resolution_deadline' => now()->addDays($offset + 14)->toDateString(),
                'investigation_notes' => $status === 'resolved' ? 'Facilities team inspected the unit.' : 'Statements being collected from witnesses.',
                'resolution_action' => $status === 'resolved' ? 'AC unit replaced.' : null,
                'resolution_date' => $status === 'resolved' ? now()->addDays($offset + 4)->toDateString() : null,
            ]);
        }

        // transfer
        if ($user = $this->user('arjun.nair@example.com')) {
            $this->put('employee_transfers', ['employee_id' => $user], [
                'from_branch_id' => $this->idOf('branches', 'Head Office'),
                'to_branch_id' => $this->idOf('branches', 'Bengaluru Tech Center'),
                'from_department_id' => $this->idOf('departments', 'Operations'),
                'to_department_id' => $this->idOf('departments', 'Operations'),
                'from_designation_id' => $this->idOf('designations', 'Operations Executive'),
                'to_designation_id' => $this->idOf('designations', 'Operations Executive'),
                'transfer_date' => now()->subDays(5)->toDateString(),
                'effective_date' => now()->addDays(25)->toDateString(),
                'reason' => 'Set up facilities operations at the Bengaluru Tech Center',
                'status' => 'approved',
                'approved_by' => $hr, 'approved_at' => now()->subDays(3),
                'notes' => 'Relocation allowance approved',
            ]);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Assets
    // ------------------------------------------------------------------------------------------

    private function seedAssets(): void
    {
        foreach (['Laptop' => 'Company issued laptops', 'Monitor' => 'External displays', 'Mobile Phone' => 'Company phones', 'Furniture' => 'Desks and chairs', 'Access Card' => 'Office access cards'] as $name => $description) {
            $this->put('asset_types', ['name' => $name], ['description' => $description]);
        }

        $assets = [
            ['Dell Latitude 7440', 'Laptop', 'DL7440-001', 98000, 'assigned', 'new', 'employee@example.com'],
            ['MacBook Pro 14"', 'Laptop', 'MBP14-002', 189000, 'assigned', 'good', 'karan.malhotra@example.com'],
            ['Lenovo ThinkPad E14', 'Laptop', 'TPE14-003', 72000, 'assigned', 'good', 'ananya.iyer@example.com'],
            ['HP EliteBook 840', 'Laptop', 'HP840-004', 85000, 'available', 'good', null],
            ['Dell 27" Monitor', 'Monitor', 'DM27-005', 24000, 'assigned', 'new', 'rohan.mehta@example.com'],
            ['LG 24" Monitor', 'Monitor', 'LG24-006', 14000, 'under_maintenance', 'fair', null],
            ['iPhone 15', 'Mobile Phone', 'IP15-007', 79900, 'assigned', 'new', 'rahul.verma@example.com'],
            ['Ergonomic Chair', 'Furniture', 'CHR-008', 18500, 'available', 'good', null],
        ];

        foreach ($assets as $i => [$name, $type, $serial, $cost, $status, $condition, $email]) {
            $typeId = $this->idOf('asset_types', $type);
            $code = sprintf('AST-%d-%03d', $this->cid, $i + 1);
            $purchase = now()->subMonths(3 + $i * 2)->toDateString();

            $assetId = $this->put('assets', ['asset_code' => $code], [
                'asset_type_id' => $typeId,
                'name' => $name, 'serial_number' => $serial,
                'purchase_date' => $purchase, 'purchase_cost' => $cost,
                'status' => $status, 'condition' => $condition,
                'description' => "{$name} — {$type}",
                'location' => $i % 2 ? 'Bengaluru Tech Center' : 'Head Office',
                'supplier' => ['Dell India', 'Apple Store', 'Croma', 'Amazon Business'][$i % 4],
                'warranty_info' => '3 years onsite warranty',
                'warranty_expiry_date' => now()->addYears(2)->toDateString(),
            ]);

            if ($email && ($user = $this->user($email)) && $assetId) {
                $this->put('asset_assignments', ['asset_id' => $assetId, 'employee_id' => $user], [
                    'checkout_date' => now()->subMonths(2)->toDateString(),
                    'expected_return_date' => null,
                    'checkout_condition' => $condition,
                    'notes' => 'Issued at onboarding',
                    'is_acknowledged' => true,
                    'acknowledged_at' => now()->subMonths(2),
                    'assigned_by' => $this->hrUser(),
                ]);
            }

            if ($type === 'Laptop' && $assetId) {
                $this->put('asset_depreciations', ['asset_id' => $assetId], [
                    'method' => 'straight_line',
                    'useful_life_years' => 4,
                    'salvage_value' => round($cost * 0.1, 2),
                    'current_value' => round($cost * (1 - 0.225 * ((3 + $i * 2) / 12)), 2),
                    'last_calculated_date' => now()->startOfMonth()->toDateString(),
                ]);
            }

            if ($status === 'under_maintenance' && $assetId) {
                $this->put('asset_maintenances', ['asset_id' => $assetId, 'maintenance_type' => 'repair'], [
                    'start_date' => now()->subDays(3)->toDateString(),
                    'end_date' => now()->addDays(4)->toDateString(),
                    'cost' => 2500, 'status' => 'in_progress',
                    'details' => 'Display flickering, panel replacement',
                    'supplier' => 'LG Service Center',
                ]);
            }
        }

        if ($asset = $this->idOf('assets', sprintf('AST-%d-%03d', $this->cid, 1), 'asset_code')) {
            $this->put('asset_maintenances', ['asset_id' => $asset, 'maintenance_type' => 'preventive'], [
                'start_date' => now()->subDays(30)->toDateString(),
                'end_date' => now()->subDays(30)->toDateString(),
                'cost' => 0, 'status' => 'completed',
                'details' => 'Quarterly cleaning and OS updates',
                'completion_notes' => 'All checks passed',
                'supplier' => 'Internal IT',
            ]);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Performance
    // ------------------------------------------------------------------------------------------

    private function seedPerformance(): void
    {
        $categories = [
            'Technical Skills' => [['Code Quality', 'Rating', '4'], ['Problem Solving', 'Rating', '4'], ['Domain Knowledge', 'Rating', '4']],
            'Behavioural Competencies' => [['Communication', 'Rating', '4'], ['Teamwork', 'Rating', '4'], ['Ownership', 'Rating', '5']],
            'Productivity' => [['Delivery on Time', 'Percentage', '90'], ['Target Achievement', 'Percentage', '100']],
        ];

        $indicatorIds = [];
        foreach ($categories as $category => $indicators) {
            $categoryId = $this->put('performance_indicator_categories', ['name' => $category], ['description' => $category, 'status' => 'active']);
            foreach ($indicators as [$name, $unit, $target]) {
                $indicatorIds[] = $this->put('performance_indicators', ['name' => $name], [
                    'category_id' => $categoryId, 'description' => $name,
                    'measurement_unit' => $unit, 'target_value' => $target, 'status' => 'active',
                ]);
            }
        }

        foreach (['Performance' => 'Business and delivery goals', 'Learning & Development' => 'Skills and certifications', 'Project Delivery' => 'Project milestones'] as $name => $description) {
            $this->put('goal_types', ['name' => $name], ['description' => $description, 'status' => 'active']);
        }

        $h1 = now()->month <= 6;
        $cycleId = $this->put('review_cycles', ['name' => ($h1 ? 'H1 ' : 'H2 ') . now()->year . ' Review'], [
            'frequency' => 'Semi-Annual',
            'description' => 'Half-yearly performance review',
            'status' => 'active',
            'start_date' => $h1 ? now()->startOfYear()->toDateString() : now()->startOfYear()->addMonths(6)->toDateString(),
            'end_date' => $h1 ? now()->startOfYear()->addMonths(6)->subDay()->toDateString() : now()->endOfYear()->toDateString(),
        ]);
        $this->put('review_cycles', ['name' => 'Annual Review ' . (now()->year - 1)], [
            'frequency' => 'Annual', 'description' => 'Annual appraisal', 'status' => 'inactive',
            'start_date' => now()->subYear()->startOfYear()->toDateString(),
            'end_date' => now()->subYear()->endOfYear()->toDateString(),
        ]);

        $goals = [
            ['Performance', 'Deliver assigned sprint commitments', '95% sprint completion'],
            ['Learning & Development', 'Complete an advanced certification', '1 certification'],
            ['Project Delivery', 'Ship the quarterly roadmap item', 'Released to production'],
        ];

        foreach ($this->staffList() as $p => $person) {
            foreach ($goals as $g => [$type, $title, $target]) {
                $progress = [80, 45, 100, 20, 60, 0][($p + $g) % 6];
                $this->put('employee_goals', ['employee_id' => $person->id, 'title' => $title], [
                    'goal_type_id' => $this->idOf('goal_types', $type),
                    'review_cycle_id' => $cycleId,
                    'description' => $title . ' this cycle',
                    'start_date' => now()->subMonths(3)->toDateString(),
                    'end_date' => now()->addMonths(3)->toDateString(),
                    'target' => $target,
                    'progress' => $progress,
                    'status' => $progress >= 100 ? 'completed' : ($progress > 0 ? 'in_progress' : 'not_started'),
                ]);
            }

            if ($person->email === 'rohan.mehta@example.com') {
                continue; // the reviewer
            }

            $completed = $p % 3 !== 2;
            $reviewId = $this->put('employee_reviews', ['employee_id' => $person->id, 'review_cycle_id' => $cycleId], [
                'reviewer_id' => in_array($person->role, ['manager', 'hr'], true) ? $this->cid : $this->managerUser(),
                'review_date' => now()->subDays(10 - $p % 5)->toDateString(),
                'completion_date' => $completed ? now()->subDays(3)->toDateString() : null,
                'overall_rating' => $completed ? [4.5, 4.0, 3.5, 4.2, 3.8][$p % 5] : null,
                'comments' => $completed ? 'Strong contributor; focus on mentoring juniors next cycle.' : null,
                'status' => $completed ? 'completed' : 'in_progress',
            ]);

            if ($completed && $reviewId) {
                foreach (array_filter($indicatorIds) as $k => $indicator) {
                    $this->put('employee_review_ratings', ['employee_review_id' => $reviewId, 'performance_indicator_id' => $indicator], [
                        'rating' => [4.0, 4.5, 3.5, 5.0, 4.0][($p + $k) % 5],
                        'comments' => 'Meets expectations',
                    ]);
                }
            }
        }
    }

    // ------------------------------------------------------------------------------------------
    // Training
    // ------------------------------------------------------------------------------------------

    private function seedTraining(): void
    {
        $headOffice = $this->idOf('branches', 'Head Office');
        $bengaluru = $this->idOf('branches', 'Bengaluru Tech Center') ?? $headOffice;

        $types = [
            'Technical Training' => [$bengaluru, 'Information Technology'],
            'Soft Skills' => [$headOffice, 'Human Resources'],
            'Compliance' => [$headOffice, 'Finance'],
        ];
        foreach ($types as $name => [$branch, $department]) {
            $typeId = $this->put('training_types', ['name' => $name], ['branch_id' => $branch, 'description' => $name . ' programmes']);
            if ($typeId && ($departmentId = $this->idOf('departments', $department))) {
                $this->put('training_type_department', ['training_type_id' => $typeId, 'department_id' => $departmentId]);
            }
        }

        $programs = [
            ['React & TypeScript Masterclass', 'Technical Training', 16, 25000, 20, 'active', false],
            ['Effective Communication', 'Soft Skills', 8, 8000, 30, 'active', false],
            ['POSH Awareness', 'Compliance', 2, 0, 100, 'active', true],
            ['Information Security Basics', 'Compliance', 3, 0, 100, 'completed', true],
        ];

        $staff = $this->staffList();
        $trainer = $this->user('karan.malhotra@example.com') ?? $this->managerUser();

        foreach ($programs as $i => [$name, $type, $hours, $cost, $capacity, $status, $mandatory]) {
            $programId = $this->put('training_programs', ['name' => $name], [
                'training_type_id' => $this->idOf('training_types', $type),
                'description' => $name, 'duration' => $hours, 'cost' => $cost, 'capacity' => $capacity,
                'status' => $status, 'prerequisites' => $i === 0 ? 'Basic JavaScript' : null,
                'is_mandatory' => $mandatory, 'is_self_enrollment' => ! $mandatory,
            ]);
            if (! $programId) {
                continue;
            }

            $sessionStart = now()->addDays(($i - 1) * 10)->setTime(10, 0);
            $sessionId = $this->put('training_sessions', ['training_program_id' => $programId, 'name' => $name . ' — Batch 1'], [
                'start_date' => $sessionStart->toDateTimeString(),
                'end_date' => $sessionStart->copy()->addHours(min($hours, 8))->toDateTimeString(),
                'location' => $i % 2 ? 'Conference Room A' : 'Google Meet',
                'location_type' => $i % 2 ? 'physical' : 'virtual',
                'meeting_link' => $i % 2 ? null : 'https://meet.google.com/abc-defg-hij',
                'status' => $sessionStart->isPast() ? 'completed' : 'scheduled',
            ]);
            if ($sessionId) {
                $this->put('training_session_trainer', ['training_session_id' => $sessionId, 'employee_id' => $trainer]);
            }

            $assessmentId = $this->put('training_assessments', ['training_program_id' => $programId, 'name' => $name . ' Assessment'], [
                'description' => 'End of programme assessment', 'type' => 'quiz', 'passing_score' => 70,
                'criteria' => 'Score at least 70%',
            ]);

            foreach ($staff as $p => $person) {
                if (! $mandatory && ($p + $i) % 3 !== 0) {
                    continue;
                }
                $state = ['completed', 'in_progress', 'assigned'][($p + $i) % 3];
                if ($status === 'completed') {
                    $state = 'completed';
                }
                $score = $state === 'completed' ? [92, 85, 78, 66][($p + $i) % 4] : null;

                $trainingId = $this->put('employee_trainings', ['employee_id' => $person->id, 'training_program_id' => $programId], [
                    'status' => $score !== null && $score < 70 ? 'failed' : $state,
                    'assigned_date' => now()->subDays(30)->toDateString(),
                    'completion_date' => $state === 'completed' ? now()->subDays(5)->toDateString() : null,
                    'certification' => $score !== null && $score >= 70 ? 'Certificate of completion' : null,
                    'score' => $score,
                    'is_passed' => $score === null ? null : $score >= 70,
                    'feedback' => $state === 'completed' ? 'Very practical and well paced.' : null,
                    'assigned_by' => $this->hrUser(),
                ]);

                if ($sessionId) {
                    $this->put('training_session_attendance', ['training_session_id' => $sessionId, 'employee_id' => $person->id], [
                        'is_present' => $state !== 'assigned',
                    ]);
                }

                if ($score !== null && $trainingId && $assessmentId) {
                    $this->put('employee_assessment_results', ['employee_training_id' => $trainingId, 'training_assessment_id' => $assessmentId], [
                        'score' => $score, 'is_passed' => $score >= 70,
                        'feedback' => $score >= 70 ? 'Passed' : 'Retake recommended',
                        'assessment_date' => now()->subDays(5)->toDateString(),
                        'assessed_by' => $trainer,
                    ]);
                }
            }
        }
    }

    // ------------------------------------------------------------------------------------------
    // Recruitment
    // ------------------------------------------------------------------------------------------

    private function seedRecruitmentSetup(): void
    {
        foreach (['Engineering', 'Sales & Business Development', 'Marketing', 'Finance & Accounts', 'Human Resources'] as $name) {
            $this->put('job_categories', ['name' => $name], ['description' => "{$name} roles", 'status' => 'active']);
        }
        foreach (['Full-time', 'Part-time', 'Contract', 'Internship'] as $name) {
            $this->put('job_types', ['name' => $name], ['description' => "{$name} position", 'status' => 'active']);
        }
        foreach ([
            ['Mumbai Head Office', 'Nariman Point', 'Mumbai', 'Maharashtra', '400021', false],
            ['Bengaluru Tech Center', 'Bellandur', 'Bengaluru', 'Karnataka', '560103', false],
            ['Gurugram Office', 'Cyber City', 'Gurugram', 'Haryana', '122002', false],
            ['Remote — India', null, null, null, null, true],
        ] as [$name, $address, $city, $state, $zip, $remote]) {
            $this->put('job_locations', ['name' => $name], [
                'address' => $address, 'city' => $city, 'state' => $state, 'country' => 'India',
                'postal_code' => $zip, 'is_remote' => $remote, 'status' => 'active',
            ]);
        }
        foreach (['LinkedIn', 'Naukri.com', 'Employee Referral', 'Company Website', 'Campus', 'Recruitment Agency'] as $name) {
            $this->put('candidate_sources', ['name' => $name], ['description' => "Candidates from {$name}", 'status' => 'active']);
        }
        foreach (['Technical', 'HR', 'Machine Test', 'Video Interview'] as $name) {
            $this->put('interview_types', ['name' => $name], ['description' => "{$name} interview", 'status' => 'active']);
        }

        // hiring pipeline — reuse the company default when the app already created one
        if ($this->hasTable('hiring_pipelines')) {
            $pipelineId = DB::table('hiring_pipelines')->where('company_id', $this->cid)->where('is_default', true)->value('id')
                ?? $this->put('hiring_pipelines', ['name' => 'Standard Hiring Pipeline'], [
                    'description' => 'Default pipeline for lateral hiring', 'is_default' => true, 'is_active' => true,
                ]);

            $hasStages = DB::table('pipeline_stages')->where('pipeline_id', $pipelineId)->exists();
            if (! $hasStages) {
                foreach ([
                    ['Applied', 'applied', 'applied', false, '#64748B'],
                    ['Screening', 'screening', 'screening', false, '#0EA5E9'],
                    ['Technical Interview', 'technical-interview', 'interview', false, '#6366F1'],
                    ['HR Interview', 'hr-interview', 'interview', false, '#8B5CF6'],
                    ['Offer', 'offer', 'offer', false, '#F59E0B'],
                    ['Hired', 'hired', 'hired', true, '#10B981'],
                    ['Rejected', 'rejected', 'rejected', true, '#EF4444'],
                ] as $order => [$name, $slug, $type, $terminal, $color]) {
                    $this->put('pipeline_stages', ['pipeline_id' => $pipelineId, 'slug' => $slug], [
                        'name' => $name, 'stage_type' => $type, 'sort_order' => $order + 1,
                        'is_mandatory' => ! $terminal, 'is_terminal' => $terminal, 'color' => $color,
                    ]);
                }
            }
        }

        // evaluation template
        $templateId = $this->put('evaluation_templates', ['name' => 'Technical Interview Scorecard'], [
            'description' => 'Standard scorecard for engineering interviews', 'interview_type' => 'Technical',
            'is_active' => true, 'is_default' => true, 'passing_score' => 3.5,
        ]);
        if ($templateId) {
            foreach ([['problem_solving', 'Problem Solving', 2], ['coding', 'Coding', 2], ['system_design', 'System Design', 1.5], ['communication', 'Communication', 1]] as $k => [$key, $label, $weight]) {
                $this->put('evaluation_template_categories', ['template_id' => $templateId, 'category_key' => $key], [
                    'category_label' => $label, 'weight' => $weight, 'max_score' => 5, 'sort_order' => $k + 1,
                ]);
            }
        }

        // offer template
        $this->put('offer_templates', ['name' => 'Standard Offer Letter'], [
            'template_content' => "Dear {candidate_name},\n\nWe are pleased to offer you the position of {position} at {company_name} with an annual CTC of {salary}. Your joining date will be {start_date}.\n\nPlease confirm your acceptance by {expiration_date}.\n\nRegards,\nHR Team",
            'variables' => ['candidate_name', 'position', 'company_name', 'salary', 'start_date', 'expiration_date'],
            'status' => 'active',
        ]);

        // onboarding checklist
        $checklistId = $this->put('onboarding_checklists', ['name' => 'Standard Onboarding'], [
            'description' => 'Tasks for every new joiner', 'is_default' => true, 'status' => 'active',
        ]);
        if ($checklistId) {
            foreach ([
                ['Submit identity and address proof', 'Documentation', 'HR', 1],
                ['Sign offer letter and NDA', 'Documentation', 'HR', 1],
                ['Laptop and email account setup', 'IT Setup', 'IT', 1],
                ['Access card and seating', 'Facilities', 'Admin', 1],
                ['HR induction session', 'HR', 'HR', 2],
                ['POSH and information security training', 'Training', 'HR', 5],
                ['Meet your buddy and team', 'Other', 'Manager', 2],
            ] as [$task, $category, $role, $day]) {
                $this->put('checklist_items', ['checklist_id' => $checklistId, 'task_name' => $task], [
                    'description' => $task, 'category' => $category, 'assigned_to_role' => $role,
                    'due_day' => $day, 'is_required' => true, 'status' => 'active',
                ]);
            }
        }

        // vendors and tags
        foreach ([['TalentBridge Consultants', 'TBC', 'Meera Kulkarni', 8.33], ['HireRight Staffing', 'HRS', 'Sanjay Rao', 7.5]] as [$name, $code, $contact, $commission]) {
            $this->put('recruitment_vendors', ['code' => $code], [
                'name' => $name, 'contact_person' => $contact,
                'email' => strtolower($code) . '@vendor.example.com', 'phone' => '+91 99000 1' . rand(1000, 9999),
                'commission_rate' => $commission, 'status' => 'active', 'notes' => 'Empanelled vendor',
            ]);
        }
        foreach (['Top Talent' => '#10B981', 'Immediate Joiner' => '#0EA5E9', 'Relocation Needed' => '#F59E0B', 'Rehire' => '#8B5CF6'] as $name => $color) {
            $this->put('candidate_tags', ['name' => $name], ['color' => $color]);
        }
    }

    private function seedRecruitment(): void
    {
        $hr = $this->hrUser();
        $manager = $this->managerUser();
        $pipelineId = $this->hasTable('hiring_pipelines')
            ? DB::table('hiring_pipelines')->where('company_id', $this->cid)->where('is_default', true)->value('id')
            : null;
        $stages = $pipelineId
            ? DB::table('pipeline_stages')->where('pipeline_id', $pipelineId)->orderBy('sort_order')->get()
            : collect();
        $stageFor = function (string $type) use ($stages) {
            return $stages->firstWhere('stage_type', $type)?->id;
        };

        $jobs = [
            ['Senior React Developer', 'Engineering', 'Information Technology', 'Full-time', 'Bengaluru Tech Center', 'hybrid', 4, 8, 1800000, 2800000, 2, 'React, TypeScript, Redux, REST APIs', 'High'],
            ['Laravel Backend Developer', 'Engineering', 'Information Technology', 'Full-time', 'Remote — India', 'remote', 3, 6, 1200000, 2000000, 2, 'PHP, Laravel, MySQL, Redis', 'High'],
            ['Inside Sales Executive', 'Sales & Business Development', 'Sales', 'Full-time', 'Gurugram Office', 'onsite', 1, 3, 400000, 600000, 3, 'B2B sales, CRM, negotiation', 'Medium'],
            ['HR Generalist', 'Human Resources', 'Human Resources', 'Full-time', 'Mumbai Head Office', 'onsite', 2, 5, 600000, 900000, 1, 'Onboarding, HRMS, payroll coordination', 'Medium'],
            ['Digital Marketing Intern', 'Marketing', 'Marketing', 'Internship', 'Gurugram Office', 'hybrid', 0, 1, 180000, 240000, 2, 'SEO, social media, content', 'Low'],
        ];

        $jobIds = [];
        foreach ($jobs as $i => [$title, $category, $department, $type, $location, $mode, $minExp, $maxExp, $minSal, $maxSal, $positions, $skills, $priority]) {
            $n = str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
            $departmentId = $this->idOf('departments', $department);

            $requisitionId = $this->put('job_requisitions', ['requisition_code' => "REQ-{$this->cid}-{$n}"], [
                'title' => $title,
                'job_category_id' => $this->idOf('job_categories', $category),
                'department_id' => $departmentId,
                'requested_by' => $manager,
                'positions_count' => $positions,
                'budget_min' => $minSal, 'budget_max' => $maxSal,
                'skills_required' => $skills,
                'education_required' => $type === 'Internship' ? 'Pursuing graduation' : 'Graduate in a relevant field',
                'experience_required' => "{$minExp}-{$maxExp} years",
                'description' => "We are hiring a {$title}.",
                'responsibilities' => "Own deliverables as a {$title} and collaborate with cross-functional teams.",
                'status' => $i === 4 ? 'Pending' : 'Approved',
                'approval_date' => $i === 4 ? null : now()->subDays(30 - $i),
                'priority' => $priority,
                'approved_by' => $i === 4 ? null : $this->cid,
            ]);

            if ($requisitionId) {
                $this->put('requisition_approvals', ['requisition_id' => $requisitionId, 'step_order' => 1], [
                    'approver_role' => 'company', 'approver_id' => $this->cid,
                    'status' => $i === 4 ? 'Pending' : 'Approved',
                    'comments' => $i === 4 ? null : 'Budget approved',
                    'acted_at' => $i === 4 ? null : now()->subDays(30 - $i),
                    'created_by' => $manager,
                ]);
            }

            if ($i === 4) {
                continue; // pending requisition, no posting yet
            }

            $published = $i !== 3;
            $jobIds[$title] = $this->put('job_postings', ['job_code' => "JOB-{$this->cid}-{$n}"], [
                'requisition_id' => $requisitionId,
                'hiring_pipeline_id' => $pipelineId,
                'job_type_id' => $this->idOf('job_types', $type),
                'location_id' => $this->idOf('job_locations', $location),
                'department_id' => $departmentId,
                'title' => $title,
                'seo_slug' => Str::slug($title) . '-' . $this->cid,
                'work_mode' => $mode,
                'min_experience' => $minExp, 'max_experience' => $maxExp,
                'min_salary' => $minSal, 'max_salary' => $maxSal,
                'description' => "Join our team as a {$title}. You will work on meaningful problems with a supportive team.",
                'requirements' => $skills,
                'benefits' => 'Health insurance, flexible hours, learning budget, quarterly offsites',
                'application_deadline' => now()->addDays(30)->toDateString(),
                'is_published' => $published,
                'publish_date' => $published ? now()->subDays(20 - $i) : null,
                'is_featured' => $i === 0,
                'is_internal' => false,
                'openings_count' => $positions,
                'views_count' => $published ? 120 + $i * 37 : 0,
                'status' => $published ? 'Published' : 'Draft',
            ]);

            foreach (array_map('trim', explode(',', $skills)) as $skill) {
                $this->put('job_skills', ['job_posting_id' => $jobIds[$title], 'skill_name' => $skill], ['skill_level' => 'intermediate', 'is_required' => true]);
            }
        }

        // interview rounds per job
        $roundIds = [];
        foreach ($jobIds as $title => $jobId) {
            foreach ([['Technical Round', 1, 'interview', 'technical-interview'], ['HR Round', 2, 'interview', 'hr-interview']] as [$name, $seq, $stageType, $slug]) {
                $roundIds[$title][$seq] = $this->put('interview_rounds', ['job_id' => $jobId, 'sequence_number' => $seq], [
                    'name' => $name, 'description' => "{$name} for {$title}", 'status' => 'active',
                    'stage_type' => $stageType, 'is_mandatory' => true, 'passing_score' => 3.5,
                    'pipeline_stage_id' => $stages->firstWhere('slug', $slug)?->id,
                ]);
            }
        }

        // candidates: [first, last, job, source, status, exp, current company, current salary, expected]
        $candidates = [
            ['Aditya', 'Joshi', 'Senior React Developer', 'LinkedIn', 'Hired', 6, 'Infosys', 1900000, 2500000],
            ['Ishita', 'Bansal', 'Senior React Developer', 'Naukri.com', 'Offer', 5, 'Wipro', 1600000, 2200000],
            ['Manish', 'Kumar', 'Senior React Developer', 'Employee Referral', 'Interview', 7, 'TCS', 2100000, 2700000],
            ['Ritika', 'Saxena', 'Laravel Backend Developer', 'Company Website', 'Interview', 4, 'Freshworks', 1300000, 1800000],
            ['Siddharth', 'Rao', 'Laravel Backend Developer', 'Recruitment Agency', 'Screening', 3, 'Zoho', 1100000, 1500000],
            ['Kavya', 'Menon', 'Inside Sales Executive', 'Naukri.com', 'New', 2, 'Byju\'s', 450000, 550000],
            ['Harsh', 'Agarwal', 'Inside Sales Executive', 'LinkedIn', 'Rejected', 1, 'Justdial', 350000, 500000],
            ['Tanvi', 'Shah', 'HR Generalist', 'Employee Referral', 'Screening', 3, 'Quess Corp', 650000, 850000],
            ['Nikhil', 'Chauhan', 'Senior React Developer', 'LinkedIn', 'New', 4, 'Paytm', 1700000, 2300000],
            ['Meghna', 'Pillai', 'Laravel Backend Developer', 'Naukri.com', 'Offer', 5, 'Razorpay', 1500000, 2000000],
        ];

        $statusMap = ['New' => 'Applied', 'Screening' => 'Screening', 'Interview' => 'Interview', 'Offer' => 'Offer', 'Hired' => 'Hired', 'Rejected' => 'Rejected'];
        $stageTypeMap = ['New' => 'applied', 'Screening' => 'screening', 'Interview' => 'interview', 'Offer' => 'offer', 'Hired' => 'hired', 'Rejected' => 'rejected'];
        $tags = DB::table('candidate_tags')->where('company_id', $this->cid)->pluck('id', 'name');
        $referrer = $this->user('karan.malhotra@example.com');

        foreach ($candidates as $c => [$first, $last, $job, $source, $status, $exp, $currentCompany, $currentSalary, $expected]) {
            $jobId = $jobIds[$job] ?? null;
            if (! $jobId) {
                continue;
            }
            $email = strtolower("{$first}.{$last}") . '@mail.example.com';
            $sourceId = $this->idOf('candidate_sources', $source);
            $applied = now()->subDays(25 - $c * 2)->toDateString();
            $phone = '+91 99' . str_pad((string) (10203040 + $c * 1013), 8, '0', STR_PAD_LEFT);

            $profileId = $this->put('candidate_profiles', ['email' => $email], [
                'first_name' => $first, 'last_name' => $last, 'phone' => $phone,
                'gender' => $c % 2 ? 'female' : 'male',
                'current_company' => $currentCompany, 'current_position' => 'Associate',
                'experience_years' => $exp, 'current_salary' => $currentSalary, 'expected_salary' => $expected,
                'notice_period' => $c % 3 === 0 ? 'Immediate' : '30 days',
                'linkedin_url' => 'https://www.linkedin.com/in/' . strtolower($first . '-' . $last),
                'skills' => $job,
                'education' => [['degree' => 'B.Tech', 'institute' => 'NIT Trichy', 'year' => now()->year - $exp - 1]],
                'work_experience' => [['company' => $currentCompany, 'title' => 'Associate', 'years' => $exp]],
                'city' => ['Bengaluru', 'Pune', 'Hyderabad', 'Mumbai', 'Gurugram'][$c % 5],
                'country' => 'India',
                'created_by' => $hr,
            ]);

            $candidateId = $this->put('candidates', ['email' => $email, 'job_id' => $jobId], [
                'source_id' => $sourceId,
                'candidate_profile_id' => $profileId,
                'referral_employee_id' => $source === 'Employee Referral' ? $referrer : null,
                'first_name' => $first, 'last_name' => $last, 'phone' => $phone,
                'current_company' => $currentCompany, 'current_position' => 'Associate',
                'experience_years' => $exp, 'current_salary' => $currentSalary, 'expected_salary' => $expected,
                'notice_period' => $c % 3 === 0 ? 'Immediate' : '30 days',
                'skills' => $job, 'education' => 'B.Tech',
                'linkedin_url' => 'https://www.linkedin.com/in/' . strtolower($first . '-' . $last),
                'status' => $status,
                'application_date' => $applied,
                'created_by' => $hr,
            ]);

            $applicationId = null;
            if ($profileId) {
                $applicationId = $this->put('recruitment_applications', ['job_posting_id' => $jobId, 'candidate_profile_id' => $profileId], [
                    'candidate_id' => $candidateId,
                    'pipeline_id' => $pipelineId,
                    'current_stage_id' => $stageFor($stageTypeMap[$status]),
                    'source_id' => $sourceId,
                    'referral_employee_id' => $source === 'Employee Referral' ? $referrer : null,
                    'vendor_id' => $source === 'Recruitment Agency' ? $this->idOf('recruitment_vendors', 'TBC', 'code') : null,
                    'application_code' => sprintf('APP-%d-%04d', $this->cid, $c + 1),
                    'status' => $statusMap[$status],
                    'applied_at' => $applied,
                    'overall_score' => in_array($status, ['Offer', 'Hired', 'Interview'], true) ? [4.2, 3.9, 4.5][$c % 3] : null,
                    'cover_letter' => "I am excited to apply for the {$job} role.",
                    'rejected_at' => $status === 'Rejected' ? now()->subDays(5) : null,
                    'rejection_reason' => $status === 'Rejected' ? 'Insufficient B2B sales experience' : null,
                    'hired_at' => $status === 'Hired' ? now()->subDays(3) : null,
                    'created_by' => $hr,
                ]);

                if ($applicationId) {
                    $path = ['applied'];
                    foreach (['screening', 'interview', 'offer', 'hired'] as $step) {
                        if (array_search($stageTypeMap[$status], ['applied', 'screening', 'interview', 'offer', 'hired'], true) >= array_search($step, ['applied', 'screening', 'interview', 'offer', 'hired'], true)) {
                            $path[] = $step;
                        }
                    }
                    if ($status === 'Rejected') {
                        $path = ['applied', 'screening', 'rejected'];
                    }
                    $previous = null;
                    foreach ($path as $k => $step) {
                        $to = $stageFor($step);
                        $this->put('application_stage_history', ['application_id' => $applicationId, 'to_status' => ucfirst($step)], [
                            'from_stage_id' => $previous, 'to_stage_id' => $to,
                            'from_status' => $k ? ucfirst($path[$k - 1]) : null,
                            'notes' => $k ? 'Moved to ' . ucfirst($step) : 'Application received',
                            'moved_by' => $hr,
                            'moved_at' => now()->subDays(25 - $c * 2 - $k * 2),
                            'created_by' => $hr,
                        ]);
                        $previous = $to;
                    }
                }

                if ($c % 3 === 0 && isset($tags['Top Talent'])) {
                    $this->put('candidate_tag_assignments', ['candidate_profile_id' => $profileId, 'tag_id' => $tags['Top Talent']]);
                }
                if ($c % 3 === 0 && isset($tags['Immediate Joiner'])) {
                    $this->put('candidate_tag_assignments', ['candidate_profile_id' => $profileId, 'tag_id' => $tags['Immediate Joiner']]);
                }
                $this->put('candidate_notes', ['candidate_profile_id' => $profileId, 'application_id' => $applicationId], [
                    'note' => "Spoke with {$first}: notice period " . ($c % 3 === 0 ? 'immediate' : '30 days') . ', open to ' . ['hybrid', 'remote', 'onsite'][$c % 3] . ' work.',
                    'is_private' => false,
                    'created_by' => $hr,
                ]);
            }

            if (! $candidateId) {
                continue;
            }

            // interviews
            if (in_array($status, ['Interview', 'Offer', 'Hired', 'Rejected'], true)) {
                $rounds = $status === 'Interview' ? [1, 2] : [1, 2];
                foreach ($rounds as $seq) {
                    $upcoming = $status === 'Interview' && $seq === 2;
                    $date = $upcoming ? now()->addDays(2 + $c % 3) : now()->subDays(12 - $seq * 3);
                    $interviewers = $seq === 1 ? [$manager, $this->user('karan.malhotra@example.com') ?? $manager] : [$hr];
                    $interviewers = array_values(array_unique($interviewers));

                    $interviewId = $this->put('interviews', ['candidate_id' => $candidateId, 'round_id' => $roundIds[$job][$seq] ?? null], [
                        'job_id' => $jobId,
                        'interview_type_id' => $this->idOf('interview_types', $seq === 1 ? 'Technical' : 'HR'),
                        'pipeline_stage_id' => $stages->firstWhere('slug', $seq === 1 ? 'technical-interview' : 'hr-interview')?->id,
                        'round_name' => $seq === 1 ? 'Technical Round' : 'HR Round',
                        'round_sequence' => $seq,
                        'mode' => $seq === 1 ? 'online' : 'offline',
                        'scheduled_date' => $date->toDateString(),
                        'scheduled_time' => $seq === 1 ? '11:00:00' : '15:30:00',
                        'duration' => $seq === 1 ? 60 : 30,
                        'location' => $seq === 1 ? null : 'Conference Room B',
                        'meeting_link' => $seq === 1 ? 'https://meet.google.com/xyz-abcd-efg' : null,
                        'interviewers' => $interviewers,
                        'status' => $upcoming ? 'Scheduled' : 'Completed',
                        'feedback_submitted' => ! $upcoming,
                        'result' => $upcoming ? 'pending' : ($status === 'Rejected' ? 'rejected' : 'selected'),
                        'created_by' => $hr,
                    ]);

                    if (! $interviewId) {
                        continue;
                    }

                    foreach ($interviewers as $k => $interviewer) {
                        $this->put('interview_panels', ['interview_id' => $interviewId, 'interviewer_id' => $interviewer], [
                            'role' => $k === 0 ? 'Lead' : 'Panelist', 'is_lead' => $k === 0,
                            'feedback_required' => true, 'feedback_submitted' => ! $upcoming,
                        ]);
                    }

                    if (! $upcoming) {
                        $good = $status !== 'Rejected';
                        $this->put('interview_feedback', ['interview_id' => $interviewId, 'interviewer_id' => (string) $interviewers[0]], [
                            'evaluation_template_id' => $seq === 1 ? $this->idOf('evaluation_templates', 'Technical Interview Scorecard') : null,
                            'technical_rating' => $good ? 4 : 2,
                            'communication_rating' => $good ? 4 : 3,
                            'cultural_fit_rating' => $good ? 5 : 3,
                            'overall_rating' => $good ? 4 : 2,
                            'category_scores' => $seq === 1 ? ['problem_solving' => $good ? 4 : 2, 'coding' => $good ? 4 : 2, 'system_design' => $good ? 4 : 2, 'communication' => $good ? 4 : 3] : null,
                            'weighted_score' => $good ? 4.0 : 2.2,
                            'strengths' => $good ? 'Strong fundamentals and clear communication.' : 'Good attitude.',
                            'weaknesses' => $good ? 'Limited exposure to large-scale systems.' : 'Gaps in core concepts.',
                            'comments' => $good ? 'Recommend moving forward.' : 'Not a fit for this role right now.',
                            'recommendation' => $good ? ($seq === 1 ? 'Strong Hire' : 'Hire') : 'Reject',
                            'created_by' => $interviewers[0],
                        ]);
                    }
                }

                $this->put('candidate_assessments', ['candidate_id' => $candidateId, 'assessment_name' => 'Online Coding Test'], [
                    'score' => $status === 'Rejected' ? 38 : 82, 'max_score' => 100,
                    'pass_fail_status' => $status === 'Rejected' ? 'Fail' : 'Pass',
                    'comments' => 'HackerRank assessment',
                    'assessment_date' => now()->subDays(15)->toDateString(),
                    'conducted_by' => $hr,
                    'created_by' => $hr,
                ]);
            }

            // offers
            if (in_array($status, ['Offer', 'Hired'], true)) {
                $offerStatus = $status === 'Hired' ? 'Accepted' : ($c === 1 ? 'Released' : 'Pending Approval');
                $salary = $expected;
                $offerId = $this->put('offers', ['candidate_id' => $candidateId], [
                    'job_id' => $jobId,
                    'department_id' => $this->idOf('departments', 'Information Technology'),
                    'offer_date' => now()->subDays(6)->toDateString(),
                    'position' => $job,
                    'salary' => $salary,
                    'bonus' => round($salary * 0.1, 2),
                    'benefits' => 'Health insurance for family, ₹50,000 learning budget, 24 days paid leave',
                    'compensation_breakup' => ['basic' => round($salary * 0.5), 'hra' => round($salary * 0.2), 'special_allowance' => round($salary * 0.2), 'variable' => round($salary * 0.1)],
                    'start_date' => now()->addDays(30)->toDateString(),
                    'joining_date' => now()->addDays(30)->toDateString(),
                    'expiration_date' => now()->addDays(7)->toDateString(),
                    'status' => $offerStatus,
                    'response_date' => $offerStatus === 'Accepted' ? now()->subDays(3)->toDateString() : null,
                    'released_at' => in_array($offerStatus, ['Released', 'Accepted'], true) ? now()->subDays(5) : null,
                    'joining_confirmed_at' => $offerStatus === 'Accepted' ? now()->subDays(3) : null,
                    'approved_by' => $offerStatus === 'Pending Approval' ? null : $this->cid,
                    'created_by' => $hr,
                ]);

                if ($offerId) {
                    $this->put('offer_approvals', ['offer_id' => $offerId, 'step_order' => 1], [
                        'approver_role' => 'company', 'approver_id' => $this->cid,
                        'status' => $offerStatus === 'Pending Approval' ? 'Pending' : 'Approved',
                        'comments' => $offerStatus === 'Pending Approval' ? null : 'Within budget',
                        'acted_at' => $offerStatus === 'Pending Approval' ? null : now()->subDays(5),
                        'created_by' => $hr,
                    ]);
                }

                if ($status === 'Hired' && ($checklist = $this->idOf('onboarding_checklists', 'Standard Onboarding'))) {
                    $this->put('candidate_onboarding', ['candidate_id' => $candidateId, 'checklist_id' => $checklist], [
                        'start_date' => now()->addDays(30)->toDateString(),
                        'buddy_employee_id' => $this->user('employee@example.com'),
                        'status' => 'In Progress',
                        'progress' => 30,
                    ]);
                }
            }
        }

        // employee referral (portal)
        if ($referrer && ($jobId = $jobIds['Laravel Backend Developer'] ?? null)) {
            $this->put('recruitment_referrals', ['candidate_email' => 'farhan.qureshi@mail.example.com'], [
                'referring_employee_id' => $referrer,
                'job_posting_id' => $jobId,
                'referral_code' => sprintf('REF-%d-0001', $this->cid),
                'candidate_name' => 'Farhan Qureshi',
                'candidate_phone' => '+91 98450 22110',
                'notes' => 'Former colleague, strong Laravel and AWS experience.',
                'status' => 'Submitted',
                'bonus_amount' => 25000,
                'created_by' => $referrer,
            ]);
        }
    }

    private function seedCampus(): void
    {
        if (! $this->hasTable('recruitment_colleges')) {
            return;
        }

        $colleges = [
            ['IIT Bombay', 'university', 'Maharashtra', 'West', 'Mumbai HQ', 'Mumbai', '400076', 'A'],
            ['NIT Karnataka, Surathkal', 'institute', 'Karnataka', 'South', 'Bengaluru HQ', 'Mangaluru', '575025', 'A'],
            ['Delhi Technological University', 'university', 'Delhi', 'North', 'Gurugram HQ', 'New Delhi', '110042', 'B'],
            ['Symbiosis Institute of Technology', 'college', 'Maharashtra', 'West', 'Mumbai HQ', 'Pune', '412115', 'B'],
        ];

        $collegeIds = [];
        foreach ($colleges as $i => [$name, $type, $state, $zone, $hq, $city, $pin, $tier]) {
            $collegeIds[$name] = $this->put('recruitment_colleges', ['name' => $name], [
                'code' => sprintf('CLG-%d-%03d', $this->cid, $i + 1),
                'college_type' => $type, 'country' => 'India', 'state' => $state, 'zone' => $zone,
                'hq_name' => $hq, 'city' => $city, 'pincode' => $pin, 'tier' => $tier,
                'website' => 'https://www.' . Str::slug($name) . '.example.edu',
                'contact_person' => 'Training & Placement Officer',
                'contact_email' => 'placements@' . Str::slug($name) . '.example.edu',
                'contact_phone' => '+91 98' . (70000000 + $i * 1234),
                'is_active' => true,
                'created_by' => $this->hrUser(),
            ]);
        }

        $pipelineId = DB::table('hiring_pipelines')->where('company_id', $this->cid)->where('is_default', true)->value('id');

        $drives = [
            ['Campus Drive — Graduate Engineer Trainee', 'IIT Bombay', 'offline', 'trainee', 'registration_open', -5, 10, 20, 'Main Auditorium, IIT Bombay'],
            ['Summer Internship — Marketing', 'Symbiosis Institute of Technology', 'online', 'internship', 'published', 3, 20, 30, 'Online (Google Meet)'],
            ['Pool Campus — Software Engineer', 'NIT Karnataka, Surathkal', 'hybrid', 'fulltime', 'completed', -60, -45, -40, 'NITK Placement Cell'],
        ];

        $driveIds = [];
        foreach ($drives as $i => [$title, $college, $mode, $hiring, $status, $regStart, $regEnd, $driveDay, $venue]) {
            $collegeRow = $colleges[array_search($college, array_column($colleges, 0), true)];
            $driveIds[$title] = $this->put('campus_drives', ['title' => $title], [
                'college_id' => $collegeIds[$college] ?? null,
                'pipeline_id' => $pipelineId,
                'drive_code' => sprintf('DRV-%d-%04d', $this->cid, $i + 1),
                'campus_type' => $mode, 'hiring_type' => $hiring,
                'description' => "{$title} at {$college}",
                'eligibility_criteria' => 'B.Tech / M.Tech ' . now()->year . ' batch, minimum 7.0 CGPA, no active backlogs',
                'registration_start_date' => now()->addDays($regStart)->toDateString(),
                'registration_end_date' => now()->addDays($regEnd)->toDateString(),
                'drive_date' => now()->addDays($driveDay)->toDateString(),
                'venue' => $venue,
                'coordinator_name' => 'Neha Gupta',
                'coordinator_email' => 'neha.gupta@example.com',
                'coordinator_mobile' => '+91 98200 45678',
                'public_token' => Str::lower(Str::random(40)),
                'status' => $status,
                'country' => 'India', 'state' => $collegeRow[2], 'zone' => $collegeRow[3], 'city' => $collegeRow[5],
                'created_by' => $this->hrUser(),
            ]);
        }

        // campus applicants
        $students = [
            ['Ayesha', 'Khan', 'Computer Science', 9.1, 'Applied'],
            ['Rohit', 'Deshmukh', 'Information Technology', 8.4, 'Screening'],
            ['Sanya', 'Malik', 'Electronics', 7.8, 'Interview'],
            ['Varun', 'Bhat', 'Computer Science', 8.9, 'Hired'],
        ];
        $driveTitle = 'Campus Drive — Graduate Engineer Trainee';
        $driveId = $driveIds[$driveTitle] ?? null;
        $source = $this->idOf('candidate_sources', 'Campus');

        foreach ($students as $s => [$first, $last, $stream, $cgpa, $status]) {
            $email = strtolower("{$first}.{$last}") . '@student.example.edu';
            $profileId = $this->put('candidate_profiles', ['email' => $email], [
                'first_name' => $first, 'last_name' => $last,
                'phone' => '+91 90' . (11223300 + $s * 77),
                'gender' => $s % 2 ? 'male' : 'female',
                'date_of_birth' => now()->subYears(22)->subDays($s * 40)->toDateString(),
                'experience_years' => 0, 'notice_period' => 'Immediate',
                'skills' => 'Java, Python, Data Structures, SQL',
                'city' => 'Mumbai', 'state' => 'Maharashtra', 'zone' => 'West', 'country' => 'India',
                'preferred_role' => 'Graduate Engineer Trainee', 'relocate_ready' => true,
                'declaration_accepted_at' => now()->subDays(4),
            ]);
            if (! $profileId) {
                continue;
            }

            $this->put('candidate_educations', ['candidate_profile_id' => $profileId, 'qualification' => 'B.Tech'], [
                'stream' => $stream, 'college_name' => 'IIT Bombay', 'university' => 'IIT Bombay',
                'passing_year' => now()->year, 'cgpa' => $cgpa, 'percentage' => round($cgpa * 9.5, 2), 'active_backlogs' => 0,
            ]);

            if ($driveId) {
                $this->put('recruitment_applications', ['campus_drive_id' => $driveId, 'candidate_profile_id' => $profileId], [
                    'job_posting_id' => null,
                    'pipeline_id' => $pipelineId,
                    'current_stage_id' => $pipelineId ? DB::table('pipeline_stages')->where('pipeline_id', $pipelineId)->where('stage_type', strtolower($status === 'Applied' ? 'applied' : ($status === 'Hired' ? 'hired' : ($status === 'Interview' ? 'interview' : 'screening'))))->value('id') : null,
                    'source_id' => $source,
                    'application_code' => sprintf('CMP-%d-%04d', $this->cid, $s + 1),
                    'status' => $status,
                    'applied_at' => now()->subDays(4 - $s % 3)->toDateString(),
                    'hired_at' => $status === 'Hired' ? now()->subDay() : null,
                    'country' => 'India', 'state' => 'Maharashtra', 'zone' => 'West', 'city' => 'Mumbai',
                ]);
            }
        }
    }

    // ------------------------------------------------------------------------------------------
    // Contracts, documents, meetings
    // ------------------------------------------------------------------------------------------

    private function seedContracts(): void
    {
        $types = [
            'Permanent' => [null, 6, 60, false, 'Permanent employment'],
            'Fixed Term' => [12, 3, 30, true, 'Fixed-term contract, renewable'],
            'Probation' => [6, 6, 15, true, 'Probationary employment'],
            'Internship' => [6, 0, 7, false, 'Internship agreement'],
        ];
        foreach ($types as $name => [$duration, $probation, $notice, $renewable, $description]) {
            $this->put('contract_types', ['name' => $name], [
                'description' => $description, 'default_duration_months' => $duration,
                'probation_period_months' => $probation, 'notice_period_days' => $notice,
                'is_renewable' => $renewable, 'status' => 'active',
            ]);
        }

        foreach ($types as $name => $unused) {
            $typeId = $this->idOf('contract_types', $name);
            $this->put('contract_templates', ['name' => "{$name} Employment Agreement"], [
                'contract_type_id' => $typeId,
                'description' => "Standard {$name} agreement",
                'template_content' => "This {$name} Employment Agreement is made between {company_name} and {employee_name}, effective {start_date}. The employee will be paid a monthly basic salary of {basic_salary}. Notice period: {notice_period} days.",
                'variables' => ['company_name', 'employee_name', 'start_date', 'basic_salary', 'notice_period'],
                'clauses' => ['Confidentiality', 'Non-solicitation', 'Intellectual property', 'Termination'],
                'is_default' => $name === 'Permanent',
                'status' => 'active',
            ]);
        }

        $staff = $this->staffList();
        foreach ($staff as $p => $person) {
            $type = $p % 4 === 3 ? 'Fixed Term' : 'Permanent';
            $start = now()->subMonths(6 + $p * 4)->startOfMonth();
            $end = $type === 'Fixed Term' ? now()->addDays(20 + $p * 3) : null;

            $contractId = $this->put('employee_contracts', ['contract_number' => sprintf('CTR-%d-%04d', $this->cid, $p + 1)], [
                'employee_id' => $person->id,
                'contract_type_id' => $this->idOf('contract_types', $type),
                'start_date' => $start->toDateString(),
                'end_date' => $end?->toDateString(),
                'basic_salary' => $person->salary,
                'allowances' => ['hra' => round($person->salary * 0.4), 'transport' => 1600, 'medical' => 1250],
                'benefits' => ['Health insurance', 'Provident fund', 'Gratuity'],
                'terms_conditions' => 'As per the company HR policy.',
                'status' => 'Active',
                'approved_by' => $this->cid,
                'approved_at' => $start,
            ]);

            if ($type === 'Fixed Term' && $contractId && $end) {
                $this->put('contract_renewals', ['contract_id' => $contractId], [
                    'renewal_number' => sprintf('REN-%d-%04d', $this->cid, $p + 1),
                    'current_end_date' => $end->toDateString(),
                    'new_start_date' => $end->copy()->addDay()->toDateString(),
                    'new_end_date' => $end->copy()->addYear()->toDateString(),
                    'new_basic_salary' => round($person->salary * 1.08, 2),
                    'changes_summary' => '8% increment on renewal',
                    'status' => $p % 8 === 3 ? 'Pending' : 'Approved',
                    'reason' => 'Good performance during the contract term',
                    'requested_by' => $this->hrUser(),
                    'approved_by' => $p % 8 === 3 ? null : $this->cid,
                    'approved_at' => $p % 8 === 3 ? null : now()->subDays(2),
                ]);
            }
        }
    }

    private function seedDocuments(): void
    {
        $categories = [
            'Policies' => ['#3B82F6', 'Shield', true],
            'Handbooks' => ['#10B981', 'BookOpen', true],
            'Forms' => ['#F59E0B', 'FileText', false],
            'Compliance' => ['#EF4444', 'Scale', true],
        ];
        $order = 0;
        foreach ($categories as $name => [$color, $icon, $mandatory]) {
            $this->put('document_categories', ['name' => $name], [
                'description' => "{$name} documents", 'color' => $color, 'icon' => $icon,
                'sort_order' => ++$order, 'is_mandatory' => $mandatory, 'status' => 'active',
            ]);
        }

        $documents = [
            ['Employee Handbook ' . now()->year, 'Handbooks', 'employee-handbook.pdf', 2457600, 'Published', true],
            ['Leave Policy', 'Policies', 'leave-policy.pdf', 312000, 'Published', true],
            ['Code of Conduct', 'Policies', 'code-of-conduct.pdf', 421000, 'Published', true],
            ['POSH Policy', 'Compliance', 'posh-policy.pdf', 268000, 'Published', true],
            ['Travel Reimbursement Form', 'Forms', 'travel-reimbursement-form.docx', 54000, 'Approved', false],
            ['Remote Work Guidelines (Draft)', 'Policies', 'remote-work-guidelines.pdf', 198000, 'Under Review', false],
        ];

        $staff = $this->staffList();
        foreach ($documents as $d => [$title, $category, $file, $size, $status, $ack]) {
            $docId = $this->put('hr_documents', ['title' => $title], [
                'category_id' => $this->idOf('document_categories', $category),
                'description' => $title,
                'file_name' => $file,
                'file_path' => 'hr-documents/' . $file,
                'file_type' => pathinfo($file, PATHINFO_EXTENSION),
                'file_size' => $size,
                'version' => '1.' . $d,
                'status' => $status,
                'effective_date' => now()->startOfYear()->toDateString(),
                'expiry_date' => now()->endOfYear()->addYear()->toDateString(),
                'requires_acknowledgment' => $ack,
                'download_count' => $status === 'Published' ? 20 + $d * 7 : 0,
                'uploaded_by' => $this->hrUser(),
                'approved_by' => in_array($status, ['Published', 'Approved'], true) ? $this->cid : null,
                'approved_at' => in_array($status, ['Published', 'Approved'], true) ? now()->subDays(30) : null,
            ]);

            if ($ack && $docId) {
                foreach ($staff as $p => $person) {
                    $done = ($p + $d) % 3 !== 0;
                    $this->put('document_acknowledgments', ['document_id' => $docId, 'user_id' => $person->id], [
                        'status' => $done ? 'Acknowledged' : 'Pending',
                        'acknowledged_at' => $done ? now()->subDays(5 + $p) : null,
                        'due_date' => now()->addDays(7)->toDateString(),
                        'acknowledgment_note' => $done ? 'Read and understood.' : null,
                        'assigned_by' => $this->hrUser(),
                        'assigned_at' => now()->subDays(20),
                    ]);
                }
            }
        }

        foreach ([
            ['Experience Letter', 'Forms', "To whom it may concern,\n\nThis is to certify that {employee_name} worked with {company_name} as {designation} from {joining_date} to {last_working_day}.\n\nWe wish them success.\n\nHR Department"],
            ['Salary Certificate', 'Forms', "This is to certify that {employee_name}, {designation}, draws a monthly gross salary of {gross_salary}.\n\nHR Department"],
            ['Address Proof Letter', 'Forms', "This is to certify that {employee_name} is employed with {company_name} and resides at {address}.\n\nHR Department"],
        ] as [$name, $category, $content]) {
            preg_match_all('/\{([a-z_]+)\}/', $content, $m);
            $this->put('document_templates', ['name' => $name], [
                'category_id' => $this->idOf('document_categories', $category),
                'description' => $name,
                'template_content' => $content,
                'placeholders' => array_values(array_unique($m[1])),
                'default_values' => ['company_name' => $this->company->name],
                'is_default' => false,
                'file_format' => 'pdf',
                'status' => 'active',
            ]);
        }
    }

    private function seedMeetings(): void
    {
        foreach ([
            ['Team Standup', '#3B82F6', 15], ['One-on-One', '#10B981', 30], ['Department Review', '#F59E0B', 60],
            ['Town Hall', '#8B5CF6', 90], ['Client Meeting', '#EF4444', 60],
        ] as [$name, $color, $duration]) {
            $this->put('meeting_types', ['name' => $name], ['description' => $name, 'color' => $color, 'default_duration' => $duration, 'status' => 'active']);
        }
        foreach ([
            ['Conference Room A', 'Physical', 'Head Office, 5th floor', 12, ['Projector', 'Whiteboard', 'Video conferencing'], null],
            ['Conference Room B', 'Physical', 'Bengaluru Tech Center, 2nd floor', 8, ['TV screen', 'Whiteboard'], null],
            ['Board Room', 'Physical', 'Head Office, 6th floor', 20, ['Projector', 'Video conferencing', 'Speakerphone'], null],
            ['Google Meet', 'Virtual', null, 100, null, 'https://meet.google.com'],
        ] as [$name, $type, $location, $capacity, $equipment, $url]) {
            $this->put('meeting_rooms', ['name' => $name], [
                'description' => $name, 'type' => $type, 'location' => $location, 'capacity' => $capacity,
                'equipment' => $equipment, 'booking_url' => $url, 'status' => 'active',
            ]);
        }

        $staff = $this->staffList();
        $ids = array_column($staff, 'id');
        $manager = $this->managerUser();
        $hr = $this->hrUser();

        $meetings = [
            ['Sprint planning', 'Team Standup', 'Conference Room B', $manager, -7, '10:00', '10:30', 'Completed', 'Weekly'],
            ['Monthly HR review', 'Department Review', 'Conference Room A', $hr, -3, '15:00', '16:00', 'Completed', 'Monthly'],
            ['Quarterly town hall', 'Town Hall', 'Board Room', $this->cid, 4, '16:00', '17:30', 'Scheduled', 'None'],
            ['1:1 — Aarav and Rohan', 'One-on-One', 'Google Meet', $manager, 1, '12:00', '12:30', 'Scheduled', 'Weekly'],
            ['Client demo — HRMS rollout', 'Client Meeting', 'Google Meet', $this->user('rahul.verma@example.com') ?? $manager, 6, '11:00', '12:00', 'Scheduled', 'None'],
        ];

        foreach ($meetings as $m => [$title, $type, $room, $organizer, $offset, $start, $end, $status, $recurrence]) {
            $date = now()->addDays($offset);
            while ($date->isWeekend()) {
                $date->addDay();
            }
            $meetingId = $this->put('meetings', ['title' => $title], [
                'type_id' => $this->idOf('meeting_types', $type),
                'room_id' => $this->idOf('meeting_rooms', $room),
                'organizer_id' => $organizer,
                'description' => $title,
                'meeting_date' => $date->toDateString(),
                'start_time' => $start . ':00',
                'end_time' => $end . ':00',
                'duration' => (int) Carbon::parse($start)->diffInMinutes(Carbon::parse($end)),
                'agenda' => "1. Updates\n2. Blockers\n3. Next steps",
                'status' => $status,
                'recurrence' => $recurrence,
                'recurrence_end_date' => $recurrence === 'None' ? null : now()->addMonths(3)->toDateString(),
            ]);
            if (! $meetingId) {
                continue;
            }

            $attendees = match ($m) {
                0 => array_filter([$this->user('employee@example.com'), $this->user('karan.malhotra@example.com'), $manager]),
                1 => array_filter([$hr, $this->user('neha.gupta@example.com'), $this->cid]),
                3 => array_filter([$this->user('employee@example.com'), $manager]),
                4 => array_filter([$this->user('rahul.verma@example.com'), $this->user('vikram.singh@example.com'), $manager]),
                default => $ids,
            };

            foreach (array_values(array_unique($attendees)) as $a => $user) {
                $past = $status === 'Completed';
                $this->put('meeting_attendees', ['meeting_id' => $meetingId, 'user_id' => $user], [
                    'type' => $a === 0 ? 'Required' : ($a % 4 === 3 ? 'Optional' : 'Required'),
                    'rsvp_status' => $a % 5 === 4 ? 'Tentative' : 'Accepted',
                    'attendance_status' => $past ? ($a % 4 === 2 ? 'Late' : 'Present') : 'Not Attended',
                    'rsvp_date' => now()->subDays(2),
                ]);
            }

            if ($status === 'Completed') {
                foreach ([
                    ['Progress update', 'Discussion', 'Team shared progress on current tasks; two items carried over.'],
                    ['Release date', 'Decision', 'Release moved to next Wednesday to complete QA.'],
                    ['Follow-ups', 'Action Item', 'Owners assigned for pending items, see action items.'],
                ] as [$topic, $kind, $content]) {
                    $this->put('meeting_minutes', ['meeting_id' => $meetingId, 'topic' => $topic], [
                        'content' => $content, 'type' => $kind, 'recorded_by' => $organizer, 'recorded_at' => $date,
                    ]);
                }

                foreach ([
                    ['Fix the payslip PDF alignment', $this->user('employee@example.com') ?? $manager, 3, 'High', 'In Progress', 50],
                    ['Share updated leave policy with all staff', $hr, -1, 'Medium', 'Completed', 100],
                    ['Prepare Q' . now()->quarter . ' hiring plan', $manager, 10, 'Medium', 'Not Started', 0],
                ] as $k => [$title2, $assignee, $due, $priority, $state, $progress]) {
                    if ($k % 2 !== $m % 2 && $k !== 2) {
                        continue;
                    }
                    $this->put('action_items', ['meeting_id' => $meetingId, 'title' => $title2], [
                        'assigned_to' => $assignee,
                        'description' => $title2,
                        'due_date' => now()->addDays($due)->toDateString(),
                        'priority' => $priority,
                        'status' => $state,
                        'progress_percentage' => $progress,
                        'completed_date' => $state === 'Completed' ? now()->subDays(1)->toDateString() : null,
                    ]);
                }
            }
        }
    }

    // ------------------------------------------------------------------------------------------

    private function summary(): void
    {
        ksort($this->inserted);
        $total = array_sum($this->inserted);

        if ($total === 0) {
            $this->command?->info('Nothing new to add — all demo data was already present.');
        } else {
            $this->command?->info("Inserted {$total} rows:");
            foreach (array_chunk($this->inserted, 6, true) as $chunk) {
                $this->command?->line('  ' . implode('  ', array_map(fn ($t, $n) => "{$t}={$n}", array_keys($chunk), $chunk)));
            }
        }

        $this->command?->info('Logins (password: ' . self::PASSWORD . '): ' . self::COMPANY_EMAIL . ' (company), '
            . 'priya.patel@example.com (HR), rohan.mehta@example.com (manager), employee@example.com (employee).');
    }
}
