<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Permission CRUD (formerly PermissionController). Permissions are global platform data,
 * so only a super admin may change them; companies assign them through roles.
 */
class PlatformPermissionsController extends Controller
{
    private function authorize(Request $request): void
    {
        if (! (new ApiContext($request->user()))->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
    }

    /** GET /platform/permissions */
    public function index(Request $request): JsonResponse
    {
        $this->authorize($request);
        $search = trim((string) $request->query('search'));

        $query = Permission::query()->withCount('roles')->orderBy('module')->orderBy('name');
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('name', 'ilike', "%{$search}%")
                ->orWhere('label', 'ilike', "%{$search}%")
                ->orWhere('module', 'ilike', "%{$search}%"));
        }

        return response()->json([
            'permissions' => $query->get()->map(fn (Permission $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'label' => $p->label ?? $p->name,
                'module' => $p->module,
                'description' => $p->description,
                'roles' => $p->roles_count,
            ]),
        ]);
    }

    /** POST /platform/permissions */
    public function store(Request $request): JsonResponse
    {
        $this->authorize($request);
        $data = $this->validatePayload($request);

        $permission = Permission::create([
            'name' => $data['name'] ?? Str::slug($data['label']),
            'label' => $data['label'],
            'module' => $data['module'],
            'description' => $data['description'] ?? null,
            'guard_name' => 'web',
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['message' => 'Permission created.', 'permission' => $this->row($permission)], 201);
    }

    /** PUT /platform/permissions/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorize($request);
        $permission = Permission::find($id);
        if (! $permission) {
            throw new NotFoundHttpException('Permission not found.');
        }
        $data = $this->validatePayload($request, $permission);

        // the key is what code and role checks reference; a label change must not silently rename it
        if (array_key_exists('name', $data) && $data['name'] !== $permission->name) {
            throw ValidationException::withMessages([
                'name' => 'The permission key cannot be renamed. Create a new permission and move roles to it instead.',
            ]);
        }

        $permission->update([
            'label' => $data['label'],
            'module' => $data['module'],
            'description' => $data['description'] ?? null,
        ]);

        return response()->json(['message' => 'Permission updated.', 'permission' => $this->row($permission->fresh())]);
    }

    /** DELETE /platform/permissions/{id} */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->authorize($request);
        $permission = Permission::find($id);
        if (! $permission) {
            throw new NotFoundHttpException('Permission not found.');
        }
        if ($permission->roles()->exists()) {
            throw ValidationException::withMessages([
                'id' => 'This permission is still granted to one or more roles. Remove it from those roles first.',
            ]);
        }

        $permission->delete();

        return response()->json(['message' => 'Permission deleted.']);
    }

    private function validatePayload(Request $request, ?Permission $permission = null): array
    {
        $data = $request->validate([
            'name' => 'nullable|string|max:100|regex:/^[a-z0-9\-]+$/',
            'label' => 'required|string|max:150',
            'module' => 'required|string|max:100',
            'description' => 'nullable|string|max:500',
        ]);
        // on update the key stays as-is unless it was explicitly supplied
        if ($permission && ! array_key_exists('name', $data)) {
            return $data;
        }

        $name = $data['name'] ?? Str::slug($data['label']);
        $exists = Permission::where('name', $name)->where('guard_name', 'web')
            ->when($permission, fn ($q) => $q->where('id', '!=', $permission->id))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['label' => "A permission named '{$name}' already exists."]);
        }
        $data['name'] = $name;

        return $data;
    }

    private function row(Permission $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'label' => $p->label ?? $p->name,
            'module' => $p->module, 'description' => $p->description,
        ];
    }
}
