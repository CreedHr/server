<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Generic CRUD for every SPA module key (see App\Api\ModuleRegistry).
 *
 *   GET    /api/v1/modules                    → available module keys + what the caller may do
 *   GET    /api/v1/modules/{module}            ?search&status&page&pageSize&sortBy&sortDir → Page<Row>
 *   GET    /api/v1/modules/{module}/meta       → statuses, select options, read-only fields, actions
 *   GET    /api/v1/modules/{module}/{id}
 *   POST   /api/v1/modules/{module}            body: flat row
 *   PATCH  /api/v1/modules/{module}/{id}       body: partial flat row
 *   DELETE /api/v1/modules/{module}/{id}
 */
class ModuleController extends Controller
{
    private function engine(Request $request, string $module): ModuleEngine
    {
        return ModuleEngine::make(new ApiContext($request->user()), $module);
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        // Phase 2: apply due effective-dated changes even if the server's scheduler isn't running
        \App\Api\EffectiveDating::applyDueThrottled($ctx->companyId);
        $out = [];
        foreach (ModuleRegistry::keys() as $key) {
            $engine = new ModuleEngine($ctx, $key, ModuleRegistry::get($key));
            $out[$key] = [
                'title' => $engine->def['title'],
                'create' => $engine->allows('create'),
                'read' => $engine->allows('read'),
                'update' => $engine->allows('update'),
                'delete' => $engine->allows('delete'),
                'export' => $engine->canExport(),
            ];
        }

        // bespoke SPA pages: company owner/super admin by tier, employees by the old defaults,
        // HR / Manager / custom roles by their permissions (PermissionMap::PAGES)
        $pages = [];
        foreach (\App\Api\PermissionMap::PAGES as $page => $permissions) {
            $pages[$page] = match ($ctx->tier) {
                'superadmin', 'company' => true,
                'staff' => $ctx->can($permissions),
                default => in_array($page, ['calendar', 'mediaLibrary', 'orgChart'], true),
            };
        }
        // company configuration pages have no meaning for the platform account
        if ($ctx->isSuperAdmin()) {
            $pages['formFields'] = false;
            $pages['security'] = false;
            $pages['orgChart'] = false;
            $pages['analytics'] = false;
            $pages['reports'] = false;
            $pages['migration'] = false;
            $pages['privacy'] = false;
            $pages['supportAccess'] = false;
        }
        // Organization Setup dashboard: anyone (except employees) who can read one company master
        $pages['orgSetup'] = ! $ctx->isSuperAdmin() && ! $ctx->isEmployee()
            && collect(\App\Api\OrgSetup::MASTERS)->contains(fn ($k) => $out[$k]['read'] ?? false);
        // a support session can never grant or extend its own access
        if ($ctx->support) {
            $pages['supportAccess'] = false;
        }
        $pages['admin'] = $ctx->isSuperAdmin();
        // clock in / out card: only for accounts with a real employee profile the server can
        // record attendance against (the active role decides which permission set applies)
        $pages['clock'] = $ctx->hasEmployeeProfile()
            && (! $ctx->isEmployee() || $ctx->can(\App\Api\PermissionMap::CLOCK))
            && \App\Api\Features::groupEnabled($ctx->companyId, 'attendance'); // Phase 2: feature switches
        // Phase 2: Settings → Features (company owner, or a role with manage-settings); never in a support session
        $pages['features'] = ! $ctx->isSuperAdmin() && ! $ctx->support && $ctx->companyId !== null
            && ($ctx->tier === 'company' || ($ctx->isStaff() && $ctx->can('manage-settings')));

        // Phase 2 (row 141): employee-wise request history (owner: everyone, staff: their scope, employee: own)
        $pages['requestHistory'] = \App\Api\RequestHistory::ready() && \App\Api\RequestHistory::pageAllowed($ctx);

        // group => on/off for this company, so the SPA can hide dashboard widgets of switched-off features
        return response()->json(['modules' => $out, 'pages' => $pages, 'features' => \App\Api\Features::map($ctx->companyId)]);
    }

    public function list(Request $request, string $module): JsonResponse
    {
        $engine = $this->engine($request, $module);
        $engine->authorize('read');

        return response()->json($engine->list($request->only(['search', 'status', 'page', 'pageSize', 'sortBy', 'sortDir', 'dateFrom', 'dateTo',
            'employeeUserId', 'parentId'])));
    }

