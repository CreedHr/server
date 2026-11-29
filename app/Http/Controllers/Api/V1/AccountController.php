<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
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
        \App\Api\CompanyFeatures::ensureDefaultRoles($ctx->companyId); // QA M2-B1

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
            // the Employee role governs every employee login; it can't be renamed or deleted
            'employee' => \App\Api\CompanyFeatures::isEmployeeRole($role),
            'users' => DB::table('model_has_roles')->where('role_id', $role->id)->count(),
            'permissions' => $role->permissions->pluck('name')->values(),
        ];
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
                'permissions' => $items->map(fn ($p) => ['name' => $p->name, 'label' => $p->label ?: Str::headline($p->name)])->values(),
            ])->values();

        return response()->json(['groups' => $grouped]);
    }

    private function validateRole(Request $request, ApiContext $ctx, ?Role $role = null): array
    {
        $data = $request->validate([
            'label' => 'required|string|max:100',
            'description' => 'nullable|string|max:500',
            'permissions' => 'array',
            'permissions.*' => 'string',
        ]);
        $data['label'] = trim(preg_replace('/\s+/', ' ', $data['label']));
        $slug = Str::slug($data['label']);
        // QA M2-B3: reserved names are compared on the normalised label and slug, on create and update
        $reserved = ['superadmin', 'super-admin', 'company', 'company-admin', 'admin', 'owner', 'employee'];
        $unchanged = $role && strtolower((string) ($role->label ?: $role->name)) === strtolower($data['label']);
        if (! $unchanged && ($slug === '' || in_array($slug, $reserved, true) || in_array(str_replace('-', '', $slug), ['superadmin', 'companyadmin'], true))) {
            throw ValidationException::withMessages(['label' => 'That name is reserved.']);
        }
        // QA M2-B2: names are unique per company (internal spatie name is prefixed with the tenant)
        $owner = $this->roleOwner($request, $ctx, $role);
        $ownerUsers = DB::table('users')->where('id', $owner)->orWhere('created_by', $owner)->pluck('id')->all();
        $clash = Role::whereIn('created_by', $ownerUsers)
            ->where(fn ($w) => $w->whereRaw('lower(label) = ?', [strtolower($data['label'])])->orWhere('name', $slug)->orWhere('name', "c{$owner}-{$slug}"))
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
        if ($dropped) { // QA M2-B6: say which permissions can't be granted instead of dropping them
            throw ValidationException::withMessages(['permissions' => 'These permissions are unknown or not yours to grant: ' . implode(', ', array_slice($dropped, 0, 10)) . (count($dropped) > 10 ? ' …' : '')]);
        }

        return [$data, $unchanged ? $role->name : "c{$owner}-{$slug}", $allowed];
    }

    /** Company that owns a role being created/edited. QA M2-B5: the super admin must name one. */
    private function roleOwner(Request $request, ApiContext $ctx, ?Role $role): int
    {
        if ($role) {
            $creator = (int) $role->created_by;
            $type = DB::table('users')->where('id', $creator)->value('type');

            return $type === 'company' ? $creator : (int) (DB::table('users')->where('id', $creator)->value('created_by') ?: $creator);
        }
        if ($ctx->isSuperAdmin()) {
            $company = (int) $request->input('company_id');
            if (! $company || ! DB::table('users')->where('id', $company)->where('type', 'company')->exists()) {
                throw ValidationException::withMessages(['company_id' => 'Choose the company this role belongs to.']);
            }

            return $company;
        }

        return (int) $ctx->companyId;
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
        $role->guard_name = 'web';
        $role->created_by = $ctx->isSuperAdmin() ? $this->roleOwner($request, $ctx, null) : $ctx->user->id;
        $role->save();
        $role->syncPermissions($allowed);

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
        if (\App\Api\CompanyFeatures::isEmployeeRole($role)
            && strtolower(trim((string) $request->input('label'))) !== strtolower((string) ($role->label ?: 'Employee'))) {
            throw ValidationException::withMessages(['label' => 'The Employee role cannot be renamed. You can change its permissions.']);
        }
        [$data, $slug, $allowed] = $this->validateRole($request, $ctx, $role);
        $oldName = $role->name;
        $role->name = $slug;
        $role->label = $data['label'];
        $role->description = $data['description'] ?? null;
        $role->save();
        $role->syncPermissions($allowed);
        if ($oldName !== $slug) { // users carry their role name in users.type
            $ids = DB::table('model_has_roles')->where('role_id', $role->id)->pluck('model_id');
            DB::table('users')->whereIn('id', $ids)->where('type', $oldName)->update(['type' => $slug]);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json($this->roleJson($role->fresh('permissions')));
    }

    public function destroyRole(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->assertAdmin($ctx, 'delete-roles');
        $role = $this->rolesQuery($ctx)->findOrFail($id);
        $this->assertNotAbove($ctx, $role);
        if (in_array($role->name, self::SYSTEM_ROLES, true) || \App\Api\CompanyFeatures::isEmployeeRole($role)) {
            throw ValidationException::withMessages(['_' => 'This role is required by the system and cannot be deleted.']);
        }
        if (DB::table('model_has_roles')->where('role_id', $role->id)->exists()) {
            throw ValidationException::withMessages(['_' => 'Users still have this role. Give them another role first.']);
        }
        $role->delete();

        return response()->json(null, 204);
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
        // trial_day stays set after a paid upgrade clears the trial flags (Billing::assign), so it marks "trial used"
        if ($company->is_trial === 'on' || $company->is_trial === '1' || $company->trial_expire_date || (int) $company->trial_day > 0) {
            throw ValidationException::withMessages(['plan' => 'Your company has already used its free trial.']);
        }
        $current = $company->plan_id ? DB::table('plans')->find($company->plan_id) : null;
        if ($current && ! \App\Api\Billing::isFree($current) && ! \App\Api\Billing::expired($company)) { // QA M1-B8
            throw ValidationException::withMessages(['plan' => 'You are already on a paid plan.']);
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
        if ($ctx->isEmployee()) {
            $q->where('employee_id', $ctx->user->id);
        } elseif (! $ctx->isSuperAdmin()) {
            $q->whereIn('created_by', $ctx->companyUserIds);
        }
        $payslip = $q->firstOrFail();
        if (! $payslip->file_path || ! Storage::disk('public')->exists($payslip->file_path)) {
            $payslip->generatePDF();
        }
        if ($ctx->isEmployee()) {
            $payslip->markAsDownloaded();
        }

        return Storage::disk('public')->download($payslip->file_path, 'payslip-' . $payslip->payslip_number . '.pdf');
    }
}
