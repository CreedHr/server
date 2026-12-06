<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Client data confidentiality: the platform (super admin) never reads a client's employee data.
 * The only way in is a support session the client consented to:
 *
 *   - the company owner (or HR with manage-security-settings) grants access for 1–7 days, revocable;
 *   - the super admin opens a session as the company owner account with a token named
 *     support:{grantId}:{superAdminId} that expires with the grant (at most 4 hours per session);
 *   - during the session sensitive fields stay masked, medical data hidden, and files, exports,
 *     letters, password / sign-in changes and the security / support settings are blocked;
 *   - every action is written to the client's audit log as a support action.
 */
class SupportAccess
{
    public const MAX_DAYS = 7;

    public const SESSION_HOURS = 4;

    /** Row actions a support session may never run. */
    public const BLOCKED_ACTIONS = ['download', 'issue', 'send', 'acknowledge', 'resetPassword', 'toggleLogin', 'signOut', 'loginAs'];

    private static array $cache = [];

    public static function ready(): bool
    {
        return SchemaCache::hasTable('support_access_grants');
    }

    /** Companies list: until when the client lets platform support in (empty = no consent). */
    public static function apply(array $defs): array
    {
        if (self::ready() && isset($defs['companies'])) {
            // compare with the application clock (the same one activeGrant() uses), not the database's
            $now = now()->format('Y-m-d H:i:s');
            $defs['companies']['fields']['supportAccess'] = F::expr("(select to_char(max(g.expires_at), 'YYYY-MM-DD HH24:MI') from support_access_grants g where g.company_id = t.id and g.revoked_at is null and g.expires_at > '{$now}')");
        }

        return $defs;
    }

    /** The company's grant that is in force right now, if any. */
    public static function activeGrant(?int $companyId): ?object
    {
        if (! $companyId || ! self::ready()) {
            return null;
        }

        return DB::table('support_access_grants')->where('company_id', $companyId)->whereNull('revoked_at')
            ->where('expires_at', '>', now())->orderByDesc('expires_at')->first();
    }

    /**
     * Support session of the authenticated request (null for normal sign-ins).
     * Throws 401 once the client revoked the grant or it expired.
     *
     * @return array{grant: object, agent: ?User}|null
     */
    public static function session(User $user): ?array
    {
        $auth = auth()->user();
        if (! $auth || (int) $auth->id !== (int) $user->id || ! method_exists($auth, 'currentAccessToken')) {
            return null;
        }
        $token = $auth->currentAccessToken();
        $name = is_object($token) ? (string) ($token->name ?? '') : '';
        if (! str_starts_with($name, 'support:')) {
            return null;
        }
        if (array_key_exists($name, self::$cache)) {
            return self::$cache[$name];
        }
        [, $grantId, $agentId] = array_pad(explode(':', $name), 3, null);
        $grant = self::ready() ? DB::table('support_access_grants')->find((int) $grantId) : null;
        if (! $grant || $grant->revoked_at || now()->greaterThanOrEqualTo($grant->expires_at)) {
            $token->delete();
            throw new HttpException(401, 'The client has ended platform support access.');
        }

        return self::$cache[$name] = ['grant' => $grant, 'agent' => User::find((int) $agentId)];
    }

    public static function active(?ApiContext $ctx = null): bool
    {
        return $ctx ? $ctx->support : (auth()->user() !== null && self::session(auth()->user()) !== null);
    }

    /** Stop a support session from doing something it must not do. */
    public static function deny(ApiContext $ctx, string $what): void
    {
        if ($ctx->support) {
            throw new HttpException(403, "Platform support sessions cannot {$what}.");
        }
    }

    /** Revoke a grant and end every support session opened with it. */
    public static function revoke(int $grantId, ?int $byUserId): void
    {
        DB::table('support_access_grants')->where('id', $grantId)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_by' => $byUserId, 'updated_at' => now()]);
        DB::table('personal_access_tokens')->where('name', 'like', "support:{$grantId}:%")->delete();
        self::$cache = [];
    }

    /** Open a support session token for the company owner account (super admin only). */
    public static function openSession(ApiContext $ctx, int $companyId): array
    {
        if (! $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Only platform super admins can open support sessions.');
        }
        $company = User::where('id', $companyId)->where('type', 'company')->first();
        if (! $company) {
            throw new HttpException(404, 'Company not found.');
        }
        $grant = self::activeGrant($companyId);
        if (! $grant) {
            throw new HttpException(403, 'This client has not granted support access. Ask the company owner to grant it under Security → Support Access.');
        }
        $expires = min(\Illuminate\Support\Carbon::parse($grant->expires_at)->getTimestamp(), now()->addHours(self::SESSION_HOURS)->getTimestamp());
        $token = $company->createToken("support:{$grant->id}:{$ctx->user->id}", ['*'], \Illuminate\Support\Carbon::createFromTimestamp($expires))->plainTextToken;
        DB::table('support_access_grants')->where('id', $grant->id)->update(['last_used_at' => now(), 'sessions' => DB::raw('sessions + 1'), 'updated_at' => now()]);
        AuditLog::record('support_session', 'supportAccess', $grant->id, "Platform support ({$ctx->user->name}) opened a support session", [], $ctx->user, $companyId);

        return ['token' => $token, 'company' => $company, 'expiresAt' => date('c', $expires)];
    }
}
