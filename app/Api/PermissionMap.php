<?php

namespace App\Api;

/**
 * SPA module key → the spatie permission names of the old HRMS (`permissions` table,
 * seeded by Database\Seeders\RoleSeeder / DefaultCompanyUserSeeder).
 *
 * Used for the `staff` tier (HR, Manager and any custom company role): every action is
 * checked against the role's real permissions instead of "full company access".
 *   read   – any of view-x / manage-x / manage-any-x / manage-own-x
 *   create – create-x,  update – edit-x,  delete – delete-x
 *   any    – manage-any-x → company-wide rows;  own – manage-own-x → only rows they created / own
 * Default slug = table name with '_' → '-' (leave_applications → leave-applications).
 */
class PermissionMap
{
    /** Modules whose permission slug differs from the table name. */
    private const SLUGS = [
        'wfh' => 'wfh-applications',
        'assetDepreciation' => 'assets',
        'trainingAssessments' => 'employee-trainings',
        'staff' => 'users',
        'payroll' => 'payslips',
        'subscriptionPlans' => 'plans',
        'companies' => 'companies',
        'tenantEvents' => 'companies',
        'tenantBackups' => 'companies',
        'privacyRequests' => 'employees',
        'travel' => 'trips',
        // employee profile sections and job history follow the employee master's permissions
        'employeeFamily' => 'employees',
        'employeeEducation' => 'employees',
        'employeeExperience' => 'employees',
        'employeeCertifications' => 'employees',
        'employeeSkills' => 'employees',
        'emergencyContacts' => 'employees',
        'jobChanges' => 'employees',
        // employee files and letters are part of the employee record; templates reuse document-templates
        'employeeDocuments' => 'employees',
        'letters' => 'employees',
        'letterTemplates' => 'document-templates',
        // onboarding creates employees: it follows the employee master's permissions
        'onboarding' => 'employees',
        'onboardingTasks' => 'employees',
        // lifecycle records belong to the employee master
        'confirmationReviews' => 'employees',
        'separations' => 'employees',
        'separationTasks' => 'employees',
        // attendance setup and requests reuse the existing attendance permissions
        'attendanceDevices' => 'attendance-policies',
        'attendanceLocks' => 'attendance-policies',
        'shiftRosters' => 'shifts',
        'onDuty' => 'attendance-regularizations',
        'compOffs' => 'attendance-regularizations',
        'leaveLedger' => 'leave-balances',
        // payroll masters and inputs reuse the existing salary / payroll permissions
        'salaryStructures' => 'salary-components',
        'statutoryRules' => 'salary-components',
        'salaryRevisions' => 'employee-salaries',
        'taxDeclarations' => 'employee-salaries',
        'payrollEntries' => 'payroll-runs',
        'payrollAdjustments' => 'payroll-runs',
        'employeeLoans' => 'payroll-runs',
        'complianceItems' => 'payroll-runs',
        // travel masters follow the trips permissions
        'expenseCategories' => 'trips',
        'travelPolicies' => 'trips',
        'travelBudgets' => 'trips',
        // performance libraries follow the indicators permissions; reviews, feedback and plans the review permissions
        'goalLibrary' => 'performance-indicators',
        'competencies' => 'performance-indicators',
        'feedbackRequests' => 'employee-reviews',
        'continuousFeedback' => 'employee-reviews',
        'oneOnOnes' => 'employee-reviews',
        'pipPlans' => 'employee-reviews',
        'successionPlans' => 'employee-reviews',
        'developmentPlans' => 'employee-goals',
        // asset requests, damage reports and history follow the assets permissions
        'assetRequests' => 'assets',
        'assetDamages' => 'assets',
        'assetTransfers' => 'assets',
        'assetVerifications' => 'assets',
    ];

