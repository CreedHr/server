<?php

namespace App\Api;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Plan / subscription rules shared by the companies module, plan requests/orders,
 * the plans page and the plan-access middleware (QA Module 1, Session 7).
 */
class Billing
{
    /** Module groups a plan can include (plans.modules JSON; null = everything). Keys = PermissionMap/SPA groups. */
    public const MODULE_GROUPS = [
        'core' => 'People & organization',
        'attendance' => 'Attendance & leave',
        'payroll' => 'Payroll',
        'recruitment' => 'Recruitment',
        'performance' => 'Performance',
        'training' => 'Training',
        'workplace' => 'Meetings & workplace',
        'assets' => 'Assets & documents',
        'travel' => 'Travel & expenses',
    ];

    /** SPA module key → group. Modules not listed are always included (core / account). */
    public const MODULE_GROUP_OF = [
        'attendance' => 'attendance', 'attendancePolicies' => 'attendance', 'shifts' => 'attendance', 'regularization' => 'attendance',
        'timeEntries' => 'attendance', 'leave' => 'attendance', 'leaveTypes' => 'attendance', 'leavePolicies' => 'attendance',
        'leaveBalances' => 'attendance', 'wfh' => 'attendance', 'holidays' => 'attendance',
        'attendanceDevices' => 'attendance', 'shiftRosters' => 'attendance', 'attendanceLocks' => 'attendance', 'onDuty' => 'attendance',
        'compOffs' => 'attendance', 'leaveLedger' => 'attendance', 'attendanceRegularizations' => 'attendance',
        'salaryComponents' => 'payroll', 'employeeSalaries' => 'payroll', 'payrollRuns' => 'payroll', 'payslips' => 'payroll', 'payroll' => 'payroll',
        'salaryStructures' => 'payroll', 'salaryRevisions' => 'payroll', 'payrollEntries' => 'payroll', 'payrollAdjustments' => 'payroll',
        'employeeLoans' => 'payroll', 'taxDeclarations' => 'payroll', 'statutoryRules' => 'payroll', 'complianceItems' => 'payroll',
        'recruitment' => 'recruitment', 'jobRequisitions' => 'recruitment', 'jobPostings' => 'recruitment', 'applications' => 'recruitment',
        'campusDrives' => 'recruitment', 'interviewRounds' => 'recruitment', 'interviews' => 'recruitment', 'assessments' => 'recruitment',
        'offerTemplates' => 'recruitment', 'offers' => 'recruitment', 'checklistItems' => 'recruitment', 'candidateOnboarding' => 'recruitment',
        'onboardingChecklists' => 'recruitment', 'jobCategories' => 'recruitment', 'jobTypes' => 'recruitment', 'jobLocations' => 'recruitment',
        'candidateSources' => 'recruitment', 'interviewTypes' => 'recruitment', 'pipelines' => 'recruitment', 'colleges' => 'recruitment', 'vendors' => 'recruitment',
        'indicators' => 'performance', 'indicatorCategories' => 'performance', 'employeeGoals' => 'performance', 'goalTypes' => 'performance',
        'reviewCycles' => 'performance', 'performance' => 'performance', 'goalLibrary' => 'performance', 'competencies' => 'performance',
        'feedbackRequests' => 'performance', 'continuousFeedback' => 'performance', 'oneOnOnes' => 'performance', 'pipPlans' => 'performance',
        'developmentPlans' => 'performance', 'successionPlans' => 'performance',
        'trainingTypes' => 'training', 'trainingPrograms' => 'training', 'trainingSessions' => 'training', 'employeeTrainings' => 'training', 'trainingAssessments' => 'training',
        'meetings' => 'workplace', 'meetingTypes' => 'workplace', 'meetingRooms' => 'workplace', 'meetingAttendees' => 'workplace',
        'meetingMinutes' => 'workplace', 'actionItems' => 'workplace',
        'assets' => 'assets', 'assetTypes' => 'assets', 'assetMaintenance' => 'assets', 'assetDepreciation' => 'assets',
        'assetRequests' => 'assets', 'assetDamages' => 'assets', 'assetTransfers' => 'assets', 'assetVerifications' => 'assets',
        'documents' => 'assets', 'documentCategories' => 'assets', 'documentTemplates' => 'assets',
        'travel' => 'travel', 'expenseClaims' => 'travel', 'expenses' => 'travel', 'travelPolicies' => 'travel',
        'expenseCategories' => 'travel', 'travelBudgets' => 'travel',
    ];