    /** GET /modules/{module}/export — CSV of the filtered list (Phase 2 row 146: needs the role's Export right). */
    public function export(Request $request, string $module)
    {
        $engine = $this->engine($request, $module);
        if (! $engine->canExport()) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'You are not allowed to export ' . $engine->def['title'] . '.');
        }
        [$csv, $count] = $engine->exportCsv($request->only(['search', 'status', 'sortBy', 'sortDir', 'dateFrom', 'dateTo', 'employeeUserId', 'parentId']));
        \App\Api\AuditLog::record('export', $module, null, "Exported {$count} " . $engine->def['title'] . ' record(s)', [], $engine->ctx->user, $engine->ctx->companyId);
        $name = \Illuminate\Support\Str::slug($engine->def['title']) . '-' . now()->format('Y-m-d') . '.csv';

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }

    public function meta(Request $request, string $module): JsonResponse
    {
        $engine = $this->engine($request, $module);
        $engine->authorize('read');

        return response()->json($engine->meta());
    }

    public function show(Request $request, string $module, int $id): JsonResponse
    {
        $engine = $this->engine($request, $module);
        $engine->authorize('read');

        return response()->json($engine->find($id));
    }

    /** GET /modules/{module}/{id}/schedule — scheduled changes, applied changes and past versions (Phase 2). */
    public function schedule(Request $request, string $module, int $id): JsonResponse
    {
        $engine = $this->engine($request, $module);
        $engine->authorize('read');
        if (empty($engine->def['effectiveDated'])) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(404, "{$engine->def['title']} has no effective-dated changes.");
        }
        $engine->find($id); // scope + existence check

        return response()->json(\App\Api\EffectiveDating::timeline($engine, $id));
    }

    /** POST /modules/{module}/{id}/versions/{versionId}/restore — an earlier version's values become the next version (row 138). */
    public function restoreVersion(Request $request, string $module, int $id, int $versionId): JsonResponse
    {
        $engine = $this->engine($request, $module);
        $engine->authorize('update');
        \App\Api\SupportAccess::deny($engine->ctx, 'restore configuration versions');
        if (empty($engine->def['effectiveDated'])) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(404, "{$engine->def['title']} is not versioned.");
        }
        $engine->find($id); // scope + existence check
        \Illuminate\Support\Facades\DB::transaction(fn () => \App\Api\EffectiveDating::restore($engine, $id, $versionId));

        return response()->json(['message' => 'Version restored as a new version.', 'record' => $engine->find($id)]);
    }

    /** DELETE /config-changes/{id} — cancel a scheduled change before its date (Phase 2). */
    public function cancelChange(Request $request, int $id): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        \App\Api\SupportAccess::deny($ctx, 'cancel scheduled changes');
        \App\Api\EffectiveDating::cancel($id, $ctx);

        return response()->json(['message' => 'Scheduled change cancelled.']);
    }

    public function store(Request $request, string $module): JsonResponse
    {
        return response()->json($this->engine($request, $module)->create($this->payload($request)), 201);
    }

    public function update(Request $request, string $module, int $id): JsonResponse
    {
        return response()->json($this->engine($request, $module)->update($id, $this->payload($request)));
    }

    /** POST /modules/{module}/{id}/actions/{action} — row actions (reset password, approve, …). */
    public function action(Request $request, string $module, int $id, string $action): JsonResponse
    {
        return response()->json($this->engine($request, $module)->runAction($id, $action, $this->payload($request)));
    }

    public function destroy(Request $request, string $module, int $id): JsonResponse
    {
        $this->engine($request, $module)->delete($id);

        return response()->json(null, 204);
    }

    /** Flat scalar payload only; `id` is never writable. */
    private function payload(Request $request): array
    {
        // QA C1: a body that isn't a JSON object must not silently become an empty record
        $raw = trim((string) $request->getContent());
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
                throw \Illuminate\Validation\ValidationException::withMessages(['_' => 'The request body must be a JSON object.']);
            }
        }
        $data = $request->json()->all() ?: $request->all();
        unset($data['id']);

        return array_filter($data, fn ($v) => $v === null || is_scalar($v));
    }
}
