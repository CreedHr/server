<?php

use App\Http\Middleware\BlockRestrictedRoutes;
use App\Http\Middleware\DemoModeMiddleware;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

/*
| API-only bootstrap (2026-11-15). The Inertia middlewares (HandleInertiaRequests,
| ShareGlobalSettings, HandleAppearance) were removed with the SSR frontend;
| the previous file is in storage/claude-backups/ssr-frontend/bootstrap/app.php.
*/

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(prepend: [
            BlockRestrictedRoutes::class,
        ]);

        $middleware->api(append: [
            DemoModeMiddleware::class,
            \App\Http\Middleware\CompanyTimezone::class, // Phase 2 #0002: the company's time zone is the request clock
            // who / where for the field-level change history (database trigger, App\Api\ChangeHistory)
            \App\Http\Middleware\TrackChangesContext::class,
        ]);

        // API clients never get redirected to a login page.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');

        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'verified' => App\Http\Middleware\EnsureEmailIsVerified::class,
            'plan.access' => \App\Http\Middleware\CheckPlanAccess::class,
            'feature' => \App\Http\Middleware\FeatureEnabled::class, // Phase 2: feature:<group> (Settings → Features)
            'api.key' => \App\Http\Middleware\ApiKeyGuard::class,
            'setting' => \App\Http\Middleware\SettingMiddleware::class,
            'recruitment.permission' => \Modules\Recruitment\Http\Middleware\EnsureRecruitmentPermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Always answer /api/* with JSON, even without an Accept header.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Unauthenticated. Please sign in again.'], 401);
            }
        });
    })->create();
