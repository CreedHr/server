<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\AccessScope;
use App\Api\ApiContext;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Api\OrgSetup;
use App\Api\SchemaCache;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Organization Setup:
 *   GET /organization/overview         every company master the caller can read, with counts, plus a
 *                                      setup checklist (statutory details, structure, reporting lines)
 *   GET /organization/chart?view=people|positions
 *                                      reporting hierarchy (reporting + functional manager) or the
 *                                      position hierarchy with holders and vacancies
 *
 * Tenant-isolated through ModuleEngine scopes; HR / managers with a branch, department or own-records
 * scope only see people inside it. Employees may view the people chart (names and job titles only).
 */
class OrganizationController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        $ctx = new ApiContext($request->user());
        if (! $ctx->companyId || $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'The organization structure belongs to a company account.');
        }
        if (! OrgSetup::ready()) {
            throw new HttpException(503, 'Organization setup is not installed yet. Run the database migrations.');
        }

        return $ctx;
    }

    private function engine(ApiContext $ctx, string $key): ModuleEngine
    {
        return new ModuleEngine($ctx, $key, ModuleRegistry::get($key));
    }

    public function overview(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if ($ctx->isEmployee()) {
            throw new HttpException(403, 'Organization setup is for administrators.');
        }
        $masters = [];
        foreach (OrgSetup::MASTERS as $key) {
            $engine = $this->engine($ctx, $key);
            if (! $engine->allows('read')) {
                continue;
            }
            $q = $engine->baseQuery();
            $masters[] = [
                'key' => $key,
                'title' => $engine->def['title'],
                'total' => (clone $q)->count(),
                'active' => SchemaCache::hasColumn($engine->def['table'], 'status') ? (clone $q)->where('t.status', 'active')->count() : null,
                'create' => $engine->allows('create'),
            ];
        }

        $checks = [];
        $employees = $this->engine($ctx, 'employees');
        if ($employees->allows('read')) {
            $q = $employees->baseQuery();
            $total = (clone $q)->count();
            $checks[] = ['key' => 'manager', 'label' => 'Employees with a reporting manager', 'done' => $total - (clone $q)->whereNull('t.reporting_manager_id')->count(), 'total' => $total];
            $checks[] = ['key' => 'position', 'label' => 'Employees mapped to a position', 'done' => $total - (clone $q)->whereNull('t.position_id')->count(), 'total' => $total];
        }
        if ($this->engine($ctx, 'legalEntities')->allows('read')) {
            $entities = $this->engine($ctx, 'legalEntities')->baseQuery();
            $total = (clone $entities)->count();
            $checks[] = ['key' => 'statutory', 'label' => 'Legal entities with PAN and TAN', 'done' => (clone $entities)->whereNotNull('t.pan')->whereNotNull('t.tan')->count(), 'total' => $total];
        }
        if ($this->engine($ctx, 'branches')->allows('read')) {
            $branches = $this->engine($ctx, 'branches')->baseQuery();
            $checks[] = ['key' => 'branchState', 'label' => 'Branches with a state (needed for PT / LWF)', 'done' => (clone $branches)->whereNotNull('t.state')->count(), 'total' => (clone $branches)->count()];
        }
        if ($this->engine($ctx, 'positions')->allows('read')) {
            $positions = $this->engine($ctx, 'positions')->baseQuery()->where('t.status', 'active');
            $vacancies = (int) (clone $positions)->selectRaw('coalesce(sum(greatest(t.headcount - (select count(*) from employees x where x.position_id = t.id), 0)), 0) as v')->value('v');
            $checks[] = ['key' => 'vacancies', 'label' => 'Open vacancies in active positions', 'done' => $vacancies, 'total' => null];
        }

        return response()->json(['masters' => $masters, 'checks' => $checks]);
    }

    public function chart(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if (! $ctx->isEmployee() && ! $ctx->can(\App\Api\PermissionMap::PAGES['orgChart'])) {
            throw new HttpException(403, 'You are not allowed to view the organization chart.');
        }

        return response()->json($request->query('view') === 'positions' ? $this->positionChart($ctx) : $this->peopleChart($ctx));
    }

    private function peopleChart(ApiContext $ctx): array
    {
        $q = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('designations as d', 'd.id', '=', 'e.designation_id')
            ->leftJoin('departments as dp', 'dp.id', '=', 'e.department_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->whereIn('e.created_by', $ctx->companyUserIds)
            ->where('u.status', '!=', 'inactive');
        if (($allowed = AccessScope::allowedUserIds($ctx)) !== null) {
            $q->whereIn('u.id', $allowed ?: [0]);
        }
        $rows = $q->orderBy('u.name')->limit(3000)->get([
            'u.id', 'u.name', 'e.employee_id as code', 'd.name as designation', 'dp.name as department', 'b.name as branch',
            'e.reporting_manager_id as managerId', 'e.functional_manager_id as functionalManagerId',
        ]);

        $nodes = [];
        foreach ($rows as $r) {
            $nodes[(int) $r->id] = [
                'id' => (int) $r->id, 'name' => $r->name, 'code' => $r->code, 'designation' => $r->designation,
                'department' => $r->department, 'branch' => $r->branch,
                'managerId' => $r->managerId ? (int) $r->managerId : null,
                'functionalManagerId' => $r->functionalManagerId ? (int) $r->functionalManagerId : null,
            ];
        }
        // managers without an employee profile (e.g. the company owner) still appear as top nodes
        $missing = array_diff(array_unique(array_filter(array_column($nodes, 'managerId'))), array_keys($nodes));
        if ($missing) {
            foreach (DB::table('users')->whereIn('id', $missing)->whereIn('id', $ctx->companyUserIds)->get(['id', 'name']) as $u) {
                $nodes[(int) $u->id] = ['id' => (int) $u->id, 'name' => $u->name, 'code' => null, 'designation' => null,
                    'department' => null, 'branch' => null, 'managerId' => null, 'functionalManagerId' => null];
            }
        }
        // a manager outside the caller's scope: show the person as a root instead of a dangling link
        foreach ($nodes as $id => $node) {
            if ($node['managerId'] && ! isset($nodes[$node['managerId']])) {
                $nodes[$id]['managerId'] = null;
            }
        }

        return ['view' => 'people', 'nodes' => array_values($nodes)];
    }

    private function positionChart(ApiContext $ctx): array
    {
        $engine = $this->engine($ctx, 'positions');
        if (! $engine->allows('read')) {
            throw new HttpException(403, 'You are not allowed to view positions.');
        }
        $rows = $engine->baseQuery()
            ->leftJoin('departments as dp', 'dp.id', '=', 't.department_id')
            ->leftJoin('designations as d', 'd.id', '=', 't.designation_id')
            ->orderBy('t.name')->limit(3000)
            ->get(['t.id', 't.name', 't.code', 't.headcount', 't.status', 't.reports_to_id', 'dp.name as department', 'd.name as designation']);
        $holders = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')
            ->whereIn('e.position_id', $rows->pluck('id')->all() ?: [0])
            ->orderBy('u.name')->get(['e.position_id', 'u.name'])->groupBy('position_id');

        $ids = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();
        $nodes = $rows->map(function ($r) use ($holders, $ids) {
            $names = ($holders[$r->id] ?? collect())->pluck('name')->all();

            return [
                'id' => (int) $r->id, 'name' => $r->name, 'code' => $r->code, 'department' => $r->department,
                'designation' => $r->designation, 'status' => ucfirst($r->status), 'headcount' => (int) $r->headcount,
                'holders' => $names, 'vacancies' => max(0, (int) $r->headcount - count($names)),
                'managerId' => $r->reports_to_id && in_array((int) $r->reports_to_id, $ids, true) ? (int) $r->reports_to_id : null,
            ];
        })->values()->all();

        return ['view' => 'positions', 'nodes' => $nodes];
    }
}
