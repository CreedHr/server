<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\TenantAdmin;
use App\Api\Tenants;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Company account lifecycle for the account owner (Settings → Account & data) and the
 * getting-started checklist. The super admin side is in ModuleRegistry → companies row actions.
 */
class TenantController extends Controller
{
    /** Only the company owner account manages exports and closure; the super admin may download any export. */
    private function owner(Request $request): int
    {
        $user = $request->user();
        if ($user->type !== 'company') {
            abort(403, 'Only the company account owner can do this.');
        }

        return (int) $user->id;
    }

    /** GET /account/data */
    public function show(Request $request): JsonResponse
    {
        $id = $this->owner($request);
        $c = DB::table('users')->find($id);
        $state = Tenants::state($c);

        return response()->json(['data' => [
            'state' => $state,
            'stateLabel' => Tenants::LABELS[$state] ?? $state,
            'reason' => $c->tenant_state_reason ?? null,
            'deletionDueAt' => $c->deletion_due_at ?? null,
            'canCancelDeletion' => $state === 'closing' && Tenants::scheduledByOwner($id),
            'graceDays' => Tenants::graceDays(),
            'exports' => $this->exports($id),
            'retention' => TenantAdmin::retention($id),
        ]]);
    }

    private function exports(int $companyId): array
    {
        return DB::table('tenant_exports')->where('company_id', $companyId)->orderByDesc('id')->limit(10)->get()
            ->map(fn ($x) => [
                'id' => (int) $x->id, 'status' => $x->status, 'size' => (int) $x->size, 'tables' => (int) $x->tables,
                'rows' => (int) $x->rows, 'createdAt' => $x->created_at, 'expiresAt' => $x->expires_at,
            ])->all();
    }

    /** POST /account/export */
    public function export(Request $request): JsonResponse
    {
        $id = $this->owner($request);
        $recent = DB::table('tenant_exports')->where('company_id', $id)->where('created_at', '>=', now()->subMinutes(10))->exists();
        if ($recent) {
            throw ValidationException::withMessages(['_' => 'An export was made in the last 10 minutes. Download that one, or try again shortly.']);
        }
        $x = Tenants::export($id, $request->user());

        return response()->json(['message' => "Export ready: {$x->tables} tables, {$x->rows} records.", 'data' => ['id' => (int) $x->id]]);
    }

    /** GET /account/exports/{id}/download (owner, or the super admin) */
    public function download(Request $request, int $id): BinaryFileResponse
    {
        $user = $request->user();
        $x = DB::table('tenant_exports')->find($id);
        $allowed = $x && ($user->type === 'superadmin' || ($user->type === 'company' && (int) $x->company_id === (int) $user->id));
        if (! $allowed) {
            abort(404);
        }
        $path = Tenants::exportPath($x);
        if ($x->status !== 'ready' || ! is_file($path)) {
            abort(410, 'This export has expired. Create a new one.');
        }
        $name = DB::table('users')->where('id', $x->company_id)->value('name');
        $slug = trim(preg_replace('/[^a-z0-9]+/i', '-', (string) $name), '-') ?: 'company';

        return response()->download($path, "{$slug}-data-export-" . substr((string) $x->created_at, 0, 10) . '.zip', ['Content-Type' => 'application/zip']);
    }

    /** POST /account/close {confirm, password, reason?} — schedules deletion after the grace period */
    public function close(Request $request): JsonResponse
    {
        $id = $this->owner($request);
        $data = $request->validate(['confirm' => 'required|string', 'password' => 'required|string', 'reason' => 'nullable|string|max:500']);
        $user = $request->user();
        if (mb_strtolower(trim($data['confirm'])) !== mb_strtolower(trim((string) $user->name))) {
            throw ValidationException::withMessages(['confirm' => 'Type the company name exactly as shown to confirm.']);
        }
        if (! Hash::check($data['password'], (string) $user->password)) {
            throw ValidationException::withMessages(['password' => 'The password is incorrect.']);
        }
        $due = Tenants::scheduleDeletion($id, $data['reason'] ?? 'Closed by the account owner', $user);

        return response()->json(['message' => 'Account scheduled for deletion on ' . $due->format('d M Y') . '. You can cancel until then.']);
    }

