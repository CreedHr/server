<?php

namespace App\Http\Middleware;

use App\Api\ApiContext;
use App\Api\Billing;
use App\Api\Features;
use Closure;
use Illuminate\Http\Request;

/**
 * Route guard for a feature group: `->middleware('feature:attendance')`.
 * When the group is switched off for the caller's company (plan, platform or the company's own
 * Settings → Features), the endpoint answers 403 {"code":"feature_off"} — the same rule the module
 * API applies, so a switched-off feature is closed everywhere, not only in the menu.
 * The super admin (no company) is never blocked here.
 */
class FeatureEnabled
{
    public function handle(Request $request, Closure $next, string $group)
    {
        $user = $request->user();
        if ($user && $user->type !== 'superadmin') {
            $ctx = new ApiContext($user);
            if (! Features::groupEnabled($ctx->companyId, $group)) {
                $label = Billing::MODULE_GROUPS[$group] ?? $group;

                return response()->json([
                    'message' => "{$label} is switched off for your company.",
                    'code' => 'feature_off',
                    'feature' => $group,
                ], 403);
            }
        }

        return $next($request);
    }
}
