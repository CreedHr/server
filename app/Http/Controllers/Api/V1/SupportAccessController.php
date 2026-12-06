<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\SupportAccess;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Client-side control of platform support access:
 *   GET    /support-access        current grant + history (with support sessions per grant)
 *   POST   /support-access        grant access for 1–7 days { days, reason }
 *   DELETE /support-access/{id}   revoke now (open support sessions end immediately)
 * Company owners always; HR / custom roles with manage-security-settings. Never from inside a
 * support session, and never by the platform super admin.
 */
class SupportAccessController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        if (! SupportAccess::ready()) {
            throw new HttpException(503, 'Support access is not installed yet. Run the database migrations.');
        }
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || ! $ctx->companyId) {
            throw new HttpException(403, 'Support access is granted by the client company, not by the platform.');
        }
        if ($ctx->tier !== 'company' && ! ($ctx->isStaff() && $ctx->can('manage-security-settings'))) {
            throw new HttpException(403, 'You are not allowed to manage platform support access.');
        }
        SupportAccess::deny($ctx, 'change support access');

        return $ctx;
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $rows = DB::table('support_access_grants as g')->leftJoin('users as gb', 'gb.id', '=', 'g.granted_by')
            ->leftJoin('users as rb', 'rb.id', '=', 'g.revoked_by')->where('g.company_id', $ctx->companyId)
            ->orderByDesc('g.id')->limit(50)
            ->get(['g.*', 'gb.name as granted_by_name', 'rb.name as revoked_by_name']);
        $active = SupportAccess::activeGrant($ctx->companyId);

        return response()->json([
            'active' => $active ? ['id' => (string) $active->id, 'expiresAt' => (string) $active->expires_at] : null,
            'maxDays' => SupportAccess::MAX_DAYS,
            'items' => $rows->map(fn ($g) => [
                'id' => (string) $g->id, 'reason' => $g->reason, 'grantedBy' => $g->granted_by_name, 'grantedAt' => substr((string) $g->created_at, 0, 16),
                'expiresAt' => substr((string) $g->expires_at, 0, 16), 'revokedAt' => $g->revoked_at ? substr((string) $g->revoked_at, 0, 16) : null,
                'revokedBy' => $g->revoked_by_name, 'sessions' => (int) $g->sessions, 'lastUsedAt' => $g->last_used_at ? substr((string) $g->last_used_at, 0, 16) : null,
                'status' => $g->revoked_at ? 'Revoked' : (now()->lessThan($g->expires_at) ? 'Active' : 'Expired'),
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $days = (int) $request->input('days', 0);
        if ($days < 1 || $days > SupportAccess::MAX_DAYS) {
            throw ValidationException::withMessages(['days' => 'Grant access for 1 to ' . SupportAccess::MAX_DAYS . ' days.']);
        }
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Say why support needs access (up to 255 characters), e.g. the ticket number.']);
        }
        // one grant at a time: a new grant replaces the current one
        if ($current = SupportAccess::activeGrant($ctx->companyId)) {
            SupportAccess::revoke((int) $current->id, $ctx->user->id);
        }
        $id = DB::table('support_access_grants')->insertGetId([
            'company_id' => $ctx->companyId, 'granted_by' => $ctx->user->id, 'reason' => $reason,
            'expires_at' => now()->addDays($days), 'created_at' => now(), 'updated_at' => now(),
        ]);
        AuditLog::record('support_granted', 'supportAccess', $id, "Granted platform support access for {$days} day(s): {$reason}");

        return response()->json(['id' => (string) $id, 'message' => "Platform support can access this account for {$days} day(s)."], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $grant = DB::table('support_access_grants')->where('id', $id)->where('company_id', $ctx->companyId)->first();
        if (! $grant) {
            throw new HttpException(404, 'Grant not found.');
        }
        SupportAccess::revoke($id, $ctx->user->id);
        AuditLog::record('support_revoked', 'supportAccess', $id, 'Revoked platform support access');

        return response()->json(['message' => 'Support access revoked. Open support sessions have ended.']);
    }
}