    /** POST /account/close/cancel */
    public function cancelClose(Request $request): JsonResponse
    {
        $id = $this->owner($request);
        if (! Tenants::scheduledByOwner($id)) {
            throw ValidationException::withMessages(['_' => 'The deletion was scheduled by the platform administrator. Contact support to cancel it.']);
        }
        Tenants::cancelDeletion($id, $request->user());

        return response()->json(['message' => 'Deletion cancelled. Your account is active again.']);
    }

    /** GET /account/api-keys */
    public function apiKeys(Request $request): JsonResponse
    {
        return response()->json(['data' => TenantAdmin::apiKeys($this->owner($request))]);
    }

    /** POST /account/api-keys {name, access: read|write, days?} — the key is returned once */
    public function createApiKey(Request $request): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate(['name' => 'required|string|max:60', 'access' => 'required|in:read,write', 'days' => 'nullable|integer|min:1|max:730']);
        $key = TenantAdmin::createApiKey($request->user(), $data['name'], $data['access'] === 'write', $data['days'] ?? null);

        return response()->json(['message' => 'API key created. Copy it now: it is not shown again.', 'data' => $key], 201);
    }

    /** DELETE /account/api-keys/{id} */
    public function revokeApiKey(Request $request, int $id): JsonResponse
    {
        TenantAdmin::revokeApiKey($this->owner($request), $id, $request->user());

        return response()->json(['message' => 'API key revoked.']);
    }

    /** PUT /account/retention {auditDays, punchDays} — 0 keeps data forever, otherwise 30–3650 days */
    public function saveRetention(Request $request): JsonResponse
    {
        $id = $this->owner($request);
        $rule = ['nullable', 'integer', 'min:0', 'max:3650', fn ($attr, $v, $fail) => ($v > 0 && $v < 30) ? $fail('Keep data for at least 30 days, or 0 to keep it forever.') : null];
        $data = $request->validate(['auditDays' => $rule, 'punchDays' => $rule]);
        foreach (['auditDays' => 'retention_audit_days', 'punchDays' => 'retention_punch_days'] as $in => $key) {
            if (array_key_exists($in, $data)) {
                DB::table('settings')->updateOrInsert(['user_id' => $id, 'key' => $key], ['value' => (string) (int) ($data[$in] ?? 0), 'updated_at' => now(), 'created_at' => now()]);
            }
        }
        $r = TenantAdmin::retention($id);
        Tenants::event($id, 'retention_changed', "Audit log: " . ($r['auditDays'] ?: 'forever') . ' days; raw punches: ' . ($r['punchDays'] ?: 'forever') . ' days', $request->user());

        return response()->json(['message' => 'Data-retention policy saved.', 'data' => $r]);
    }

    /** POST /setup-checklist/defaults — Indian starter departments, leave types, holidays, allowances */
    public function loadDefaults(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || ! $ctx->companyId || $ctx->isEmployee() || ! \App\Api\ModuleEngine::make($ctx, 'departments')->allows('create')) {
            abort(403, 'Only company administrators can load the starter setup.');
        }
        $r = TenantAdmin::provision($ctx->companyId, $request->user());

        return response()->json(['message' => $r['total'] ? "Starter setup loaded: {$r['total']} records added." : 'Everything in the starter setup already exists.', 'data' => $r]);
    }

    /** GET /platform/backups/{id}/download — super admin only (backups hold password hashes) */
    public function downloadBackup(Request $request, int $id): BinaryFileResponse
    {
        if ($request->user()->type !== 'superadmin') {
            abort(403);
        }
        $b = DB::table('tenant_backups')->find($id);
        if (! $b || ! is_file(TenantAdmin::backupPath($b))) {
            abort(404);
        }

        return response()->download(TenantAdmin::backupPath($b), "company-{$b->company_id}-backup-" . substr((string) $b->created_at, 0, 10) . '.json.gz');
    }

    /** GET /setup-checklist — getting-started steps for company admins */
    public function checklist(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || ! $ctx->companyId || $ctx->isEmployee()) {
            return response()->json(['data' => null]);
        }

        return response()->json(['data' => Tenants::setupChecklist($ctx->companyId)]);
    }
}
