<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\FormConfig;
use App\Api\ModuleRegistry;
use App\Api\PasswordPolicy;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * User Management configuration, all per company:
 *   Form fields      GET /config/forms, GET /config/forms/{module},
 *                    POST /config/forms/{module}/fields, PUT|DELETE /config/forms/{module}/fields/{key}
 *   Security policy  GET|PUT /config/security   (password rules, failed-login limit)
 *   Audit trail      GET /audit-logs            ?search&event&module&userId&dateFrom&dateTo&page&pageSize
 *
 * Company owners always pass; HR / custom roles need manage-form-fields, manage-security-settings
 * or view-audit-logs. The super admin sees the platform-wide audit trail only.
 */
class UserAdminController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        return new ApiContext($request->user());
    }

    private function assertCompanyAdmin(ApiContext $ctx, string $permission): int
    {
        if (! $ctx->companyId || $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'This setting belongs to a company account.');
        }
        if ($ctx->tier !== 'company' && ! ($ctx->isStaff() && $ctx->can($permission))) {
            throw new HttpException(403, 'You are not allowed to change this setting.');
        }

        return $ctx->companyId;
    }

    private function moduleDef(string $module): array
    {
        $def = ModuleRegistry::get($module);
        if (! FormConfig::enabled($def)) {
            throw new HttpException(404, 'This form cannot be configured.');
        }

        return $def;
    }

    // ------------------------------------------------------------------ form fields

    public function forms(Request $request): JsonResponse
    {
        $this->assertCompanyAdmin($this->ctx($request), 'manage-form-fields');

        return response()->json([
            'modules' => collect(FormConfig::modules())->map(fn ($title, $key) => ['key' => $key, 'title' => $title])->values(),
            'types' => FormConfig::TYPES,
        ]);
    }

    public function form(Request $request, string $module): JsonResponse
    {
        $companyId = $this->assertCompanyAdmin($this->ctx($request), 'manage-form-fields');
        $def = $this->moduleDef($module);

        return response()->json(['module' => $module, 'title' => $def['title'], 'fields' => FormConfig::describe($companyId, $module, $def)]);
    }

    public function storeField(Request $request, string $module): JsonResponse
    {
        $ctx = $this->ctx($request);
        $companyId = $this->assertCompanyAdmin($ctx, 'manage-form-fields');
        $def = $this->moduleDef($module);
        $count = DB::table('form_fields')->where('company_id', $companyId)->where('module', $module)->where('is_custom', true)->whereNull('deleted_at')->count();
        if ($count >= 100) {
            throw ValidationException::withMessages(['label' => 'A form can have at most 100 custom fields.']);
        }
        $row = FormConfig::validateDefinition($request->all(), true);
        $key = FormConfig::newKey($companyId, $module, $row['label']);
        $row += [
            'company_id' => $companyId, 'module' => $module, 'field_key' => $key, 'is_custom' => true,
            'sort_order' => ($row['sort_order'] ?? null) ?? ($count + 1) * 10,
            'created_by' => $ctx->user->id, 'updated_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('form_fields')->insert($row);
        FormConfig::flush();
        AuditLog::record('form_field_created', $module, $key, "Added custom field '{$row['label']}' to the {$def['title']} form",
            ['type' => [null, $row['type']], 'required' => [null, ! empty($row['is_required']) ? 'Yes' : 'No']], $ctx->user, $companyId);

        return response()->json(['fields' => FormConfig::describe($companyId, $module, $def)], 201);
    }

    public function updateField(Request $request, string $module, string $key): JsonResponse
    {
        $ctx = $this->ctx($request);
        $companyId = $this->assertCompanyAdmin($ctx, 'manage-form-fields');
        $def = $this->moduleDef($module);
        $builtIns = FormConfig::builtIns($def);
        $existing = DB::table('form_fields')->where('company_id', $companyId)->where('module', $module)
            ->where('field_key', $key)->whereNull('deleted_at')->first();
        $before = collect(FormConfig::describe($companyId, $module, $def))->firstWhere('key', $key);

        if (isset($builtIns[$key])) {
            // built-in: label / required / enabled only; locked fields stay required + enabled
            $data = $request->validate(['label' => 'nullable|string|max:120', 'required' => 'boolean', 'active' => 'boolean']);
            if ($builtIns[$key]['locked'] && ((array_key_exists('required', $data) && ! $data['required']) || (array_key_exists('active', $data) && ! $data['active']))) {
                throw ValidationException::withMessages(['required' => "{$builtIns[$key]['label']} is always required and cannot be disabled."]);
            }
            $row = [
                'label' => array_key_exists('label', $data) ? (trim((string) $data['label']) ?: null) : ($existing->label ?? null),
                'is_required' => $data['required'] ?? (bool) ($existing->is_required ?? ($before['required'] ?? false)),
                'is_active' => $data['active'] ?? (bool) ($existing->is_active ?? true),
                'type' => 'built-in', 'is_custom' => false, 'updated_by' => $ctx->user->id, 'updated_at' => now(),
            ];
            if ($existing) {
                DB::table('form_fields')->where('id', $existing->id)->update($row);
            } else {
                DB::table('form_fields')->insert($row + ['company_id' => $companyId, 'module' => $module, 'field_key' => $key,
                    'created_by' => $ctx->user->id, 'created_at' => now()]);
            }
        } elseif ($existing && $existing->is_custom) {
            $payload = $request->all() + ['_currentType' => $existing->type, '_currentOptions' => json_decode((string) $existing->options, true) ?: []];
            $row = FormConfig::validateDefinition($payload, false);
            if (isset($row['type']) && $row['type'] !== $existing->type
                && DB::table('custom_field_values')->where('company_id', $companyId)->where('module', $module)->where('field_key', $key)->exists()) {
                throw ValidationException::withMessages(['type' => 'The type of a field that already holds values cannot be changed. Add a new field instead.']);
            }
            DB::table('form_fields')->where('id', $existing->id)->update($row + ['updated_by' => $ctx->user->id, 'updated_at' => now()]);
        } else {
            throw new HttpException(404, 'Field not found.');
        }

        FormConfig::flush();
        $after = collect(FormConfig::describe($companyId, $module, $def))->firstWhere('key', $key);
        $changes = [];
        foreach (['label', 'type', 'required', 'active', 'showInTable', 'options', 'help'] as $prop) {
            $old = $before[$prop] ?? null;
            $new = $after[$prop] ?? null;
            if (json_encode($old) !== json_encode($new)) {
                $changes[$prop] = [is_array($old) ? implode(', ', $old) : (is_bool($old) ? ($old ? 'Yes' : 'No') : $old),
                    is_array($new) ? implode(', ', $new) : (is_bool($new) ? ($new ? 'Yes' : 'No') : $new)];
            }
        }
        if ($changes) {
            AuditLog::record('form_field_updated', $module, $key, "Changed field '{$after['label']}' on the {$def['title']} form", $changes, $ctx->user, $companyId);
        }

        return response()->json(['fields' => FormConfig::describe($companyId, $module, $def)]);
    }

    /** Custom field: removed (soft delete; stored values are kept). Built-in: back to defaults. */
    public function destroyField(Request $request, string $module, string $key): JsonResponse
    {
        $ctx = $this->ctx($request);
        $companyId = $this->assertCompanyAdmin($ctx, 'manage-form-fields');
        $def = $this->moduleDef($module);
        $existing = DB::table('form_fields')->where('company_id', $companyId)->where('module', $module)
            ->where('field_key', $key)->whereNull('deleted_at')->first();
        if (! $existing) {
            throw new HttpException(404, 'Field not found.');
        }
        if ($existing->is_custom) {
            DB::table('form_fields')->where('id', $existing->id)->update(['deleted_at' => now(), 'updated_by' => $ctx->user->id]);
            AuditLog::record('form_field_deleted', $module, $key, "Removed custom field '{$existing->label}' from the {$def['title']} form", [], $ctx->user, $companyId);
        } else {
            DB::table('form_fields')->where('id', $existing->id)->delete();
            AuditLog::record('form_field_reset', $module, $key, "Reset field '{$key}' on the {$def['title']} form to its defaults", [], $ctx->user, $companyId);
        }
        FormConfig::flush();

        return response()->json(['fields' => FormConfig::describe($companyId, $module, $def)]);
    }

    // ------------------------------------------------------------------ security policy

    public function security(Request $request): JsonResponse
    {
        $companyId = $this->assertCompanyAdmin($this->ctx($request), 'manage-security-settings');

        return response()->json(['policy' => PasswordPolicy::get($companyId), 'summary' => PasswordPolicy::describe($companyId)]);
    }

    public function saveSecurity(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        \App\Api\SupportAccess::deny($ctx, 'change the security policy');
        $companyId = $this->assertCompanyAdmin($ctx, 'manage-security-settings');
        $before = PasswordPolicy::get($companyId);
        $after = PasswordPolicy::save($companyId, $request->only(array_keys(PasswordPolicy::DEFAULTS)));
        $changes = [];
        foreach ($after as $key => $value) {
            if ($before[$key] !== $value) {
                $changes[$key] = [is_bool($before[$key]) ? ($before[$key] ? 'Yes' : 'No') : $before[$key], is_bool($value) ? ($value ? 'Yes' : 'No') : $value];
            }
        }
        if ($changes) {
            AuditLog::record('security_settings', 'security', null, 'Changed password / sign-in policy', $changes, $ctx->user, $companyId);
        }

        return response()->json(['policy' => $after, 'summary' => PasswordPolicy::describe($companyId)]);
    }

    // ------------------------------------------------------------------ feature switches (Phase 2)

    /** GET /config/features — every feature group with its modules and why it is on / off. */
    public function features(Request $request): JsonResponse
    {
        $companyId = $this->assertCompanyAdmin($this->ctx($request), 'manage-settings');
        if (! \App\Api\Features::ready()) {
            throw new HttpException(503, 'Feature switches are not installed yet. Run the database migrations.');
        }

        return response()->json(['groups' => \App\Api\Features::catalogue($companyId)]);
    }

    /** PUT /config/features {groupsOff: [keys], modulesOff: [keys]} — the company's own switches, applied at once. */
    public function saveFeatures(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        \App\Api\SupportAccess::deny($ctx, 'change the feature switches');
        $companyId = $this->assertCompanyAdmin($ctx, 'manage-settings');
        if (! \App\Api\Features::ready()) {
            throw new HttpException(503, 'Feature switches are not installed yet. Run the database migrations.');
        }
        $data = $request->validate([
            'groupsOff' => 'present|array', 'groupsOff.*' => 'string|max:60',
            'modulesOff' => 'present|array', 'modulesOff.*' => 'string|max:60',
        ]);
        \App\Api\Features::save($companyId, $data['groupsOff'], $data['modulesOff'], $ctx->user);

        return response()->json(['groups' => \App\Api\Features::catalogue($companyId), 'message' => 'Feature switches saved.']);
    }

    // ------------------------------------------------------------------ audit trail

    public function auditLogs(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if (! $ctx->isSuperAdmin() && $ctx->tier !== 'company' && ! ($ctx->isStaff() && $ctx->can('view-audit-logs'))) {
            throw new HttpException(403, 'You are not allowed to view the audit trail.');
        }
        if (! AuditLog::ready()) {
            return response()->json(['items' => [], 'total' => 0, 'page' => 1, 'pageSize' => 25, 'events' => [], 'modules' => []]);
        }
        $q = DB::table('audit_logs');
        if ($ctx->isSuperAdmin()) {
            // the platform's own trail: platform events and the support sessions it opened, never
            // what happens inside a client's account
            $q->where(fn ($w) => $w->whereNull('company_id')->orWhere('event', 'support_session'));
        } else {
            $q->where('company_id', $ctx->companyId); // a company only ever sees its own trail
        }
        $base = clone $q;
        foreach (['event', 'module'] as $filter) {
            if ($request->filled($filter)) {
                $q->where($filter, (string) $request->input($filter));
            }
        }
        if ($request->filled('userId') && ctype_digit((string) $request->input('userId'))) {
            $q->where('user_id', (int) $request->input('userId'));
        }
        if ($request->filled('recordId')) {
            $q->where('record_id', (string) $request->input('recordId'));
        }
        foreach (['dateFrom' => '>=', 'dateTo' => '<='] as $param => $op) {
            $value = (string) $request->input($param, '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $q->whereDate('created_at', $op, $value);
            }
        }
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $needle = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($search)) . '%';
            $q->where(fn ($w) => $w->whereRaw('lower(description) like ?', [$needle])
                ->orWhereRaw('lower(user_name) like ?', [$needle])->orWhereRaw('lower(coalesce(ip, \'\')) like ?', [$needle]));
        }
        $total = (clone $q)->count();
        $pageSize = max(1, min(100, (int) $request->input('pageSize', 25)));
        $page = max(1, (int) $request->input('page', 1));
        $items = $q->orderByDesc('id')->forPage($page, $pageSize)->get()->map(fn ($r) => [
            'id' => $r->id,
            'at' => (string) $r->created_at,
            'user' => $r->user_name,
            'userId' => $r->user_id,
            'event' => $r->event,
            'module' => $r->module,
            'recordId' => $r->record_id,
            'description' => $r->description,
            'changes' => $r->changes ? json_decode($r->changes, true) : null,
            'ip' => $r->ip,
            'userAgent' => $r->user_agent,
        ]);

        return response()->json([
            'items' => $items, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
            'events' => (clone $base)->distinct()->orderBy('event')->pluck('event'),
            'modules' => (clone $base)->whereNotNull('module')->distinct()->orderBy('module')->pluck('module'),
        ]);
    }
}
