<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * One-command testing data for every company module, with Indian names and emails.
 *
 *   php artisan db:seed --class=IndianDemoSeeder
 *
 * It creates (or reuses) one demo company with an Indian team — owner, HR, two managers and a
 * dozen employees — and then runs the project's existing per-module seeders, which fill the
 * remaining modules (organisation, lifecycle, attendance & leave, payroll, recruitment,
 * performance, training, workplace, documents) for that company.
 *
 * The accounts and roles are safe to re-run (matched by email, roles assigned only when missing).
 * The module seeders are only run while the company has no employees yet, because several of them
 * append rows instead of matching existing ones.
 */
class IndianDemoSeeder extends Seeder
{
    private const PASSWORD = 'password';

    private const COMPANY_NAME = 'Sanskriti Technologies';

    /** name, email, type, designation, department */
    private array $team = [
        ['Arjun Mehta', 'arjun.mehta@example.com', 'company', 'Founder & CEO', 'Management'],
        ['Priya Nair', 'priya.nair@example.com', 'hr', 'HR Manager', 'Human Resources'],
        ['Rahul Verma', 'rahul.verma@example.com', 'manager', 'Engineering Manager', 'Engineering'],
        ['Vikram Rao', 'vikram.rao@example.com', 'manager', 'Operations Manager', 'Operations'],
        ['Aarav Sharma', 'aarav.sharma@example.com', 'employee', 'Software Engineer', 'Engineering'],
        ['Ananya Iyer', 'ananya.iyer@example.com', 'employee', 'Product Designer', 'Engineering'],
        ['Rohan Gupta', 'rohan.gupta@example.com', 'employee', 'Backend Developer', 'Engineering'],
        ['Sneha Reddy', 'sneha.reddy@example.com', 'employee', 'QA Engineer', 'Engineering'],
        ['Karan Patel', 'karan.patel@example.com', 'employee', 'Sales Executive', 'Sales'],
        ['Divya Menon', 'divya.menon@example.com', 'employee', 'Marketing Specialist', 'Marketing'],
        ['Aditya Kulkarni', 'aditya.kulkarni@example.com', 'employee', 'Accounts Executive', 'Finance'],
        ['Ishita Bose', 'ishita.bose@example.com', 'employee', 'HR Executive', 'Human Resources'],
        ['Vivek Joshi', 'vivek.joshi@example.com', 'employee', 'Support Engineer', 'Operations'],
        ['Meera Pillai', 'meera.pillai@example.com', 'employee', 'Business Analyst', 'Operations'],
        ['Siddharth Chawla', 'siddharth.chawla@example.com', 'employee', 'DevOps Engineer', 'Engineering'],
        ['Kavya Raman', 'kavya.raman@example.com', 'employee', 'Content Strategist', 'Marketing'],
    ];

    public function run(): void
    {
        $company = $this->company();
        $this->roles($company);
        $this->staff($company);

        $this->command?->info("Demo workspace: {$company->name} ({$company->email}) — password: " . self::PASSWORD);

        if (DB::table('employees')->where('created_by', $company->id)->exists()) {
            $this->command?->warn('Module data already exists for this workspace — module seeders skipped (accounts/roles were checked).');
        } else {
            $this->seedModules();
        }

        $this->seedPayroll($company);
        $this->linkAttendanceSetup($company);

        $this->summary();
    }

    /** The demo company account (Indian owner), reusing an existing one. */
    private function company(): User
    {
        $owner = $this->team[0];

        $company = User::firstOrCreate(
            ['email' => $owner[1]],
            [
                'name' => self::COMPANY_NAME,
                'password' => Hash::make(self::PASSWORD),
                'type' => 'company',
                'lang' => 'en',
                'status' => 'active',
                'email_verified_at' => now(),
                'created_by' => DB::table('users')->where('type', 'superadmin')->value('id') ?? 0,
            ]
        );

        $this->assignRole($company, 'company');

        return $company;
    }

