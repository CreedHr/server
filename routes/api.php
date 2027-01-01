<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AttachmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BillingController;
use App\Http\Controllers\Api\V1\CareersController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\IntegrationController;
use App\Http\Controllers\Api\V1\PublicController;
use App\Http\Controllers\Api\V1\ModuleController;
use App\Http\Controllers\Api\V1\PlatformController;
use App\Http\Controllers\Api\V1\PlatformLanguagesController;
use App\Http\Controllers\Api\V1\PlatformPaymentsController;
use App\Http\Controllers\Api\V1\PlatformPermissionsController;
use App\Http\Controllers\Api\V1\UserAdminController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use Illuminate\Support\Facades\Route;

/*
| JSON API for the standalone React SPA (../client). Mounted under /api (bootstrap/app.php),
| so every URL below is /api/v1/... Auth = Sanctum bearer token from POST /api/v1/auth/login.
*/

Route::prefix('v1')->group(function () {
    Route::get('/', fn () => response()->json([
        'name' => config('app.name'),
        'version' => 'v1',
        'time' => now()->toIso8601String(),
    ]));

    // uptime monitors / load balancers: dependency checks, no data
    Route::get('health', [\App\Http\Controllers\Api\V1\PrivacyController::class, 'health'])->middleware('throttle:public');

    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
    // Phase 2 (row 140): passwordless sign-in with a one-time code sent to the registered mobile
    Route::post('auth/otp/send', [AuthController::class, 'otpSend'])->middleware('throttle:auth-otp');
    Route::post('auth/otp/verify', [AuthController::class, 'otpVerify'])->middleware('throttle:auth-otp');
    Route::get('public/branding', [\App\Http\Controllers\Api\V1\PlatformController::class, 'publicBranding']);
    Route::get('public/media/{file}', [\App\Http\Controllers\MediaController::class, 'publicFile'])->where('file', '[A-Za-z0-9._-]+');
    Route::get('public/brand-assets/{owner}/{file}', [\App\Http\Controllers\Api\V1\PlatformController::class, 'brandAsset'])->whereNumber('owner')->where('file', '[A-Za-z0-9._-]+');
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:auth-register');
    Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-password');
    Route::post('auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-password');
    Route::get('auth/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
        ->middleware(['signed', 'throttle:auth-password'])->name('api.verify-email');

    // ---------------------------------------------------------------- public site
    // Everything the marketing site / careers portal needs without a login. No plan gate.
    Route::prefix('public')->middleware('throttle:public')->group(function () {
        Route::get('site', [PublicController::class, 'site']);
        Route::get('pages/{slug}', [PublicController::class, 'page']);
        Route::post('contact', [PublicController::class, 'contact'])->middleware('throttle:public-form');
        Route::post('subscribe', [PublicController::class, 'subscribe'])->middleware('throttle:public-form');
        // Power BI / Excel "From Web" data feed, authenticated by the company's feed key
        Route::get('bi-feed/{dataset}', [\App\Http\Controllers\Api\V1\BiController::class, 'publicFeed'])->where('dataset', '[a-z]+');
        Route::get('translations/{locale}', [PublicController::class, 'translations']);
        Route::get('initial-locale', [PublicController::class, 'initialLocale']);
        // biometric devices push punches (device token in X-Device-Token)
        Route::post('attendance/punch', [\App\Http\Controllers\Api\V1\AttendanceController::class, 'punch'])->middleware('throttle:onboarding-portal');
        // candidate pre-boarding portal (the personal link is the credential)
        Route::get('onboarding/{token}', [\App\Http\Controllers\Api\V1\OnboardingPortalController::class, 'show']);
        Route::get('onboarding/{token}/offer-letter', [\App\Http\Controllers\Api\V1\OnboardingPortalController::class, 'portalOfferLetter'])->middleware('throttle:onboarding-portal');
        Route::post('onboarding/{token}/offer', [\App\Http\Controllers\Api\V1\OnboardingPortalController::class, 'offer'])->middleware('throttle:onboarding-portal');
        Route::post('onboarding/{token}/form', [\App\Http\Controllers\Api\V1\OnboardingPortalController::class, 'form'])->middleware('throttle:onboarding-portal');
        Route::post('onboarding/{token}/tasks/{task}/upload', [\App\Http\Controllers\Api\V1\OnboardingPortalController::class, 'upload'])->whereNumber('task')->middleware('throttle:onboarding-portal');
        Route::post('onboarding/{token}/tasks/{task}/acknowledge', [\App\Http\Controllers\Api\V1\OnboardingPortalController::class, 'acknowledge'])->whereNumber('task')->middleware('throttle:onboarding-portal');
        Route::post('onboarding/{token}/submit', [\App\Http\Controllers\Api\V1\OnboardingPortalController::class, 'submit'])->middleware('throttle:onboarding-portal');
        Route::post('cookie-consent', [PublicController::class, 'cookieConsent'])->middleware('throttle:public-form');

        // careers portal (formerly Modules/Recruitment/Routes/careers.php)
        Route::get('careers', [CareersController::class, 'index']);
        Route::get('careers/track', [CareersController::class, 'track'])->name('api.careers.track');
        Route::get('careers/{slug}', [CareersController::class, 'show']);
        Route::post('careers/{jobPosting}/apply', [CareersController::class, 'apply'])
            ->whereNumber('jobPosting')->middleware('throttle:public-form');

        // public campus drive application form
        Route::get('campus/{token}', [CareersController::class, 'campus']);
        Route::post('campus/{token}/apply', [CareersController::class, 'campusApply'])->middleware('throttle:public-form');
    });

    // session routes stay reachable so the app can show "plan expired" and let users sign out
    Route::middleware(['auth:sanctum', 'api.key', 'throttle:tenant-api'])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::put('auth/active-role', [AuthController::class, 'setActiveRole']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::patch('auth/password', [AuthController::class, 'password']);
        Route::post('auth/confirm-password', [AuthController::class, 'confirmPassword']);
        Route::delete('profile', [AccountController::class, 'deleteProfile']);
        Route::post('auth/email/verification-notification', [AuthController::class, 'sendVerification'])->middleware('throttle:auth-password');
        Route::post('auth/impersonate/{user}', [AuthController::class, 'impersonate'])->whereNumber('user');

        // buying a plan must work even when the current plan already expired
        Route::get('billing/gateways', [BillingController::class, 'gateways']);
        Route::get('billing/orders', [BillingController::class, 'orders']);
        Route::post('billing/checkout', [BillingController::class, 'checkout'])->middleware('throttle:billing');
        Route::post('billing/stripe/confirm', [BillingController::class, 'stripeConfirm'])->middleware('throttle:billing');
        Route::post('billing/razorpay/confirm', [BillingController::class, 'razorpayConfirm'])->middleware('throttle:billing');
        Route::post('billing/cashfree/confirm', [BillingController::class, 'cashfreeConfirm'])->middleware('throttle:billing');
        Route::post('billing/quote', [BillingController::class, 'quote']);
        Route::post('billing/contact-sales', [BillingController::class, 'contactSales'])->middleware('throttle:billing');
        Route::get('billing/invoices', [BillingController::class, 'invoices']);
        Route::get('billing/invoices/{id}/pdf', [BillingController::class, 'invoicePdf'])->whereNumber('id');
        Route::get('billing/usage', [BillingController::class, 'usage']);
        Route::get('billing/profile', [BillingController::class, 'profile']);
        Route::put('billing/profile', [BillingController::class, 'saveProfile']);

        Route::get('public/cookie-consent/download', [PublicController::class, 'cookieDownload']);

        // privacy (DPDP): notice, my choices and my data stay reachable on an expired plan
        Route::get('privacy/me', [\App\Http\Controllers\Api\V1\PrivacyController::class, 'me']);
        Route::post('privacy/accept', [\App\Http\Controllers\Api\V1\PrivacyController::class, 'accept']);
        Route::get('privacy/my-data', [\App\Http\Controllers\Api\V1\PrivacyController::class, 'myData'])->middleware('throttle:billing');

        // tenant lifecycle: data export and account closure stay open on an expired, archived or closing account
        Route::get('account/data', [\App\Http\Controllers\Api\V1\TenantController::class, 'show']);
        Route::post('account/export', [\App\Http\Controllers\Api\V1\TenantController::class, 'export'])->middleware('throttle:billing');
        Route::get('account/exports/{id}/download', [\App\Http\Controllers\Api\V1\TenantController::class, 'download'])->whereNumber('id');
        Route::post('account/close', [\App\Http\Controllers\Api\V1\TenantController::class, 'close'])->middleware('throttle:billing');
        Route::post('account/close/cancel', [\App\Http\Controllers\Api\V1\TenantController::class, 'cancelClose']);
        Route::get('account/api-keys', [\App\Http\Controllers\Api\V1\TenantController::class, 'apiKeys']);
        Route::post('account/api-keys', [\App\Http\Controllers\Api\V1\TenantController::class, 'createApiKey'])->middleware('throttle:billing');
        Route::delete('account/api-keys/{id}', [\App\Http\Controllers\Api\V1\TenantController::class, 'revokeApiKey'])->whereNumber('id');
        Route::put('account/retention', [\App\Http\Controllers\Api\V1\TenantController::class, 'saveRetention']);
    });

    Route::middleware(['auth:sanctum', 'api.key', 'throttle:tenant-api', 'plan.access'])->group(function () {

        Route::get('dashboard', [WorkspaceController::class, 'dashboard']);
        // Phase 2 #0011: announcements on the Overview, marked read when opened
        Route::post('announcements/{id}/read', [WorkspaceController::class, 'readAnnouncement'])->whereNumber('id');
        Route::get('celebrations', [WorkspaceController::class, 'celebrations']); // Phase 2 row 145
        Route::get('dashboard/insights', [\App\Http\Controllers\Api\V1\DashboardController::class, 'insights']);
        // Privacy & data governance (Sections L, N)
        Route::get('privacy/admin', [\App\Http\Controllers\Api\V1\PrivacyController::class, 'overview']);
        Route::put('privacy/notice', [\App\Http\Controllers\Api\V1\PrivacyController::class, 'saveNotice']);
        Route::put('privacy/retention', [\App\Http\Controllers\Api\V1\PrivacyController::class, 'saveRetention']);
        Route::post('privacy/retention/{rule}/run', [\App\Http\Controllers\Api\V1\PrivacyController::class, 'runRule'])->where('rule', '[A-Za-z]+');
        Route::get('privacy/quality', [\App\Http\Controllers\Api\V1\PrivacyController::class, 'quality']);

        // Implementation & data migration (Section J)
        Route::get('migration', [\App\Http\Controllers\Api\V1\MigrationController::class, 'index']);
        Route::get('migration/templates/{dataset}', [\App\Http\Controllers\Api\V1\MigrationController::class, 'template'])->where('dataset', '[A-Za-z]+');
        Route::post('migration/{dataset}', [\App\Http\Controllers\Api\V1\MigrationController::class, 'upload'])->where('dataset', '[A-Za-z]+')->middleware('throttle:billing');
        Route::get('migration/batches/{id}', [\App\Http\Controllers\Api\V1\MigrationController::class, 'show'])->whereNumber('id');
        Route::get('migration/batches/{id}/errors.csv', [\App\Http\Controllers\Api\V1\MigrationController::class, 'errors'])->whereNumber('id');
        Route::post('migration/batches/{id}/commit', [\App\Http\Controllers\Api\V1\MigrationController::class, 'commit'])->whereNumber('id');
        Route::post('migration/batches/{id}/rollback', [\App\Http\Controllers\Api\V1\MigrationController::class, 'rollback'])->whereNumber('id');
        Route::post('migration/batches/{id}/reconcile', [\App\Http\Controllers\Api\V1\MigrationController::class, 'reconcile'])->whereNumber('id');
        Route::post('migration/batches/{id}/signoff', [\App\Http\Controllers\Api\V1\MigrationController::class, 'signOff'])->whereNumber('id');
        Route::get('implementation', [\App\Http\Controllers\Api\V1\MigrationController::class, 'plan']);
        Route::put('implementation/{stage}', [\App\Http\Controllers\Api\V1\MigrationController::class, 'saveStage'])->where('stage', '[a-z]+');
        Route::post('implementation/{stage}/signoff', [\App\Http\Controllers\Api\V1\MigrationController::class, 'signOffStage'])->where('stage', '[a-z]+');

        // Reports & BI (Section I)
        Route::get('bi/boards', [\App\Http\Controllers\Api\V1\BiController::class, 'boards']);
        Route::get('bi/boards/{board}', [\App\Http\Controllers\Api\V1\BiController::class, 'board'])->where('board', '[a-z]+');
        Route::get('bi/drill/{metric}', [\App\Http\Controllers\Api\V1\BiController::class, 'drill'])->where('metric', '[A-Za-z]+');
        Route::put('bi/targets', [\App\Http\Controllers\Api\V1\BiController::class, 'saveTargets']);
        Route::get('bi/feed', [\App\Http\Controllers\Api\V1\BiController::class, 'feed']);
        Route::post('bi/feed', [\App\Http\Controllers\Api\V1\BiController::class, 'rotateFeed']);
        Route::delete('bi/feed', [\App\Http\Controllers\Api\V1\BiController::class, 'revokeFeed']);
        Route::get('setup-checklist', [\App\Http\Controllers\Api\V1\TenantController::class, 'checklist']);
        Route::post('setup-checklist/defaults', [\App\Http\Controllers\Api\V1\TenantController::class, 'loadDefaults']);
        Route::get('platform/backups/{id}/download', [\App\Http\Controllers\Api\V1\TenantController::class, 'downloadBackup'])->whereNumber('id');
        Route::get('attendance/today', [WorkspaceController::class, 'today'])->middleware('feature:attendance');
        Route::post('attendance/clock-in', [WorkspaceController::class, 'clockIn'])->middleware('feature:attendance');
        Route::post('attendance/clock-out', [WorkspaceController::class, 'clockOut'])->middleware('feature:attendance');
        Route::get('pay/summary', [WorkspaceController::class, 'paySummary'])->middleware('feature:payroll');
        Route::get('plans', [WorkspaceController::class, 'plans']);
        Route::get('settings', [WorkspaceController::class, 'settings']);
        Route::put('settings', [WorkspaceController::class, 'saveSettings']);
        Route::get('calendar', [WorkspaceController::class, 'calendar']);
        Route::get('admin/overview', [WorkspaceController::class, 'adminOverview']);

        // centralized third-party integrations (company-owned; platform rows for the super admin)
        Route::get('integrations', [IntegrationController::class, 'index']);
        Route::post('integrations', [IntegrationController::class, 'store']);
        Route::get('integrations/logs', [IntegrationController::class, 'logs']);
        Route::get('integrations/templates', [IntegrationController::class, 'templates']);
        Route::put('integrations/templates', [IntegrationController::class, 'saveTemplate']);
        Route::delete('integrations/templates/{key}/{channel}', [IntegrationController::class, 'deleteTemplate']);
        Route::get('integrations/webhooks', [IntegrationController::class, 'webhooks']);
        Route::post('integrations/webhooks', [IntegrationController::class, 'storeWebhook']);
        Route::put('integrations/webhooks/{id}', [IntegrationController::class, 'updateWebhook'])->whereNumber('id');
        Route::delete('integrations/webhooks/{id}', [IntegrationController::class, 'destroyWebhook'])->whereNumber('id');
        Route::get('integrations/plans', [IntegrationController::class, 'plans']);
        Route::put('integrations/plans/{plan}', [IntegrationController::class, 'savePlan'])->whereNumber('plan');
        Route::put('integrations/{id}', [IntegrationController::class, 'update'])->whereNumber('id');
        Route::delete('integrations/{id}', [IntegrationController::class, 'destroy'])->whereNumber('id');
        Route::post('integrations/{id}/test', [IntegrationController::class, 'test'])->whereNumber('id');

        // AI assistant — company's own provider, tenant-scoped context, per-user rate limit
        Route::post('ai/assistant', [AiController::class, 'ask'])->middleware('throttle:ai');

        Route::get('modules', [ModuleController::class, 'index']);
        Route::get('modules/{module}/{id}/history', [\App\Http\Controllers\Api\V1\HistoryController::class, 'record'])->whereNumber('id');
        Route::get('modules/{module}', [ModuleController::class, 'list']);
        Route::get('modules/{module}/meta', [ModuleController::class, 'meta']);
        Route::get('modules/{module}/export', [ModuleController::class, 'export']); // Phase 2 row 146
        Route::post('modules/{module}', [ModuleController::class, 'store']);
        Route::get('modules/{module}/{id}', [ModuleController::class, 'show'])->whereNumber('id');
        // Phase 2: effective dates — a record's scheduled changes / history, and cancelling a scheduled change
        Route::get('modules/{module}/{id}/schedule', [ModuleController::class, 'schedule'])->whereNumber('id');
        Route::delete('config-changes/{id}', [ModuleController::class, 'cancelChange'])->whereNumber('id');
        // Phase 2 row 138: restore an earlier configuration version (becomes the next version)
        Route::post('modules/{module}/{id}/versions/{versionId}/restore', [ModuleController::class, 'restoreVersion'])->whereNumber(['id', 'versionId']);
        Route::patch('modules/{module}/{id}', [ModuleController::class, 'update'])->whereNumber('id');
        Route::put('modules/{module}/{id}', [ModuleController::class, 'update'])->whereNumber('id');
        Route::delete('modules/{module}/{id}', [ModuleController::class, 'destroy'])->whereNumber('id');
        Route::post('modules/{module}/{id}/actions/{action}', [ModuleController::class, 'action'])->whereNumber('id');

        // super admin "Login as company" = row action companies/{id}/actions/loginAs; this ends it
        Route::post('auth/stop-impersonating', [PlatformController::class, 'stopImpersonating']);

        // real settings (settings / referral_settings / landing_page_settings tables)
        Route::get('platform/settings', [PlatformController::class, 'settings']);
        Route::put('platform/settings/{group}', [PlatformController::class, 'saveSettings']);
        Route::post('platform/settings/email/test', [PlatformController::class, 'testEmail']);
        Route::post('platform/settings/google-calendar', [PlatformController::class, 'uploadGoogleCalendar']);
        Route::post('platform/settings/storage/test', [PlatformController::class, 'testStorage']);
        Route::post('platform/settings/{group}/files/{field}', [PlatformController::class, 'uploadFile']);
        Route::delete('platform/settings/{group}/files/{field}', [PlatformController::class, 'removeFile']);
        Route::get('branding', [PlatformController::class, 'branding']);
        Route::get('branding/domain', [PlatformController::class, 'domain']);
        Route::put('branding/domain', [PlatformController::class, 'saveDomain']);
        Route::post('branding/domain/verify', [PlatformController::class, 'verifyDomain'])->middleware('throttle:billing');
        Route::delete('branding/domain', [PlatformController::class, 'removeDomain']);
        Route::post('platform/cache/clear', [PlatformController::class, 'clearCache']);

        // payment gateway credentials / switches (super admin)
        Route::get('platform/payments', [PlatformPaymentsController::class, 'index']);
        Route::put('platform/payments', [PlatformPaymentsController::class, 'save']);
        Route::post('platform/payments/test', [PlatformPaymentsController::class, 'test']);

        // permission + translation administration (super admin)
        Route::get('platform/permissions', [PlatformPermissionsController::class, 'index']);
        Route::post('platform/permissions', [PlatformPermissionsController::class, 'store']);
        Route::put('platform/permissions/{id}', [PlatformPermissionsController::class, 'update'])->whereNumber('id');
        Route::delete('platform/permissions/{id}', [PlatformPermissionsController::class, 'destroy'])->whereNumber('id');
        Route::get('platform/languages', [PlatformLanguagesController::class, 'index']);
        Route::get('platform/languages/{locale}', [PlatformLanguagesController::class, 'show']);
        Route::put('platform/languages/{locale}', [PlatformLanguagesController::class, 'save']);

        // exports that used to be web download routes
        Route::get('exports/holidays.ics', [ExportController::class, 'holidaysIcal'])->middleware('feature:attendance');
        Route::get('exports/assets-depreciation.csv', [ExportController::class, 'depreciationCsv'])->middleware('feature:assets');

        // company account features
        Route::get('roles', [AccountController::class, 'roles']);
        Route::get('roles/permissions', [AccountController::class, 'permissions']);
        Route::post('roles', [AccountController::class, 'storeRole']);
        Route::put('roles/{id}', [AccountController::class, 'updateRole'])->whereNumber('id');
        Route::delete('roles/{id}', [AccountController::class, 'destroyRole'])->whereNumber('id');
        Route::get('roles/{id}/field-access', [AccountController::class, 'fieldAccess'])->whereNumber('id');
        Route::put('roles/{id}/field-access', [AccountController::class, 'saveFieldAccess'])->whereNumber('id');

        // user management configuration (per company): form fields, security policy, audit trail
        Route::get('config/forms', [UserAdminController::class, 'forms']);
        Route::get('config/forms/{module}', [UserAdminController::class, 'form']);
        Route::post('config/forms/{module}/fields', [UserAdminController::class, 'storeField']);
        Route::put('config/forms/{module}/fields/{key}', [UserAdminController::class, 'updateField']);
        Route::delete('config/forms/{module}/fields/{key}', [UserAdminController::class, 'destroyField']);
        Route::get('config/security', [UserAdminController::class, 'security']);
        Route::put('config/security', [UserAdminController::class, 'saveSecurity']);
        // Phase 2: Settings → Features (the company switches features / modules off and on)
        Route::get('config/features', [UserAdminController::class, 'features']);
        Route::put('config/features', [UserAdminController::class, 'saveFeatures']);
        Route::get('audit-logs', [UserAdminController::class, 'auditLogs']);
        Route::get('audit-logs/changes', [\App\Http\Controllers\Api\V1\HistoryController::class, 'feed']);
        Route::get('onboarding-tasks/{id}/download', [\App\Http\Controllers\Api\V1\OnboardingPortalController::class, 'download'])->whereNumber('id');
        Route::get('offers/{id}/offer-letter', [\App\Http\Controllers\Api\V1\OnboardingPortalController::class, 'offerLetter'])->whereNumber('id');
        Route::post('attendance/import', [\App\Http\Controllers\Api\V1\AttendanceController::class, 'import'])->middleware('feature:attendance');
        Route::post('attendance/process', [\App\Http\Controllers\Api\V1\AttendanceController::class, 'process'])->middleware('feature:attendance');
        Route::get('attendance/summary', [\App\Http\Controllers\Api\V1\AttendanceController::class, 'summary'])->middleware('feature:attendance');
        Route::get('attendance/calendar', [\App\Http\Controllers\Api\V1\AttendanceController::class, 'calendar'])->middleware('feature:attendance');
        Route::get('attendance/team-calendar', [\App\Http\Controllers\Api\V1\AttendanceController::class, 'teamCalendar'])->middleware('feature:attendance');
        Route::post('attendance/roster/bulk', [\App\Http\Controllers\Api\V1\AttendanceController::class, 'rosterBulk'])->middleware('feature:attendance');
        Route::get('payroll/runs/{id}/summary', [\App\Http\Controllers\Api\V1\PayrollController::class, 'summary'])->whereNumber('id')->middleware('feature:payroll');
        Route::get('payroll/runs/{id}/reports/{type}', [\App\Http\Controllers\Api\V1\PayrollController::class, 'report'])->whereNumber('id')->middleware('feature:payroll');
        Route::get('payroll/reports/ctc-master', [\App\Http\Controllers\Api\V1\PayrollController::class, 'ctcMaster'])->middleware('feature:payroll');
        Route::post('payroll/simulate', [\App\Http\Controllers\Api\V1\PayrollController::class, 'simulate'])->middleware('feature:payroll');
        Route::get('payroll/tax-sheet', [\App\Http\Controllers\Api\V1\PayrollController::class, 'taxSheet'])->middleware('feature:payroll');
        Route::get('payroll/compliance', [\App\Http\Controllers\Api\V1\PayrollController::class, 'compliance'])->middleware('feature:payroll');
        Route::post('expenses/{id}/receipt', [\App\Http\Controllers\Api\V1\TravelExpenseController::class, 'upload'])->whereNumber('id')->middleware('feature:travel');
        Route::get('expenses/{id}/receipt', [\App\Http\Controllers\Api\V1\TravelExpenseController::class, 'download'])->whereNumber('id')->middleware('feature:travel');
        Route::get('expenses/export', [\App\Http\Controllers\Api\V1\TravelExpenseController::class, 'export'])->middleware('feature:travel');
        Route::get('performance/appraisals/{id}', [\App\Http\Controllers\Api\V1\PerformanceController::class, 'show'])->whereNumber('id')->middleware('feature:performance');
        Route::post('performance/appraisals/{id}/review', [\App\Http\Controllers\Api\V1\PerformanceController::class, 'review'])->whereNumber('id')->middleware('feature:performance');
        Route::get('performance/calibration', [\App\Http\Controllers\Api\V1\PerformanceController::class, 'calibration'])->middleware('feature:performance');
        Route::get('analytics/workforce', [\App\Http\Controllers\Api\V1\PerformanceController::class, 'workforce']);
        Route::get('assets/dashboard', [\App\Http\Controllers\Api\V1\AssetController::class, 'dashboard'])->middleware('feature:assets');
        Route::get('assets/reports/{type}', [\App\Http\Controllers\Api\V1\AssetController::class, 'report'])->middleware('feature:assets');
        // Phase 2 (row 141): employee-wise request history / audit trail
        Route::get('reports/request-history', [\App\Http\Controllers\Api\V1\RequestHistoryController::class, 'index'])->middleware('feature:attendance');
        Route::get('reports/request-history/export', [\App\Http\Controllers\Api\V1\RequestHistoryController::class, 'export'])->middleware('feature:attendance');
        Route::get('reports/request-history/{type}/{id}', [\App\Http\Controllers\Api\V1\RequestHistoryController::class, 'show'])->whereNumber('id')->middleware('feature:attendance');
        Route::get('travel/approvals', [\App\Http\Controllers\Api\V1\TravelExpenseController::class, 'approvals'])->middleware('feature:travel');
        Route::get('lifecycle/exit-analytics', [\App\Http\Controllers\Api\V1\LifecycleController::class, 'exitAnalytics']);
        Route::get('support-access', [\App\Http\Controllers\Api\V1\SupportAccessController::class, 'index']);
        Route::post('support-access', [\App\Http\Controllers\Api\V1\SupportAccessController::class, 'store']);
        Route::delete('support-access/{id}', [\App\Http\Controllers\Api\V1\SupportAccessController::class, 'destroy'])->whereNumber('id');
        Route::get('organization/overview', [OrganizationController::class, 'overview']);
        Route::get('organization/chart', [OrganizationController::class, 'chart']);
        Route::post('employee-documents', [\App\Http\Controllers\Api\V1\DocumentController::class, 'upload']);
        Route::post('employee-documents/bulk', [\App\Http\Controllers\Api\V1\DocumentController::class, 'bulk']);
        Route::get('employee-documents/zip', [\App\Http\Controllers\Api\V1\DocumentController::class, 'zip']);
        Route::get('employee-documents/summary', [\App\Http\Controllers\Api\V1\DocumentController::class, 'summary']);
        Route::get('employee-documents/options', [\App\Http\Controllers\Api\V1\DocumentController::class, 'options']);
        Route::post('employee-documents/{id}/versions', [\App\Http\Controllers\Api\V1\DocumentController::class, 'addVersion'])->whereNumber('id');
        Route::get('employee-documents/{id}/versions', [\App\Http\Controllers\Api\V1\DocumentController::class, 'versions'])->whereNumber('id');
        Route::get('employee-documents/{id}/download', [\App\Http\Controllers\Api\V1\DocumentController::class, 'download'])->whereNumber('id');
        Route::get('letters/merge-fields', [\App\Http\Controllers\Api\V1\DocumentController::class, 'mergeFields']);
        Route::post('letter-templates/defaults', [\App\Http\Controllers\Api\V1\DocumentController::class, 'defaultTemplates']);
        Route::get('letters/{id}/pdf', [\App\Http\Controllers\Api\V1\DocumentController::class, 'letterPdf'])->whereNumber('id');
        Route::get('employees/{id}/timeline', [\App\Http\Controllers\Api\V1\EmployeeProfileController::class, 'timeline'])->whereNumber('id');
        Route::get('profile', [AccountController::class, 'profile']);
        Route::put('profile', [AccountController::class, 'updateProfile']);
        Route::post('profile/avatar', [AccountController::class, 'avatar']);
        Route::get('referral/summary', [AccountController::class, 'referralSummary']);
        Route::post('plans/trial', [AccountController::class, 'startTrial']);
        Route::get('payslips/{id}/download', [AccountController::class, 'payslip'])->whereNumber('id');

        // module attachments that used to be served by web download routes
        Route::get('attachments/{module}/{id}/{field}', [AttachmentController::class, 'download'])
            ->whereNumber('id');

        // media library (reuses the existing JSON MediaController)
        Route::get('media', [MediaController::class, 'index']);
        Route::post('media/batch', [MediaController::class, 'batchStore']);
        Route::get('media/{id}/download', [MediaController::class, 'download'])->whereNumber('id');
        Route::delete('media/{id}', [MediaController::class, 'destroy'])->whereNumber('id');
        Route::post('media/directories', [MediaController::class, 'createDirectory']);

        // enterprise ATS endpoints (pipelines, applications, analytics) that lived in the module
        require base_path('Modules/Recruitment/Routes/api.php');
    });
});
