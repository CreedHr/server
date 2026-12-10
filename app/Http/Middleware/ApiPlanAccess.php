<?php

namespace App\Http\Middleware;

use App\Api\ApiContext;
use App\Api\Billing;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * QA M1-B2: once a company's plan (or trial) has expired, its users get
 * 402 {"code":"plan_expired"} on everything except signing in/out, the profile
 * and the billing screens needed to renew. Super admins are never blocked.
 */
class ApiPlanAccess
{
    /** Paths (relative to /api/v1/) that stay open on an expired plan. */
    private const OPEN = [
        'auth/*', 'plans', 'plans/*', 'profile', 'profile/*', 'modules',
        'modules/planRequests', 'modules/planRequests/*', 'modules/planOrders', 'modules/planOrders/*',
    ];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || $user->type === 'superadmin' || ! isSaas()) {
            return $next($request);
        }
        $path = preg_replace('#^api/v1/?#', '', $request->path());

        foreach (self::OPEN as $pattern) {
            if (fnmatch($pattern, $path)) {
                return $next($request);
            }
        }
        $ctx = new ApiContext($user);
        $company = $ctx->companyId ? DB::table('users')->find($ctx->companyId) : null;
        if (Billing::expired($company)) {
            return response()->json([
                'message' => $user->type === 'company'
                    ? 'Your plan has expired. Renew or upgrade it on the Plans page to continue.'
                    : 'Your company\'s plan has expired. Ask your company admin to renew it.',
                'code' => 'plan_expired',
            ], 402);
        }

        return $next($request);
    }
}