    /** Employee / Manager / HR roles for this company, reusing another company's permissions. */
    private function roles(User $company): void
    {
        foreach (['employee' => 'Employee', 'manager' => 'Manager', 'hr' => 'HR'] as $name => $label) {
            $role = Role::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web', 'created_by' => $company->id],
                ['label' => $label, 'description' => $label . ' role']
            );

            if ($role->permissions()->count() === 0) {
                // copy the permission set an existing company already uses for this role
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
    }

    /** The Indian team: owner, HR, managers and employees, all with company-scoped roles. */
    private function staff(User $company): void
    {
        foreach ($this->team as [$name, $email, $type, $designation, $department]) {
            $user = User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => Hash::make(self::PASSWORD),
                    'type' => $type,
                    'lang' => 'en',
                    'status' => 'active',
                    'email_verified_at' => now(),
                    'created_by' => $type === 'company' ? 0 : $company->id,
                ]
            );

            if ($type !== 'company') {
                $this->assignRole($user, $type);
            }

            // employee profiles are created later by EmployeeSeeder; these hints name the
            // department/designation each person should end up in
            $this->profileHints[$user->id] = [$designation, $department];
        }
    }

    /** @var array<int, array{0:string,1:string}> user id → [designation, department name] */
    private array $profileHints = [];

    private function assignRole(User $user, string $role): void
    {
        $row = Role::query()
            ->where('name', $role)
            ->where(function ($q) use ($user) {
                $q->whereNull('created_by')
                    ->orWhere('created_by', $user->created_by)
                    ->orWhere('created_by', $user->id);
            })
            ->orderBy('id')
            ->first()
            ?? Role::firstOrCreate(['name' => $role, 'guard_name' => 'web'], ['label' => ucfirst($role)]);

        if (! $user->hasRole($row->name)) {
            $user->assignRole($row);
        }
    }

    /**
     * Run the project's module seeders (they all iterate over companies and fill this one too).
     * A failure in one module is reported and does not stop the rest.
     */
    private function seedModules(): void
    {
        $seeders = [
            // Organisation
            BranchSeeder::class, DepartmentSeeder::class, DesignationSeeder::class,
            DocumentTypeSeeder::class, EmployeeSeeder::class,
            // Lifecycle
            AwardTypeSeeder::class, AwardSeeder::class, PromotionSeeder::class, ResignationSeeder::class,
            TerminationSeeder::class, WarningSeeder::class, TripSeeder::class, ComplaintSeeder::class,
            EmployeeTransferSeeder::class, HolidaySeeder::class, AnnouncementSeeder::class,
            // Performance
            PerformanceIndicatorCategorySeeder::class, PerformanceIndicatorSeeder::class,
            GoalTypeSeeder::class, EmployeeGoalSeeder::class, ReviewCycleSeeder::class, EmployeeReviewSeeder::class,
            // Training
            TrainingTypeSeeder::class, TrainingProgramSeeder::class, TrainingSessionSeeder::class,
            EmployeeTrainingSeeder::class,
            // Recruitment
            JobCategorySeeder::class, JobRequisitionSeeder::class, JobTypeSeeder::class, JobLocationSeeder::class,
            JobPostingSeeder::class, CandidateSourceSeeder::class, CandidateSeeder::class,
            InterviewTypeSeeder::class, InterviewRoundSeeder::class, InterviewSeeder::class,
            InterviewFeedbackSeeder::class, CandidateAssessmentSeeder::class, OfferTemplateSeeder::class,
            OfferSeeder::class, OnboardingChecklistSeeder::class, ChecklistItemSeeder::class,
            CandidateOnboardingSeeder::class, EnterpriseRecruitmentSeeder::class,
            // Contracts & documents
            ContractTypeSeeder::class, EmployeeContractSeeder::class, ContractRenewalSeeder::class,
            ContractTemplateSeeder::class, DocumentCategorySeeder::class, HrDocumentSeeder::class,
            DocumentAcknowledgmentSeeder::class, DocumentTemplateSeeder::class,
            // Workplace
            MeetingTypeSeeder::class, MeetingRoomSeeder::class, MeetingSeeder::class,
            MeetingAttendeeSeeder::class, MeetingMinuteSeeder::class, ActionItemSeeder::class,
            AssetTypeSeeder::class, AssetSeeder::class,
            // Attendance & leave
            LeaveTypeSeeder::class, LeavePolicySeeder::class, LeaveApplicationSeeder::class,
            LeaveBalanceSeeder::class, ShiftSeeder::class, AttendancePolicySeeder::class,
            AttendanceRecordSeeder::class, AttendanceRegularizationSeeder::class, TimeEntrySeeder::class,
            // Payroll
            SalaryComponentSeeder::class, EmployeeSalarySeeder::class, PayrollRunSeeder::class,
            PayslipSeeder::class,
        ];

        foreach ($seeders as $seeder) {
            try {
                $this->call($seeder);
            } catch (\Throwable $e) {
                $this->command?->warn('Skipped ' . class_basename($seeder) . ': ' . $e->getMessage());
            }
        }

        $this->applyProfileHints();
    }

    /** Designation/department from the team list, for accounts that got an employee profile. */
    private function applyProfileHints(): void
    {
        foreach ($this->profileHints as $userId => [$designation, $department]) {
            if (! Schema::hasTable('employees')) {
                continue;
            }
            $profile = DB::table('employees')->where('user_id', $userId)->first();
            if (! $profile) {
                continue;
            }
            $creator = $profile->created_by;

            $branchId = DB::table('branches')->where('created_by', $creator)->orderBy('id')->value('id')
                ?? DB::table('branches')->insertGetId([
                    'name' => 'Head Office', 'created_by' => $creator,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

            $departmentId = DB::table('departments')->where('name', $department)->where('created_by', $creator)->value('id')
                ?? DB::table('departments')->insertGetId([
                    'name' => $department, 'branch_id' => $branchId, 'created_by' => $creator,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

            $designationId = DB::table('designations')->where('name', $designation)->where('created_by', $creator)->value('id')
                ?? DB::table('designations')->insertGetId([
                    'name' => $designation, 'department_id' => $departmentId, 'created_by' => $creator,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

            DB::table('employees')->where('id', $profile->id)->update([
                'designation_id' => $designationId,
                'department_id' => $departmentId,
                'employment_type' => 'Full time',
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Payroll entries for the team's salaries + a completed run, so the Payslips module has data
     * (PayrollRunSeeder leaves runs in draft with no entries).
     */
    private function seedPayroll(User $company): void
    {
        $run = DB::table('payroll_runs')->where('created_by', $company->id)->orderBy('id')->first();
        if (! $run) {
            return;
        }

        $salaries = DB::table('employee_salaries')->where('is_active', true)
            ->whereIn('employee_id', DB::table('users')->where('created_by', $company->id)->pluck('id'))
            ->get();

        foreach ($salaries as $salary) {
            $exists = DB::table('payroll_entries')
                ->where('payroll_run_id', $run->id)->where('employee_id', $salary->employee_id)->exists();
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

        $this->call(PayslipSeeder::class);
    }

    /** Employees created by the seeders get the company's first shift + attendance policy. */
    private function linkAttendanceSetup(User $company): void
    {
        $shift = DB::table('shifts')->where('created_by', $company->id)->orderBy('id')->first();
        $policy = DB::table('attendance_policies')->where('created_by', $company->id)->orderBy('id')->first();

        $row = array_filter([
            'shift_id' => $shift?->id,
            'attendance_policy_id' => $policy?->id,
        ]);
        if ($row) {
            DB::table('employees')->where('created_by', $company->id)->whereNull('shift_id')->update($row + ['updated_at' => now()]);
        }
    }

    private function summary(): void
    {
        $tables = [
            'employees', 'departments', 'designations', 'branches', 'attendance_records',
            'leave_applications', 'leave_balances', 'payroll_runs', 'payslips', 'job_postings',
            'candidates', 'interviews', 'offers', 'training_programs', 'employee_trainings',
            'employee_goals', 'employee_reviews', 'assets', 'meetings', 'hr_documents',
            'announcements', 'holidays', 'complaints', 'trips',
        ];

        $counts = [];
        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                $counts[] = $table . '=' . DB::table($table)->count();
            }
        }

        $this->command?->info('Testing data ready: ' . implode(' ', $counts));
    }
}
