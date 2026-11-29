<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks vendor installer, remote builder, and legacy telemetry routes in production SaaS deployments.
 */
class BlockRestrictedRoutes
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('app.installer_enabled', false)) {
            return $next($request);
        }

        if ($request->is(
            'install',
            'install/*',
            'update',
            'update/*',
            'build-ui',
            'build-ui/*',
            'larabug-api',
            'larabug-api/*',
        )) {
            abort(404);
        }

        return $next($request);
    }
}
