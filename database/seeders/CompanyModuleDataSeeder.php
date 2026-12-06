<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Full module demo data for the built-in workspace, for self-hosted (non-SaaS) installs.
 *
 *   php artisan db:seed --class=CompanyModuleDataSeeder
 *
 * It targets the company account created by DefaultCompanySeeder (company@example.com), adds
 * one employee login (employee@example.com) with a linked employee profile, and then runs the
 * project's per-module seeders so every module (organisation, lifecycle, attendance & leave,
 * payroll, recruitment, performance, training, workplace, documents) has rows.
 *
 * Safe to re-run: accounts are matched by email, roles are only assigned when missing, and the
 * module seeders are skipped once the workspace already has employee records (several of them
 * append rows instead of matching existing ones).
 *
 * The super admin sees the same data: it lives in the company workspace, and the super admin
 * dashboard aggregates every company.
 */
class CompanyModuleDataSeeder extends Seeder
{
    private const PASSWORD = 'password';

    private const COMPANY_EMAIL = 'company@example.com';

    /** The single employee this seeder adds. */
    private const EMPLOYEE = [
        'name' => 'Aarav Sharma',
        'email' => 'employee@example.com',
        'designation' => 'Software Engineer',
        'department' => 'Information Technology',
    ];

    /** Every module seeder that fills company-scoped data. */
    private const MODULE_SEEDERS = [
        // Organisation
        BranchSeeder::class,
        DepartmentSeeder::class,
        DesignationSeeder::class,
        DocumentTypeSeeder::class,
        EmployeeSeeder::class,

        // Lifecycle
        AwardTypeSeeder::class,
        AwardSeeder::class,
        PromotionSeeder::class,
        ResignationSeeder::class,
        TerminationSeeder::class,
        WarningSeeder::class,
        TripSeeder::class,
        ComplaintSeeder::class,
        EmployeeTransferSeeder::class,
        HolidaySeeder::class,
        AnnouncementSeeder::class,

        // Performance
        PerformanceIndicatorCategorySeeder::class,
        PerformanceIndicatorSeeder::class,
        GoalTypeSeeder::class,
        EmployeeGoalSeeder::class,
        ReviewCycleSeeder::class,
        EmployeeReviewSeeder::class,

        // Training
        TrainingTypeSeeder::class,
        TrainingProgramSeeder::class,
        TrainingSessionSeeder::class,
        EmployeeTrainingSeeder::class,

        // Recruitment
        JobCategorySeeder::class,
        JobRequisitionSeeder::class,
        JobTypeSeeder::class,
        JobLocationSeeder::class,
        JobPostingSeeder::class,
        CandidateSourceSeeder::class,
        CandidateSeeder::class,
        InterviewTypeSeeder::class,
        InterviewRoundSeeder::class,
        InterviewSeeder::class,
        InterviewFeedbackSeeder::class,
        CandidateAssessmentSeeder::class,
        OfferTemplateSeeder::class,
        OfferSeeder::class,
        OnboardingChecklistSeeder::class,
        ChecklistItemSeeder::class,
        CandidateOnboardingSeeder::class,
        EnterpriseRecruitmentSeeder::class,

        // Contracts & documents
        ContractTypeSeeder::class,
        EmployeeContractSeeder::class,
        ContractRenewalSeeder::class,
        ContractTemplateSeeder::class,
        DocumentCategorySeeder::class,
        HrDocumentSeeder::class,
        DocumentAcknowledgmentSeeder::class,
        DocumentTemplateSeeder::class,

        // Workplace
        MeetingTypeSeeder::class,
        MeetingRoomSeeder::class,
        MeetingSeeder::class,
        MeetingAttendeeSeeder::class,
        MeetingMinuteSeeder::class,
        ActionItemSeeder::class,
        AssetTypeSeeder::class,
        AssetSeeder::class,

        // Attendance & leave
        LeaveTypeSeeder::class,
        LeavePolicySeeder::class,
        LeaveApplicationSeeder::class,
        LeaveBalanceSeeder::class,
        ShiftSeeder::class,
        AttendancePolicySeeder::class,
        AttendanceRecordSeeder::class,
        AttendanceRegularizationSeeder::class,
        TimeEntrySeeder::class,

        // Payroll
        SalaryComponentSeeder::class,
        EmployeeSalarySeeder::class,
        PayrollRunSeeder::class,
    ];

