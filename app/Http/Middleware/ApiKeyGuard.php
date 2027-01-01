<?php

namespace App\Http\Middleware;

use App\Api\TenantAdmin;
use Closure;
use Illuminate\Http\Request;

/**
 * Company API keys (TenantAdmin): a read-only key may only read, and no key can manage the
 * account itself (sign-in, password, API keys, closing the account, billing or platform screens).
 */
class ApiKeyGuard
{
    private const NEVER = ['api/v1/account/*', 'api/v1/billing/*', 'api/v1/platform/*', 'api/v1/auth/password', 'api/v1/auth/impersonate/*',
        'api/v1/auth/active-role', 'api/v1/auth/confirm-password', 'api/v1/profile'];

    public function handle(Request $request, Closure $next)
    {
        $token = $request->user()?->currentAccessToken();
        $name = is_object($token) ? (string) ($token->name ?? '') : '';
        if (! str_starts_with($name, TenantAdmin::KEY_PREFIX)) {
            return $next($request);
        }
        foreach (self::NEVER as $pattern) {
            if ($request->is($pattern)) {
                return response()->json(['message' => 'API keys cannot use this endpoint.', 'code' => 'api_key_forbidden'], 403);
            }
        }
        if (! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) && ! $token->can('write')) {
            return response()->json(['message' => 'This API key is read-only.', 'code' => 'api_key_read_only'], 403);
        }

        return $next($request);
    }
}
