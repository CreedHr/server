<?php

namespace Modules\Recruitment\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Symfony\Component\HttpFoundation\Response;

class EnsureRecruitmentPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(403);
        }

        if ($user->hasRole('superadmin')) {
            return $next($request);
        }

        $permissions = array_merge(
            [$permission],
            config("recruitment.permission_aliases.{$permission}", [])
        );

        foreach ($permissions as $perm) {
            try {
                if ($user->hasPermissionTo($perm)) {
                    return $next($request);
                }
            } catch (PermissionDoesNotExist) {
                continue;
            }
        }

        abort(403);
    }
}
