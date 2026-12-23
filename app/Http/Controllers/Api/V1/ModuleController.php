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
        $out = [];
        foreach (ModuleRegistry::keys() as $key) {
            $engine = new ModuleEngine($ctx, $key, ModuleRegistry::get($key));
            $out[$key] = [
                'title' => $engine->def['title'],
                'create' => $engine->allows('create'),
                'read' => $engine->allows('read'),
                'update' => $engine->allows('update'),
                'delete' => $engine->allows('delete'),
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
            && (! $ctx->isEmployee() || $ctx->can(\App\Api\PermissionMap::CLOCK));

        return response()->json(['modules' => $out, 'pages' => $pages]);
    }

    public function list(Request $request, string $module): JsonResponse
    {
        $engine = $this->engine($request, $module);
        $engine->authorize('read');

        return response()->json($engine->list($request->only(['search', 'status', 'page', 'pageSize', 'sortBy', 'sortDir', 'dateFrom', 'dateTo',
            'employeeUserId', 'parentId'])));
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
