<?php

namespace App\Http\Middleware;

use App\Api\CompanyTime;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Phase 2 #0002: runs every API request in the caller's company time zone (Settings → System → Timezone). */
class CompanyTimezone
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = $request->user('sanctum');
            $owner = $user ? CompanyTime::ownerOf($user) : CompanyTime::platformOwner();
            CompanyTime::apply(CompanyTime::zoneFor($owner));
        } catch (\Throwable) {
            // never block a request over the clock; the server zone stays in place
        }

        return $next($request);
    }
}
