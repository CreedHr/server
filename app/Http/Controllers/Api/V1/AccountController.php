<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\FieldAccess;
use App\Api\FormConfig;
use App\Api\ModuleRegistry;
use App\Http\Controllers\Controller;
use App\Models\Payslip;
use App\Models\ReferralSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Company account features of the old HRMS:
 *   Roles & permissions  GET/POST /roles, PUT/DELETE /roles/{id}, GET /roles/permissions
 *   Profile              GET/PUT /profile, POST /profile/avatar (multipart `avatar`)
 *   Referral program     GET /referral/summary (company: code, link, earnings, balance)
 *   Plans                POST /plans/trial { plan }
 *   Payslips             GET /payslips/{id}/download (PDF; employees only their own)
 */
class AccountController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        return new ApiContext($request->user());
    }

    // ------------------------------------------------------------------ roles & permissions

    private const SYSTEM_ROLES = ['superadmin', 'company'];

    /** Roles every company has; their internal name never changes (users.type, TenantRoles::find). */
    private const BUILT_IN_ROLES = ['employee', 'hr', 'manager'];

    /** Names a new or renamed role can't take, compared without spaces / punctuation, case-insensitive. */
    private const RESERVED_ROLE_NAMES = ['superadmin', 'company', 'companyadmin', 'admin', 'owner', 'employee', 'hr', 'manager'];

    /** Permission modules a tier may grant (config/role-permissions.php, like the old RoleController). */
    private function allowedPermissions(ApiContext $ctx): \Illuminate\Database\Eloquent\Builder
    {
        $q = Permission::query();
        if ($ctx->isSuperAdmin()) {
            return $q;
        }
        $modules = config('role-permissions.' . $ctx->user->type, config('role-permissions.company', []));
        $q->whereIn('module', $modules);
        if ($ctx->isStaff()) { // HR / Manager can only grant what they hold themselves
            $own = $ctx->user->getAllPermissions()->pluck('name')->all();
            $q->whereIn('name', $own);
        }

        return $q->where(fn ($w) => $w->where('module', '!=', 'settings')
            ->orWhereIn('name', ['manage-email-settings', 'manage-system-settings', 'manage-brand-settings']));
    }

    private function rolesQuery(ApiContext $ctx)
    {
        $q = Role::query()->with('permissions:id,name');
        if ($ctx->isSuperAdmin()) {
            return $q;
        }

        return $q->whereIn('created_by', $ctx->companyUserIds)->whereNotIn('name', self::SYSTEM_ROLES);
    }

    /** Company owner / super admin always; HR, Manager & custom roles need the role permission. */
    private function assertAdmin(ApiContext $ctx, string|array $permission): void
    {
        if ($ctx->isSuperAdmin() || $ctx->tier === 'company') {
            return;
        }
        if (! $ctx->isStaff() || ! $ctx->can($permission)) {
            throw new HttpException(403, 'You are not allowed to manage roles.');
        }
    }

    /** Staff can't touch a role that holds permissions they don't have. */
    private function assertNotAbove(ApiContext $ctx, Role $role): void
    {
        if ($ctx->isStaff() && $role->permissions->pluck('name')->contains(fn ($p) => ! $ctx->can($p))) {
            throw new HttpException(403, 'This role has permissions you do not have, so you cannot change it.');
        }
    }

    private function roleJson(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'label' => $role->label ?: Str::headline($role->name),
            'description' => $role->description,
            'system' => in_array($role->name, self::SYSTEM_ROLES, true),
            'users' => DB::table('model_has_roles')->where('role_id', $role->id)->count(),
            'permissions' => $role->permissions->pluck('name')->values(),
            // Phase 2 row 146: data access level of the role (users can override it on the Users page)
            'accessLevel' => \App\Api\AccessScope::LEVELS[$role->access_scope ?? 'company'] ?? 'Company',
            'accessTargets' => \App\Api\AccessScope::roleReady() && isset(\App\Api\AccessScope::TARGETS[$role->access_scope ?? ''])
                ? \App\Api\AccessScope::names((string) $role->access_scope, $role->access_scope === 'location'
                    ? array_values(array_filter((array) json_decode((string) $role->access_values, true)))
                    : \App\Api\AccessScope::ids($role->access_values)) : [],
        ];
    }

    private function accessValues(array $access): array
    {
        return $access[0] === 'location' ? array_values(array_filter((array) json_decode((string) $access[1], true))) : \App\Api\AccessScope::ids($access[1]);
    }

    public function roles(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->assertAdmin($ctx, ['manage-roles', 'view-roles']);

        return response()->json(['roles' => $this->rolesQuery($ctx)->orderBy('id')->get()->map(fn ($r) => $this->roleJson($r))]);
    }

    public function permissions(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->assertAdmin($ctx, ['manage-roles', 'view-roles']);
        $grouped = $this->allowedPermissions($ctx)->orderBy('module')->orderBy('id')->get(['name', 'module', 'label'])
            ->groupBy('module')
            ->map(fn ($items, $module) => [
                'module' => $module,
                'label' => Str::headline(str_replace(['-', '_'], ' ', (string) $module)),
                'permissions' => $items->map(fn ($p) => ['name' => $p->name, 'label' => $p->label ?: Str::headline($p->name),
                    // Phase 2 row 146: View / Add / Edit / Delete / Approve / Reject / Export column, null = other action
                    'column' => \App\Api\RoleAccess::column($p->name)])->values(),
            ])->values();
        $levels = [];
        foreach (\App\Api\AccessScope::LEVELS as $key => $label) {
            $target = \App\Api\AccessScope::TARGETS[$key] ?? null;
            $levels[] = ['key' => $key, 'label' => $label, 'target' => $target ? $target[1] : null,
                'options' => $target && ! $ctx->isSuperAdmin() ? \App\Api\AccessScope::options($ctx, $key) : []];
        }

        return response()->json(['groups' => $grouped, 'columns' => \App\Api\RoleAccess::COLUMNS,
            'levels' => \App\Api\AccessScope::roleReady() ? $levels : []]);
    }

    private function validateRole(Request $request, ApiContext $ctx, ?Role $role = null): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:100', 'not_regex:/,/'],
            'description' => 'nullable|string|max:500',
            'permissions' => 'array',
            'permissions.*' => 'string',
            'accessLevel' => 'nullable|string|max:40',
            'accessTargets' => 'nullable',
        ]);
        // Phase 2 row 146: the role's data access level (company, legal entity, business unit, branch, …)
        $data['access'] = null;
        if (\App\Api\AccessScope::roleReady() && array_key_exists('accessLevel', $data)) {
            [$level, $values] = \App\Api\AccessScope::parse($ctx, $data['accessLevel'], $request->input('accessTargets', []), 'accessLevel', false);
            $data['access'] = [$level === 'company' ? null : $level, $values ? json_encode(array_values($values)) : null];
        }
        // Phase 2 bug fix (2026-12-23): one space between words, so "Super  Admin" can't slip past
        $data['label'] = trim((string) preg_replace('/\s+/u', ' ', $data['label']));
        $norm = fn (?string $s) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $s)));
        $builtIn = $role && in_array($role->name, self::BUILT_IN_ROLES, true);
        // keeping a role's current name is never "reserved" (this blocked every save of HR / Manager / Employee)
        $unchanged = $role && $norm($data['label']) === $norm($role->label ?: $role->name);
        if ($builtIn && $role->name === 'employee' && ! $unchanged) {
            throw ValidationException::withMessages(['label' => 'The Employee role cannot be renamed. You can change its permissions.']);
        }
        if (! $unchanged) {
            // compare without spaces / punctuation: "Super-Admin", "super  admin", "HR" are all reserved
            $squashed = preg_replace('/[^a-z0-9]/', '', $norm($data['label']));
            if (in_array($squashed, self::RESERVED_ROLE_NAMES, true)) {
                throw ValidationException::withMessages(['label' => 'That name is reserved.']);
            }
        }
        // built-in roles keep their internal name: users.type and role look-ups depend on it
        $slug = $builtIn ? $role->name : Str::slug($data['label']);
        // role names are unique inside a tenant, not across the whole platform
        $clash = Role::where('name', $slug)->where('guard_name', 'web')
            ->when(! $ctx->isSuperAdmin(), fn ($q) => $q->where('created_by', $ctx->user->id))
            ->when($role, fn ($q) => $q->where('id', '!=', $role->id))->exists();
        if ($clash) {
            throw ValidationException::withMessages(['label' => "A role named '{$data['label']}' already exists."]);
        }
        $requested = array_values(array_unique($data['permissions'] ?? []));
        $allowed = $this->allowedPermissions($ctx)->whereIn('name', $requested)->pluck('name')->all();
        // permissions the role already holds may be kept (seeded roles carry some that aren't grantable now)
        $kept = $role ? array_values(array_intersect($requested, $role->permissions->pluck('name')->all())) : [];
        $allowed = array_values(array_unique(array_merge($allowed, $kept)));
        $dropped = array_values(array_diff($requested, $allowed));
        if ($dropped) {
            throw ValidationException::withMessages([
                'permissions' => 'These permissions are not available to you: ' . implode(', ', $dropped) . '.',
            ]);
        }

        return [$data, $slug, $allowed];
    }

    public function storeRole(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->assertAdmin($ctx, 'create-roles');
        [$data, $slug, $allowed] = $this->validateRole($request, $ctx);
        $role = new Role();
        $role->name = $slug;
        $role->label = $data['label'];
        $role->description = $data['description'] ?? null;
        if ($data['access'] !== null) {
            [$role->access_scope, $role->access_values] = $data['access'];
        }
        $role->guard_name = 'web';
        $role->created_by = $ctx->user->id;
        $role->save();
        $role->syncPermissions($allowed);
        AuditLog::record('created', 'roles', $role->id, "Created role {$role->label}", ['permissions' => [null, implode(', ', $allowed)]]);

        return response()->json($this->roleJson($role->fresh('permissions')), 201);
    }

    public function updateRole(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->assertAdmin($ctx, 'edit-roles');
        $role = $this->rolesQuery($ctx)->findOrFail($id);
        if (in_array($role->name, self::SYSTEM_ROLES, true)) {
            throw ValidationException::withMessages(['label' => 'System roles cannot be changed.']);
        }
        $this->assertNotAbove($ctx, $role);
        [$data, $slug, $allowed] = $this->validateRole($request, $ctx, $role);
        $oldName = $role->name;
        $oldPermissions = $role->permissions->pluck('name')->all();
        $oldAccess = \App\Api\AccessScope::roleReady() ? [$role->access_scope, $role->access_values] : null;
        $role->name = $slug;
        $role->label = $data['label'];
        $role->description = $data['description'] ?? null;
        if ($data['access'] !== null) {
            [$role->access_scope, $role->access_values] = $data['access'];
        }
        $role->save();
        $role->syncPermissions($allowed);
        \App\Api\AccessScope::flush();
        if ($oldName !== $slug) { // users carry their role name in users.type
            $ids = DB::table('model_has_roles')->where('role_id', $role->id)->pluck('model_id');
            DB::table('users')->whereIn('id', $ids)->where('type', $oldName)->update(['type' => $slug]);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $added = array_values(array_diff($allowed, $oldPermissions));
        $removed = array_values(array_diff($oldPermissions, $allowed));
        AuditLog::record('updated', 'roles', $role->id, "Updated role {$role->label}", array_filter([
            'name' => $oldName !== $slug ? [$oldName, $slug] : null,
            'permissionsAdded' => $added ? [null, implode(', ', $added)] : null,
            'permissionsRemoved' => $removed ? [implode(', ', $removed), null] : null,
            'accessLevel' => $oldAccess !== null && $oldAccess !== [$role->access_scope, $role->access_values]
                ? [\App\Api\AccessScope::describe($oldAccess[0] ?? 'company', $this->accessValues($oldAccess)), \App\Api\AccessScope::describe($role->access_scope ?? 'company', $this->accessValues([$role->access_scope, $role->access_values]))] : null,
        ]));

        return response()->json($this->roleJson($role->fresh('permissions')));
    }

    public function destroyRole(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->assertAdmin($ctx, 'delete-roles');
        $role = $this->rolesQuery($ctx)->findOrFail($id);
        $this->assertNotAbove($ctx, $role);
        if (in_array($role->name, array_merge(self::SYSTEM_ROLES, ['employee']), true)) {
            throw ValidationException::withMessages(['_' => 'This role is required by the system and cannot be deleted.']);
        }
        if (DB::table('model_has_roles')->where('role_id', $role->id)->exists()) {
            throw ValidationException::withMessages(['_' => 'Users still have this role. Give them another role first.']);
        }
        $label = $role->label ?: $role->name;
        $role->delete();
        AuditLog::record('deleted', 'roles', $id, "Deleted role {$label}");

        return response()->json(null, 204);
    }

    // ------------------------------------------------------------------ field-level access

    /** Modules whose fields can be restricted per role: key => title + fields (built-in + custom). */
    private function fieldCatalog(ApiContext $ctx): array
    {
        $out = [];
        foreach (FormConfig::modules() as $key => $title) {
            $def = ModuleRegistry::get($key);
            $fields = [];
            $labels = $def['formConfig']['labels'] ?? [];
            foreach ($def['fields'] as $field => $spec) {
                if (($spec['kind'] ?? '') === 'none') {
                    continue;
                }
                $fields[] = ['key' => $field, 'label' => $labels[$field] ?? Str::headline($field)];
            }
            $fields[] = ['key' => 'status', 'label' => 'Status'];
            foreach (FormConfig::customFields($ctx->companyId, $key, false) as $custom) {
                $fields[] = ['key' => $custom['key'], 'label' => $custom['label'] . ' (custom)'];
            }
            $out[] = ['module' => $key, 'title' => $title, 'fields' => $fields];
        }

        return $out;
    }

    /** GET /roles/{id}/field-access → { modules: [{module,title,fields}], access: {module: {field: read|hidden}} } */
    public function fieldAccess(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->assertAdmin($ctx, ['manage-roles', 'view-roles']);
        $role = $this->rolesQuery($ctx)->findOrFail($id);

        return response()->json(['modules' => $this->fieldCatalog($ctx), 'access' => (object) FieldAccess::forRole($role->id)]);
    }

    /** PUT /roles/{id}/field-access { module, fields: {field: edit|read|hidden} } */
    public function saveFieldAccess(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->assertAdmin($ctx, 'edit-roles');
        $role = $this->rolesQuery($ctx)->findOrFail($id);
        if (in_array($role->name, self::SYSTEM_ROLES, true)) {
            throw ValidationException::withMessages(['module' => 'System roles always have full access.']);
        }
        $this->assertNotAbove($ctx, $role);
        $data = $request->validate([
            'module' => 'required|string|max:60',
            'fields' => 'present|array',
            'fields.*' => 'in:edit,read,hidden',
        ]);
        $catalog = collect($this->fieldCatalog($ctx))->firstWhere('module', $data['module']);
        if (! $catalog) {
            throw ValidationException::withMessages(['module' => 'Field access cannot be configured for this module.']);
        }
        $known = array_column($catalog['fields'], 'key');
        $unknown = array_diff(array_keys($data['fields']), $known);
        if ($unknown) {
            throw ValidationException::withMessages(['fields' => 'Unknown fields: ' . implode(', ', $unknown) . '.']);
        }
        $before = FieldAccess::forRole($role->id)[$data['module']] ?? [];
        FieldAccess::saveForRole($role->id, (int) ($ctx->companyId ?? $role->created_by), $data['module'], $data['fields']);
        $after = FieldAccess::forRole($role->id)[$data['module']] ?? [];
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $field) {
            if (($before[$field] ?? 'edit') !== ($after[$field] ?? 'edit')) {
                $changes[$field] = [$before[$field] ?? 'edit', $after[$field] ?? 'edit'];
            }
        }
        if ($changes) {
            AuditLog::record('field_access', 'roles', $role->id, "Changed field access of role {$role->label} on {$catalog['title']}", $changes);
        }

        return response()->json(['access' => (object) FieldAccess::forRole($role->id)]);
    }

    // ------------------------------------------------------------------ profile

    public function profile(Request $request): JsonResponse
    {
        $u = $request->user();

        return response()->json([
            'name' => $u->name, 'email' => $u->email, 'lang' => $u->lang ?? 'en',
            'avatar' => $u->avatar ? (str_starts_with($u->avatar, 'http') ? $u->avatar : url('storage/' . ltrim($u->avatar, '/'))) : null,
            'type' => $u->type, 'created' => optional($u->created_at)->toDateString(),
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        \App\Api\SupportAccess::deny(new ApiContext($request->user()), 'change the account profile');
        $u = $request->user();
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'lang' => 'nullable|string|max:10',
        ]);
        if (DB::table('users')->whereRaw('lower(email) = lower(?)', [$data['email']])->where('id', '!=', $u->id)->exists()) {
            throw ValidationException::withMessages(['email' => 'This email is already used by another account.']);
        }
        if (strtolower($u->email) !== strtolower($data['email'])) {
            $u->email_verified_at = null;
        }
        $u->fill(array_filter($data, fn ($v) => $v !== null))->save();

        return $this->profile($request);
    }

    public function avatar(Request $request): JsonResponse
    {
        \App\Api\SupportAccess::deny(new ApiContext($request->user()), 'change the account profile');
        $request->validate(['avatar' => 'required|image|mimes:jpg,jpeg,png,webp,gif|max:2048']);
        $u = $request->user();
        if ($u->avatar && ! str_starts_with($u->avatar, 'http') && Storage::disk('public')->exists($u->avatar)) {
            Storage::disk('public')->delete($u->avatar);
        }
        $u->avatar = $request->file('avatar')->store('avatars', 'public');
        $u->save();

        return $this->profile($request);
    }

    // ------------------------------------------------------------------ referral (company side)

    /** DELETE /profile — closes the caller's own account (password confirmation required). */
    public function deleteProfile(Request $request): JsonResponse
    {
        \App\Api\SupportAccess::deny(new ApiContext($request->user()), 'change the account profile');
        $data = $request->validate(['password' => 'required|string']);
        $user = $request->user();
        if (! \Illuminate\Support\Facades\Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'That password is incorrect.']);
        }
        if ($user->type === 'company') {
            throw ValidationException::withMessages([
                'password' => 'A company owner cannot close the account here. Transfer the company to another administrator or contact support.',
            ]);
        }
        if ($user->type === 'superadmin') {
            throw ValidationException::withMessages(['password' => 'The super admin account cannot be deleted through the API.']);
        }

        $userId = $user->id;
        $user->tokens()->delete();
        DB::table('employees')->where('user_id', $userId)->delete();
        $user->delete();

        return response()->json(['ok' => true, 'message' => 'Your account has been closed.']);
    }

    public function referralSummary(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if ($ctx->tier !== 'company' && ! ($ctx->isStaff() && $ctx->can(['manage-referral', 'manage-payout-referral']))) {
            throw new HttpException(403, 'The referral program is for company accounts.');
        }
        $company = DB::table('users')->find($ctx->companyId);
        if (! $company->referral_code) { // same format the User model generates
            $code = 'REF' . str_pad((string) $company->id, 6, '0', STR_PAD_LEFT);
            DB::table('users')->where('id', $company->id)->update(['referral_code' => $code]);
            $company->referral_code = $code;
        }
        $settings = ReferralSetting::current();
        $earned = (float) DB::table('referrals')->where('company_id', $company->id)->sum('amount');
        $paid = (float) DB::table('payout_requests')->where('company_id', $company->id)->where('status', 'approved')->sum('amount');
        $pending = (float) DB::table('payout_requests')->where('company_id', $company->id)->where('status', 'pending')->sum('amount');

        return response()->json([
            'enabled' => (bool) $settings->is_enabled,
            'code' => $company->referral_code,
            'link' => rtrim((string) env('FRONTEND_URL', config('app.url')), '/') . '/register?ref=' . $company->referral_code,
            'commission' => (float) $settings->commission_percentage,
            'threshold' => (float) $settings->threshold_amount,
            'guidelines' => $settings->guidelines,
            'referredCompanies' => DB::table('users')->where('used_referral_code', $company->referral_code)->count(),
            'earned' => $earned,
            'paid' => $paid,
            'pending' => $pending,
            'balance' => $earned - $paid - $pending,
        ]);
    }

    // ------------------------------------------------------------------ plan trial

    public function startTrial(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if ($ctx->tier !== 'company' && ! ($ctx->isStaff() && $ctx->can('trial-plans'))) {
            throw new HttpException(403, 'Only the company owner can start a trial.');
        }
        $data = $request->validate(['plan' => 'required|string']);
        $plan = DB::table('plans')->whereRaw('lower(name) = lower(?)', [$data['plan']])->first();
        $company = DB::table('users')->find($ctx->companyId);
        if (! $plan || $plan->is_trial !== 'on' || (int) $plan->trial_day <= 0) {
            throw ValidationException::withMessages(['plan' => 'This plan has no free trial.']);
        }
        if ($company->is_trial === 'on' || $company->is_trial === '1' || $company->trial_expire_date) {
            throw ValidationException::withMessages(['plan' => 'Your company has already used its free trial.']);
        }
        DB::table('users')->where('id', $company->id)->update([
            'plan_id' => $plan->id, 'is_trial' => 'on', 'trial_day' => $plan->trial_day, 'plan_is_active' => 1,
            'trial_expire_date' => now()->addDays((int) $plan->trial_day)->toDateString(),
            'plan_expire_date' => now()->addDays((int) $plan->trial_day)->toDateString(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => "{$plan->trial_day}-day {$plan->name} trial started"]);
    }

    // ------------------------------------------------------------------ payslip PDF

    public function payslip(Request $request, int $id)
    {
        $ctx = $this->ctx($request);
        $q = Payslip::query()->where('id', $id);
        if ($ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Payslips belong to the client. The platform cannot open them.');
        }
        \App\Api\SupportAccess::deny($ctx, 'download payslips');
        if ($ctx->isEmployee()) {
            $q->where('employee_id', $ctx->user->id);
        } else {
            $q->whereIn('created_by', $ctx->companyUserIds);
        }
        $payslip = $q->firstOrFail();
        if ($payslip->file_path && ! Storage::disk('local')->exists($payslip->file_path) && Storage::disk('public')->exists($payslip->file_path)) {
            // older payslips were written to the public disk: move them out of the web root
            Storage::disk('local')->put($payslip->file_path, Storage::disk('public')->get($payslip->file_path));
            Storage::disk('public')->delete($payslip->file_path);
        }
        if (! $payslip->file_path || ! Storage::disk('local')->exists($payslip->file_path)) {
            $payslip->generatePDF();
        }
        if ($ctx->isEmployee()) {
            $payslip->markAsDownloaded();
        }

        return Storage::disk('local')->download($payslip->file_path, 'payslip-' . $payslip->payslip_number . '.pdf');
    }
}