    public function run(): void
    {
        $company = $this->company();

        if (! $company) {
            return;
        }

        $this->roles($company);
        $employee = $this->employee($company);

        $this->command?->info("Workspace: {$company->name} <{$company->email}> — password: " . self::PASSWORD);
        $this->command?->info('Employee login: ' . self::EMPLOYEE['email'] . ' — password: ' . self::PASSWORD);

        $this->seedModules($company, $employee);
        $this->seedContractRenewals($company);
        $this->seedPayroll($company);
        $this->fillMissingModules($company, $employee);
        $this->linkAttendanceSetup($company);
        $this->applyProfileHints($company);

        $this->summary($company);
    }

    /** The built-in workspace created by DefaultCompanySeeder. */
    private function company(): ?User
    {
        $company = User::where('email', self::COMPANY_EMAIL)->first()
            ?? User::where('type', 'company')->orderBy('id')->first();

        if (! $company) {
            $this->command?->error(
                'No company account found. Run `php artisan db:seed` first — DefaultCompanySeeder creates ' . self::COMPANY_EMAIL . '.'
            );

            return null;
        }

        return $company;
    }

    /** Employee / Manager / HR roles for this company, with the project's usual permission sets. */
    private function roles(User $company): void
    {
        foreach (['employee' => 'Employee', 'manager' => 'Manager', 'hr' => 'HR'] as $name => $label) {
            $role = Role::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web', 'created_by' => $company->id],
                ['label' => $label, 'description' => $label . ' role']
            );

            if ($role->permissions()->count() > 0) {
                continue;
            }

            // Copy the permission set another company already uses for this role.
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

    /** The one employee login, with the employee role when that role exists. */
    private function employee(User $company): User
    {
        $employee = User::firstOrCreate(
            ['email' => self::EMPLOYEE['email']],
            [
                'name' => self::EMPLOYEE['name'],
                'password' => Hash::make(self::PASSWORD),
                'type' => 'employee',
                'lang' => 'en',
                'status' => 'active',
                'email_verified_at' => now(),
                'created_by' => $company->id,
            ]
        );

        $role = Role::query()
            ->where('name', 'employee')
            ->where('created_by', $company->id)
            ->first();

        if ($role && ! $employee->roles()->where('id', $role->id)->exists()) {
            $employee->assignRole($role);
        }

        return $employee;
    }

    /**
     * Run the module seeders. They iterate over the company accounts themselves, so the rows land
     * in this workspace. Skipped when the workspace already has employees, because most of these
     * seeders append rather than update.
     */
    private function seedModules(User $company, User $employee): void
    {
        $hasEmployees = DB::table('employees')->where('created_by', $company->id)->exists();

        if ($hasEmployees) {
            $this->command?->warn('Module data already exists for this workspace — module seeders skipped to avoid duplicates.');

            // Still give the new login a profile if it does not have one yet.
            if (! DB::table('employees')->where('user_id', $employee->id)->exists()) {
                $this->callSeeder(EmployeeSeeder::class);
            }

            return;
        }

        foreach (self::MODULE_SEEDERS as $seeder) {
            $this->callSeeder($seeder);
        }
    }

    /** One failing module is reported and does not stop the remaining ones. */
    private function callSeeder(string $seeder): void
    {
        if (! class_exists($seeder)) {
            $this->command?->warn('Missing seeder: ' . class_basename($seeder));

            return;
        }

        try {
            $this->call($seeder);
        } catch (\Throwable $e) {
            $this->command?->warn('Skipped ' . class_basename($seeder) . ': ' . $e->getMessage());
        }
    }

    /**
     * EmployeeContractSeeder leaves permanent contracts without an end date and
     * ContractRenewalSeeder only renews contracts that have one, so with a single employee the
     * Contract Renewals module would stay empty. Date that contract and create its renewal.
     */
    private function seedContractRenewals(User $company): void
    {
        if (! Schema::hasTable('contract_renewals') || ! Schema::hasTable('employee_contracts')) {
            return;
        }

        if (DB::table('contract_renewals')->where('created_by', $company->id)->exists()) {
            return;
        }

        $contract = DB::table('employee_contracts')
            ->where('created_by', $company->id)
            ->whereIn('status', ['Active', 'Expired'])
            ->orderBy('id')
            ->first();

        if (! $contract) {
            return;
        }

        if (! $contract->end_date) {
            DB::table('employee_contracts')->where('id', $contract->id)->update([
                'end_date' => now()->addYear()->toDateString(),
                'updated_at' => now(),
            ]);
        }

        $this->callSeeder(ContractRenewalSeeder::class);
    }

    /**
     * Payroll entries for the seeded salaries plus a completed run, so the Payslips module has
     * data (PayrollRunSeeder leaves runs in draft with no entries).
     */
    private function seedPayroll(User $company): void
    {
        if (! Schema::hasTable('payroll_runs') || ! Schema::hasTable('payroll_entries')) {
            return;
        }

        $run = DB::table('payroll_runs')->where('created_by', $company->id)->orderBy('id')->first();

        if (! $run) {
            return;
        }

        $employeeIds = DB::table('users')->where('created_by', $company->id)->pluck('id');

        $salaries = DB::table('employee_salaries')
            ->where('is_active', true)
            ->whereIn('employee_id', $employeeIds)
            ->get();

        foreach ($salaries as $salary) {
            $exists = DB::table('payroll_entries')
                ->where('payroll_run_id', $run->id)
                ->where('employee_id', $salary->employee_id)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('payroll_entries')->insert([
                'payroll_run_id' => $run->id,
                'employee_id' => $salary->employee_id,
                'basic_salary' => $salary->basic_salary,
                'overtime_amount' => 0,
                'created_by' => $company->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('payroll_runs')->where('id', $run->id)->update(['status' => 'completed', 'updated_at' => now()]);

        $this->callSeeder(PayslipSeeder::class);
    }

    /** Employees created by the seeders get the company's first shift + attendance policy. */
    private function linkAttendanceSetup(User $company): void
    {
        if (! Schema::hasTable('shifts') || ! Schema::hasTable('attendance_policies')) {
            return;
        }

        $shift = DB::table('shifts')->where('created_by', $company->id)->orderBy('id')->first();
        $policy = DB::table('attendance_policies')->where('created_by', $company->id)->orderBy('id')->first();

        $row = array_filter([
            'shift_id' => $shift?->id,
            'attendance_policy_id' => $policy?->id,
        ]);

        if ($row) {
            DB::table('employees')
                ->where('created_by', $company->id)
                ->whereNull('shift_id')
                ->update($row + ['updated_at' => now()]);

            DB::table('employees')
                ->where('created_by', $company->id)
                ->whereNull('attendance_policy_id')
                ->update($row + ['updated_at' => now()]);
        }
    }

    /** Put the new employee in a predictable department and designation. */
    private function applyProfileHints(User $company): void
    {
        if (! Schema::hasTable('employees')) {
            return;
        }

        $userId = DB::table('users')->where('email', self::EMPLOYEE['email'])->value('id');
        $profile = $userId ? DB::table('employees')->where('user_id', $userId)->first() : null;

        if (! $profile) {
            return;
        }

        $branchId = DB::table('branches')->where('created_by', $company->id)->orderBy('id')->value('id')
            ?? DB::table('branches')->insertGetId([
                'name' => 'Head Office',
                'created_by' => $company->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $departmentId = DB::table('departments')
            ->where('name', self::EMPLOYEE['department'])
            ->where('created_by', $company->id)
            ->value('id')
            ?? DB::table('departments')->insertGetId([
                'name' => self::EMPLOYEE['department'],
                'branch_id' => $branchId,
                'created_by' => $company->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $designationId = DB::table('designations')
            ->where('name', self::EMPLOYEE['designation'])
            ->where('created_by', $company->id)
            ->value('id')
            ?? DB::table('designations')->insertGetId([
                'name' => self::EMPLOYEE['designation'],
                'department_id' => $departmentId,
                'created_by' => $company->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('employees')->where('id', $profile->id)->update([
            'designation_id' => $designationId,
            'department_id' => $departmentId,
            'employment_type' => 'Full-time',
            'updated_at' => now(),
        ]);
    }

    /**
     * Top up the modules that the sample seeders leave empty on an existing install.
     *
     * When the workspace already has employees the module seeders are skipped, so leave
     * applications, time entries, employee trainings and announcements would stay empty.
     * Each block fills its own table for this company only, and is skipped as soon as the
     * employee already has rows, so the seeder stays safe to re-run.
     */
    private function fillMissingModules(User $company, User $employee): void
    {
        $this->fillLeaveApplications($company, $employee);
        $this->fillTimeEntries($company, $employee);
        $this->fillEmployeeTrainings($company, $employee);
        $this->fillAnnouncements($company);
    }

    private function fillLeaveApplications(User $company, User $employee): void
    {
        if (! Schema::hasTable('leave_applications')) {
            return;
        }

        if (DB::table('leave_applications')->where('employee_id', $employee->id)->exists()) {
            return;
        }

        $type = DB::table('leave_types')->where('created_by', $company->id)->orderBy('id')->first();
        $policy = DB::table('leave_policies')->where('created_by', $company->id)->orderBy('id')->first();

        if (! $type || ! $policy) {
            return;
        }

        $rows = [
            ['days' => 2, 'reason' => 'Family function at home', 'status' => 'approved', 'offset' => -45],
            ['days' => 1, 'reason' => 'Fever and rest advised by the doctor', 'status' => 'approved', 'offset' => -18],
            ['days' => 1, 'reason' => 'Personal errand', 'status' => 'pending', 'offset' => 9],
        ];

        foreach ($rows as $row) {
            $start = now()->addDays($row['offset'])->startOfDay();

            $record = [
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'leave_policy_id' => $policy->id,
                'start_date' => $start->toDateString(),
                'end_date' => $start->copy()->addDays($row['days'] - 1)->toDateString(),
                'total_days' => $row['days'],
                'reason' => $row['reason'],
                'status' => $row['status'],
                'manager_comments' => $row['status'] === 'approved' ? 'Approved.' : null,
                'approved_by' => $row['status'] === 'approved' ? $company->id : null,
                'approved_at' => $row['status'] === 'approved' ? now() : null,
                'created_by' => $company->id,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('leave_applications', 'day_type')) {
                $record['day_type'] = 'full';
            }

            DB::table('leave_applications')->insert($record);
        }
    }

    private function fillTimeEntries(User $company, User $employee): void
    {
        if (! Schema::hasTable('time_entries')) {
            return;
        }

        if (DB::table('time_entries')->where('employee_id', $employee->id)->exists()) {
            return;
        }

        $patterns = [
            ['hours' => 7.5, 'project' => 'HRMS Portal', 'description' => 'Worked on the employee dashboard widgets and fixed layout issues.'],
            ['hours' => 8.0, 'project' => 'HRMS Portal', 'description' => 'Implemented the attendance report filters and CSV export.'],
            ['hours' => 6.5, 'project' => 'API Integration', 'description' => 'Connected the leave module to the payroll service and tested the flow.'],
            ['hours' => 8.0, 'project' => 'API Integration', 'description' => 'Reviewed API pull requests and improved error handling.'],
            ['hours' => 7.0, 'project' => 'HRMS Portal', 'description' => 'Sprint planning, code review and bug triage with the team.'],
            ['hours' => 7.5, 'project' => 'Documentation', 'description' => 'Updated release notes and the onboarding documentation.'],
        ];

        $date = now()->startOfDay()->subDays(2);

        foreach ($patterns as $pattern) {
            $date = $date->copy()->subDay();

            while ($date->isWeekend()) {
                $date = $date->copy()->subDay();
            }

            DB::table('time_entries')->insert([
                'employee_id' => $employee->id,
                'date' => $date->toDateString(),
                'hours' => $pattern['hours'],
                'description' => $pattern['description'],
                'project' => $pattern['project'],
                'status' => 'approved',
                'manager_comments' => 'Approved.',
                'approved_by' => $company->id,
                'approved_at' => now(),
                'created_by' => $company->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function fillEmployeeTrainings(User $company, User $employee): void
    {
        if (! Schema::hasTable('employee_trainings')) {
            return;
        }

        if (DB::table('employee_trainings')->where('employee_id', $employee->id)->exists()) {
            return;
        }

        $programs = DB::table('training_programs')
            ->where('created_by', $company->id)
            ->orderBy('id')
            ->limit(3)
            ->get();

        if ($programs->isEmpty()) {
            return;
        }

        $states = ['completed', 'in_progress', 'assigned'];

        foreach ($programs->values() as $index => $program) {
            $status = $states[$index] ?? 'assigned';
            $assigned = now()->subDays(30 - ($index * 5));

            DB::table('employee_trainings')->insert([
                'employee_id' => $employee->id,
                'training_program_id' => $program->id,
                'status' => $status,
                'assigned_date' => $assigned->toDateString(),
                'completion_date' => $status === 'completed' ? $assigned->copy()->addDays(10)->toDateString() : null,
                'certification' => $status === 'completed' ? 'Certificate of completion' : null,
                'score' => $status === 'completed' ? 88.5 : null,
                'is_passed' => $status === 'completed' ? true : null,
                'feedback' => $status === 'completed' ? 'Well structured program with practical examples.' : null,
                'notes' => null,
                'assigned_by' => $company->id,
                'created_by' => $company->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function fillAnnouncements(User $company): void
    {
        if (! Schema::hasTable('announcements')) {
            return;
        }

        if (DB::table('announcements')->where('created_by', $company->id)->exists()) {
            return;
        }

        $rows = [
            [
                'title' => 'Welcome to ' . now()->year . ' - HRMS is live',
                'category' => 'Company News',
                'description' => 'The new HRMS portal is now available for all employees.',
                'content' => 'Dear Team, the new HRMS portal is live. You can apply for leave, mark attendance, download payslips and track your goals from a single dashboard. Please complete your profile and report any issues to the HR team.',
                'start_date' => now()->startOfYear()->addDays(20)->toDateString(),
                'end_date' => now()->addMonths(2)->toDateString(),
                'is_featured' => true,
                'is_high_priority' => true,
            ],
            [
                'title' => 'Updated leave policy and holiday calendar',
                'category' => 'Policy Updates',
                'description' => 'The leave policy and the holiday calendar for this year have been updated.',
                'content' => 'The leave policy has been refreshed and the holiday calendar for the year is published. Please review both in the HRMS portal and reach out to HR with any questions.',
                'start_date' => now()->subMonth()->toDateString(),
                'end_date' => now()->addMonths(3)->toDateString(),
                'is_featured' => true,
                'is_high_priority' => false,
            ],
            [
                'title' => 'Quarterly town hall',
                'category' => 'Events',
                'description' => 'Company-wide town hall to share the quarterly results.',
                'content' => 'Join the quarterly town hall where leadership shares company results, upcoming priorities and answers questions from the team.',
                'start_date' => now()->addDays(10)->toDateString(),
                'end_date' => now()->addDays(10)->toDateString(),
                'is_featured' => false,
                'is_high_priority' => false,
            ],
        ];

        foreach ($rows as $row) {
            DB::table('announcements')->insert($row + [
                'attachments' => null,
                'is_company_wide' => true,
                'created_by' => $company->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function summary(User $company): void
    {
        $tables = [
            'users', 'employees', 'branches', 'departments', 'designations', 'attendance_records',
            'leave_types', 'leave_policies', 'leave_applications', 'leave_balances',
            'shifts', 'attendance_policies', 'time_entries', 'salary_components',
            'employee_salaries', 'payroll_runs', 'payroll_entries', 'payslips',
            'job_postings', 'candidates', 'interviews', 'offers',
            'training_programs', 'employee_trainings', 'employee_goals', 'employee_reviews',
            'assets', 'meetings', 'hr_documents', 'announcements', 'holidays',
            'complaints', 'trips', 'warnings', 'awards', 'promotions',
        ];

        $counts = [];
        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                $counts[] = $table . '=' . DB::table($table)->count();
            }
        }

        $this->command?->info('Module data ready: ' . implode(' ', $counts));

        $superAdmins = DB::table('users')->whereIn('type', ['superadmin', 'super admin'])->pluck('email');
        if ($superAdmins->isNotEmpty()) {
            $this->command?->info('Super admin login(s): ' . $superAdmins->implode(', ') . ' — the data above is visible there.');
        } else {
            $this->command?->warn('No super admin account exists yet — this data is visible to the company admin (' . $company->email . ').');
        }
    }
}