    public static function isFree(object $plan): bool
    {
        return (float) $plan->price <= 0 && (float) ($plan->yearly_price ?? 0) <= 0;
    }

    /** M1-B5: free plans never expire. */
    public static function expiryFor(object $plan, bool $yearly): ?Carbon
    {
        if (self::isFree($plan)) {
            return null;
        }

        if ($plan->duration === 'quarterly') {
            return now()->addMonthsNoOverflow(3);
        }

        return $yearly || $plan->duration === 'yearly' ? now()->addYear() : now()->addMonth();
    }

    /** Assign a plan after an admin upgrade / approved request / approved order. M1-B7: ends any trial. */
    public static function assign(int $companyId, object $plan, bool $yearly): void
    {
        DB::table('users')->where('id', $companyId)->update([
            'plan_id' => $plan->id, 'plan_is_active' => 1, 'plan_expire_date' => self::expiryFor($plan, $yearly),
            'is_trial' => 'off', 'trial_expire_date' => null, 'updated_at' => now(),
        ]);
    }

    /** M1-B9: one definition of a billable seat = login users of the company other than employees and itself. */
    public static function seatCount(int $companyId): int
    {
        return DB::table('users')->where('created_by', $companyId)->whereNotIn('type', ['employee', 'company', 'superadmin'])->count();
    }

    public const SEAT_SQL = "(select count(*) from users x where x.created_by = t.id and x.type not in ('employee', 'company', 'superadmin'))";

    /** M1-B2: true when the company's paid plan (or its trial) has run out. */
    public static function expired(?object $company): bool
    {
        if (! $company || ! isSaas()) {
            return false;
        }
        $onTrial = in_array($company->is_trial, ['on', '1', 1, true], true);
        if ($onTrial && $company->trial_expire_date) {
            return Carbon::parse($company->trial_expire_date)->endOfDay()->isPast();
        }

        return self::planExpired($company);
    }

    private static function planExpired(object $company): bool
    {
        return $company->plan_expire_date !== null && Carbon::parse($company->plan_expire_date)->endOfDay()->isPast();
    }

    /** M1-B3: whether the company's plan includes this module key. */
    public static function planAllows(?int $companyId, string $moduleKey): bool
    {
        // Phase 2: the company's own Settings → Features switches (whole groups or single modules)
        if ($companyId !== null && Features::switchedOff($companyId, $moduleKey)) {
            return false;
        }
        $group = self::MODULE_GROUP_OF[$moduleKey] ?? null;
        if ($group === null || $companyId === null || ! isSaas()) {
            return true;
        }
        $modules = self::planModules($companyId);

        return $modules === null || in_array($group, $modules, true);
    }

    private static array $planModulesCache = [];

    /** Forget cached plan modules (after switches change in the same request). */
    public static function flush(): void
    {
        self::$planModulesCache = [];
    }

    public static function planModules(int $companyId): ?array
    {
        if (! array_key_exists($companyId, self::$planModulesCache)) {
            $raw = DB::table('users as c')->join('plans as p', 'p.id', '=', 'c.plan_id')->where('c.id', $companyId)->value('p.modules');
            $list = $raw ? json_decode($raw, true) : null;
            $list = is_array($list) ? $list : null;
            // per-company switches on top of the plan (super admin → Companies → Features)
            if (Tenants::ready()) {
                $list = Tenants::applyOverrides($list, DB::table('users')->where('id', $companyId)->first(['id', 'feature_overrides']));
            }
            self::$planModulesCache[$companyId] = $list;
        }

        return self::$planModulesCache[$companyId];
    }
}