    /** Fully custom permission sets. */
    private static function custom(string $key): ?array
    {
        $recruitment = [
            'read' => ['recruitment.view', 'access-recruitment-module'],
            'create' => ['recruitment.create'], 'update' => ['recruitment.edit'], 'delete' => ['recruitment.delete'],
            'any' => null, 'own' => null,
        ];

        return match ($key) {
            'applications', 'pipelines', 'campusDrives', 'colleges', 'vendors' => $recruitment,
            'expenses', 'expenseClaims' => ['read' => ['view-trips', 'manage-trip-expenses', 'manage-any-trips', 'manage-own-trips'],
                'create' => ['manage-trip-expenses'], 'update' => ['manage-trip-expenses'], 'delete' => ['manage-trip-expenses'],
                'any' => 'manage-any-trips', 'own' => 'manage-own-trips'],
            'assetMaintenance' => ['read' => ['manage-asset-maintenance', 'view-assets'],
                'create' => ['manage-asset-maintenance'], 'update' => ['manage-asset-maintenance'], 'delete' => ['manage-asset-maintenance'],
                'any' => 'manage-any-assets', 'own' => 'manage-own-assets'],
            'webhooks' => ['read' => ['manage-webhook-settings'], 'create' => ['manage-webhook-settings'],
                'update' => ['manage-webhook-settings'], 'delete' => ['manage-webhook-settings'], 'any' => null, 'own' => null],
            'invoices' => ['read' => ['manage-plans', 'view-plans', 'manage-plan-orders'], 'create' => [], 'update' => [], 'delete' => [], 'any' => null, 'own' => null],
            'enquiries' => ['read' => ['view-landing-page', 'manage-landing-page'], 'create' => [], 'update' => [], 'delete' => ['edit-landing-page'], 'any' => null, 'own' => null],
            'subscribers' => ['read' => ['view-landing-page', 'manage-landing-page'], 'create' => [], 'update' => [], 'delete' => ['edit-landing-page'], 'any' => null, 'own' => null],
            'customPages' => ['read' => ['view-landing-page', 'manage-landing-page'], 'create' => ['edit-landing-page'],
                'update' => ['edit-landing-page'], 'delete' => ['edit-landing-page'], 'any' => null, 'own' => null],
            'referral' => ['read' => ['manage-referral', 'manage-users-referral'], 'create' => [], 'update' => [], 'delete' => [], 'any' => null, 'own' => null],
            'payoutRequests' => ['read' => ['manage-payout-referral', 'manage-referral'], 'create' => ['manage-payout-referral'],
                'update' => [], 'delete' => [], 'any' => null, 'own' => null],
            'planRequests' => ['read' => ['view-plan-requests', 'manage-plan-requests'], 'create' => ['create-plan-requests', 'request-plans'],
                'update' => ['edit-plan-requests'], 'delete' => ['delete-plan-requests'], 'any' => null, 'own' => null],
            // the old app has no edit/delete-payslips: editing = sending; deleting is owner-only
            'payroll' => ['read' => ['view-payslips', 'manage-payslips', 'manage-any-payslips', 'manage-own-payslips', 'download-payslips'],
                'create' => ['create-payslips'], 'update' => ['send-payslips'], 'delete' => [],
                'any' => 'manage-any-payslips', 'own' => 'manage-own-payslips'],
            'emailTemplates' => ['read' => [], 'create' => [], 'update' => [], 'delete' => [], 'any' => null, 'own' => null],
            default => null,
        };
    }

    /** @return array{read:string[],create:string[],update:string[],delete:string[],any:?string,own:?string} */
    public static function for(string $key, string $table): array
    {
        if ($custom = self::custom($key)) {
            return $custom;
        }
        $slug = self::SLUGS[$key] ?? str_replace('_', '-', $table);

        return [
            'read' => ["view-{$slug}", "manage-{$slug}", "manage-any-{$slug}", "manage-own-{$slug}"],
            'create' => ["create-{$slug}"],
            'update' => ["edit-{$slug}"],
            'delete' => ["delete-{$slug}"],
            'any' => "manage-any-{$slug}",
            'own' => "manage-own-{$slug}",
        ];
    }

    /** Clock in / clock out (dashboard card) for the employee tier. */
    public const CLOCK = 'clock-in-out';

    /** Extra permission names that unlock the SPA's bespoke pages for the staff tier. */
    public const PAGES = [
        'roles' => ['manage-roles', 'view-roles'],
        'plans' => ['view-plans', 'manage-plans'],
        'settings' => ['manage-settings', 'manage-system-settings', 'manage-brand-settings', 'manage-currency-settings', 'manage-email-settings'],
        'mediaLibrary' => ['manage-media', 'view-media', 'manage-any-media', 'manage-own-media'],
        'calendar' => ['manage-calendar', 'view-calendar'],
        'integrations' => ['manage-integrations', 'view-integrations'],
        'formFields' => ['manage-form-fields'],
        'auditLogs' => ['view-audit-logs'],
        'security' => ['manage-security-settings'],
        'supportAccess' => ['manage-security-settings'],
        'orgChart' => ['view-employees', 'manage-employees', 'manage-any-employees', 'manage-own-employees'],
        'analytics' => ['view-employees', 'manage-employees', 'manage-any-employees'],
        // Reports & BI: each board checks its own module (Bi::BOARDS); the page needs one of these
        // Data migration & implementation plan: create rights per dataset are checked again by each module
        'privacy' => ['manage-employees', 'edit-employees', 'manage-any-employees'],
        'migration' => ['manage-employees', 'create-employees', 'manage-any-employees'],
        'reports' => ['view-employees', 'manage-employees', 'manage-any-employees', 'manage-payroll', 'view-payroll', 'manage-attendance', 'view-attendance', 'manage-job-postings'],
    ];

    /** Settings group → permission that unlocks it (old SettingsController). */
    public const SETTINGS = [
        'system' => 'manage-system-settings',
        'brand' => 'manage-brand-settings',
        'currency' => 'manage-currency-settings',
        'email' => 'manage-email-settings',
    ];
}
