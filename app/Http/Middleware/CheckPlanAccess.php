<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Models\Plan;
use App\Models\User;

class CheckPlanAccess
{
    public function handle(Request $request, Closure $next)
    {
        $user = auth()->user();

        if (!$user) {
            return $next($request);
        }
        // Super admin has full access
        if ($user->isSuperAdmin()) {
            return $next($request);
        }

        $wantsJson = $request->expectsJson() || $request->is('api/*');

        // tenant lifecycle: suspended / archived / scheduled-for-deletion company accounts
        // (App\Api\Tenants) — archived and closing accounts are read-only for the owner only
        if ($request->is('api/*') && \App\Api\Tenants::ready()
            && ($companyId = \App\Api\Tenants::companyOf($user))
            && ($blocked = \App\Api\Tenants::block(\Illuminate\Support\Facades\DB::table('users')->find($companyId), $user, $request->method()))) {
            return response()->json(['message' => $blocked[1], 'code' => $blocked[0]], 423);
        }

        // Only company users need plan checks
        if ($user->type !== 'company') {
            $company = User::find($user->created_by);
            if ($company && $company->type === 'company' && $company->isPlanExpired()) {
                if ($wantsJson) {
                    return response()->json([
                        'message' => __('Your company plan has expired. Please renew your subscription.'),
                        'code' => 'plan_expired',
                    ], 402);
                }
                auth()->logout();
                return redirect()->route('login')->with('error', __('Access denied. Only company users can access this area.'));
            }
        }

        // Check if user needs plan subscription
        if ($user->needsPlanSubscription()) {
            $message = __('Please subscribe to a plan to continue.');

            if ($user->isTrialExpired()) {
                $message = __('Your trial period has expired. Please subscribe to a plan to continue.');
            } elseif ($user->isPlanExpired()) {
                $message = __('Your plan has expired. Please renew your subscription.');
            }

            if ($wantsJson) {
                return response()->json(['message' => $message, 'code' => 'plan_expired'], 402);
            }

            return redirect()->route('plans.index')->with('error', $message);
        }

        return $next($request);
    }
}
