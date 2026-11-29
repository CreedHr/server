<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ModuleController;
use App\Http\Controllers\Api\V1\PlatformController;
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

    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:20,1');
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1'); // QA M1-B1

    // QA M1-B2: expired plans → 402 plan_expired (billing/profile/auth stay open)
    Route::middleware(['auth:sanctum', \App\Http\Middleware\ApiPlanAccess::class])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::patch('auth/password', [AuthController::class, 'password']);

        Route::get('dashboard', [WorkspaceController::class, 'dashboard']);
        Route::get('attendance/today', [WorkspaceController::class, 'today']);
        Route::post('attendance/clock-in', [WorkspaceController::class, 'clockIn']);
        Route::post('attendance/clock-out', [WorkspaceController::class, 'clockOut']);
        Route::get('plans', [WorkspaceController::class, 'plans']);
        Route::get('settings', [WorkspaceController::class, 'settings']);
        Route::put('settings', [WorkspaceController::class, 'saveSettings']);
        Route::get('calendar', [WorkspaceController::class, 'calendar']);
        Route::get('admin/overview', [WorkspaceController::class, 'adminOverview']);

        Route::get('modules', [ModuleController::class, 'index']);
        Route::get('modules/{module}', [ModuleController::class, 'list']);
        Route::get('modules/{module}/meta', [ModuleController::class, 'meta']);
        Route::post('modules/{module}', [ModuleController::class, 'store']);
        Route::get('modules/{module}/{id}', [ModuleController::class, 'show'])->whereNumber('id');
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
        Route::post('platform/cache/clear', [PlatformController::class, 'clearCache']);

        // company account features
        Route::get('roles', [AccountController::class, 'roles']);
        Route::get('roles/permissions', [AccountController::class, 'permissions']);
        Route::post('roles', [AccountController::class, 'storeRole']);
        Route::put('roles/{id}', [AccountController::class, 'updateRole'])->whereNumber('id');
        Route::delete('roles/{id}', [AccountController::class, 'destroyRole'])->whereNumber('id');
        Route::get('profile', [AccountController::class, 'profile']);
        Route::put('profile', [AccountController::class, 'updateProfile']);
        Route::post('profile/avatar', [AccountController::class, 'avatar']);
        Route::get('referral/summary', [AccountController::class, 'referralSummary']);
        Route::post('plans/trial', [AccountController::class, 'startTrial']);
        Route::get('payslips/{id}/download', [AccountController::class, 'payslip'])->whereNumber('id');

        // media library (reuses the existing JSON MediaController)
        Route::get('media', [MediaController::class, 'index']);
        Route::post('media/batch', [MediaController::class, 'batchStore']);
        Route::get('media/{id}/download', [MediaController::class, 'download'])->whereNumber('id');
        Route::delete('media/{id}', [MediaController::class, 'destroy'])->whereNumber('id');
        Route::post('media/directories', [MediaController::class, 'createDirectory']);
    });
});
