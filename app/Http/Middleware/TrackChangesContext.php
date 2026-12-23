<?php

namespace App\Http\Middleware;

use App\Api\ActiveRole;
use App\Api\ChangeHistory;
use App\Api\SupportAccess;
use Closure;
use Illuminate\Http\Request;

/**
 * Tags the database session with who is acting, so the change-history trigger can record the
 * person, company, IP address and screen behind every insert, update and delete.
 */
class TrackChangesContext
{
    public function handle(Request $request, Closure $next)
    {
        if (ChangeHistory::enabled()) {
            $user = null;
            try {
                $user = $request->user() ?? auth('sanctum')->user();
            } catch (\Throwable) {
            }
            $name = $user?->name;
            if ($user && SupportAccess::ready() && ($s = SupportAccess::session($user))) {
                $name = ($s['agent']->name ?? 'Platform') . ' (platform support, as ' . $user->name . ')';
            }
            $route = $request->route();
            $source = $request->method() . ' ' . ($route ? preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($route->parameter($m[1]) ?? $m[0]), $route->uri()) : $request->path());
            ChangeHistory::tag($user?->id, $name ?? ($user ? null : 'Public / not signed in'), $user ? ActiveRole::companyId($user) : null, $request->ip(), $source);
        }

        return $next($request);
    }
}
