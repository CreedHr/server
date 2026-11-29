<?php

namespace App\Api;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Generic JSON CRUD over one module definition from ModuleRegistry.
 *
 * The React SPA works with flat rows ({ id, status, employee: "Ava Patel", type: "Annual", … }).
 * This engine translates both ways:
 *   read  – selects columns / label sub-selects / expressions, humanizes enum values
 *   write – resolves labels to FK ids (optionally creating reference rows), maps labels back to
 *           raw enum values, and auto-fills NOT NULL columns the SPA doesn't know about
 *           (created_by, company_id, required parent FKs, dates, codes…).
 */
class ModuleEngine
{
    private const MAX_PAGE_SIZE = 500;

    /** Numeric columns that may legitimately be negative (everything else defaults to min 0). */
    private const SIGNED_COLUMNS = ['manual_adjustment', 'salary_adjustment', 'clock_in_latitude', 'clock_in_longitude', 'clock_out_latitude', 'clock_out_longitude'];

    /** Child tables whose rows may disappear with the parent (pivots, logs) — not counted as "in use". */
    private const DELETE_IGNORE = [
        'holiday_branch', 'announcement_branch', 'announcement_department', 'announcement_views', 'training_type_department',
        'candidate_tag_assignments', 'role_has_permissions', 'model_has_roles', 'model_has_permissions',
        'recruitment_activity_logs', 'recruitment_audit_logs', 'recruitment_notifications', 'application_stage_history',
        'personal_access_tokens', 'sessions', 'settings', 'payment_settings', 'user_email_templates', 'media',
    ];

    public function __construct(
        public readonly ApiContext $ctx,
        public readonly string $key,
        public readonly array $def,
    ) {
    }

    public static function make(ApiContext $ctx, string $key): self
    {
        $def = ModuleRegistry::get($key);
        if ($def === null) {
            throw new HttpException(404, "Unknown module '{$key}'.");
        }

        return new self($ctx, $key, $def);
    }

    public function table(): string
    {
        return $this->def['table'];
    }

    // ------------------------------------------------------------------ access

    public function allows(string $action): bool
    {
        $actions = $this->def['actions'] ?? ['read', 'create', 'update', 'delete'];
        if (! in_array($action, $actions, true)) {
            return false;
        }

        $ctx = $this->ctx;

        // QA M1-B3: modules outside the company's plan are unavailable to everyone in the tenant
        if (empty($this->def['platform']) && ! $ctx->isSuperAdmin() && ! Billing::planAllows($ctx->companyId, $this->key)) {
            return false;
        }

        if (! empty($this->def['platform'])) {
            if ($ctx->isSuperAdmin()) {
                return true;
            }
            if ($ctx->isEmployee()) {
                return false; // billing/platform data is for company admins & HR only
            }
            $tenant = $this->def['tenantActions'] ?? [];
            if (! in_array($action, $tenant, true)) {
                return false;
            }

            return ! $ctx->isStaff() || $ctx->can($this->permissions()[$action] ?? []);
        }

        if ($ctx->isSuperAdmin()) {
            return $action === 'read';
        }
        if ($ctx->isStaff()) {
            // HR / Manager / custom roles: the role's real permissions decide
            return $ctx->can($this->permissions()[$action] ?? []);
        }
        if ($ctx->isTenantAdmin()) {
            return true;
        }

        // employee: the company's Employee role decides (Roles & Permissions), like staff.
        // Rows stay limited to their own unless the role holds manage-any-x (see baseQuery).
        if (in_array($this->key, PermissionMap::EMPLOYEE_NEVER, true)) {
            return false;
        }

        return $ctx->can($this->permissions()[$action] ?? []);
    }

    /** Spatie permission names for this module (see PermissionMap). */
    public function permissions(): array
    {
        return $this->ctx->isEmployee()
            ? PermissionMap::forEmployee($this->key, $this->table())
            : PermissionMap::for($this->key, $this->table());
    }

    /** Employee whose role holds manage-any-x: reads company-wide rows (writes stay on their own). */
    public function employeeWide(): bool
    {
        if (! $this->ctx->isEmployee()) {
            return false;
        }
        $any = $this->permissions()['any'] ?? null;

        return $any !== null && $this->ctx->can($any);
    }

    /** Employees edit/delete only their own rows, even when they may read everyone's. */
    private function assertEmployeeOwnsRow(int $id): void
    {
        if (! $this->employeeWide() || ! ($self = $this->selfColumn())) {
            return;
        }
        if ((int) DB::table($this->table())->where('id', $id)->value($self) !== (int) $this->ctx->user->id) {
            throw new HttpException(403, "You can only change your own {$this->def['title']} records.");
        }
    }

    /** Staff with only manage-own-x (no manage-any-x) see just the rows they created or own. */
    private function staffOwnOnly(): bool
    {
        if (! $this->ctx->isStaff()) {
            return false;
        }
        $p = $this->permissions();

        return $p['own'] && ! $this->ctx->can($p['any']) && $this->ctx->can($p['own']);
    }

    public function authorize(string $action): void
    {
        if (! $this->allows($action)) {
            $verb = ['read' => 'view', 'create' => 'create', 'update' => 'edit', 'delete' => 'delete'][$action] ?? $action;
            throw new HttpException(403, "You are not allowed to {$verb} {$this->def['title']}.");
        }
    }

    // ------------------------------------------------------------------ scoping

    /** Column on the base table that links a row to the employee (users.id) who owns it. */
    public function selfColumn(): ?string
    {
        if (array_key_exists('self', $this->def)) {
            return $this->def['self'];
        }

        return SchemaCache::fkTarget($this->table(), 'employee_id') === 'users' ? 'employee_id' : null;
    }

    /** Tenant scope for any table under alias `$alias`. */
    public function applyTenantScope(Builder $q, string $table, string $alias): void
    {
        if ($this->ctx->isSuperAdmin()) {
            return;
        }
        $ids = $this->ctx->companyUserIds;
        $hasCompany = SchemaCache::hasColumn($table, 'company_id');
        $hasCreator = SchemaCache::hasColumn($table, 'created_by');

        if ($hasCompany && $hasCreator) {
            $q->where(function ($w) use ($alias, $ids) {
                $w->where("{$alias}.company_id", $this->ctx->companyId)
                    ->orWhere(fn ($x) => $x->whereNull("{$alias}.company_id")->whereIn("{$alias}.created_by", $ids));
            });
        } elseif ($hasCompany) {
            $q->where("{$alias}.company_id", $this->ctx->companyId);
        } elseif ($hasCreator) {
            $q->whereIn("{$alias}.created_by", $ids);
        }
    }

    public function baseQuery(): Builder
    {
        $q = DB::table($this->table() . ' as t');

        if (isset($this->def['join'])) {
            ($this->def['join'])($q, $this);
        }

        $scope = $this->def['scope'] ?? 'tenant';
        if ($scope instanceof \Closure) {
            $scope($q, $this);
        } elseif ($scope === 'tenant') {
            $this->applyTenantScope($q, $this->table(), 't');
        }

        // C2: soft-deleted rows are never served (list, find, update, delete, actions)
        if (SchemaCache::hasColumn($this->table(), 'deleted_at')) {
            $q->whereNull('t.deleted_at');
        }

        $employeeOwn = $this->ctx->isEmployee() && ! $this->employeeWide();
        if ($employeeOwn && isset($this->def['employeeScope'])) {
            ($this->def['employeeScope'])($q, $this); // e.g. meetings: only ones they organise or attend
        } elseif ($employeeOwn && ($self = $this->selfColumn())) {
            $q->where("t.{$self}", $this->ctx->user->id);
        }
        if ($this->staffOwnOnly()) {
            $uid = $this->ctx->user->id;
            $self = $this->selfColumn();
            $hasCreator = SchemaCache::hasColumn($this->table(), 'created_by');
            $q->where(function ($w) use ($uid, $self, $hasCreator) {
                if ($hasCreator) {
                    $w->orWhere('t.created_by', $uid);
                }
                if ($self) {
                    $w->orWhere("t.{$self}", $uid);
                }
                if (! $hasCreator && ! $self) {
                    $w->whereRaw('false');
                }
            });
        }

        return $q;
    }

    // ------------------------------------------------------------------ read

    public function fieldSql(array $spec): ?string
    {
        return match ($spec['kind']) {
            'col', 'bool' => str_contains($spec['col'], '.') ? $spec['col'] : "t.{$spec['col']}",
            'ref' => "(select {$spec['label']} from {$spec['table']} r where r.id = t.{$spec['fk']})",
            'user' => "(select r.name from users r where r.id = t.{$spec['fk']})",
            'expr' => $spec['sql'],
            default => null,
        };
    }

    public function statusSql(): ?string
    {
        $s = $this->def['status'];
        if (isset($s['readSql'])) {
            return $s['readSql']; // derived display status (e.g. action items past due → Overdue)
        }

        return match ($s['kind']) {
            'col', 'bool' => str_contains($s['col'], '.') ? $s['col'] : "t.{$s['col']}",
            'expr' => $s['sql'],
            default => null,
        };
    }

    private function selectQuery(): Builder
    {
        $q = $this->baseQuery();
        $selects = ['t.id as id'];
        foreach ($this->def['fields'] as $key => $spec) {
            if ($sql = $this->fieldSql($spec)) {
                $selects[] = DB::raw("{$sql} as \"{$key}\"");
            }
        }
        if ($sql = $this->statusSql()) {
            $selects[] = DB::raw("{$sql} as \"__status\"");
        }

        return $q->select($selects);
    }

    public function list(array $params): array
    {
        $q = $this->selectQuery();

        $search = trim((string) ($params['search'] ?? ''));
        if ($search !== '') {
            $exprs = ['t.id::text'];
            foreach ($this->def['fields'] as $spec) {
                if ($sql = $this->fieldSql($spec)) {
                    $exprs[] = "({$sql})::text";
                }
            }
            if ($sql = $this->statusSql()) {
                $exprs[] = "({$sql})::text";
            }
            $needle = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
            $q->where(function ($w) use ($exprs, $needle, $search) {
                foreach ($exprs as $expr) {
                    $w->orWhereRaw("{$expr} ilike ?", [$needle]);
                }
                // allow searching "in progress" for raw "in_progress"
                $w->orWhereRaw("replace(({$exprs[count($exprs) - 1]}), '_', ' ') ilike ?", ['%' . $search . '%']);
            });
        }

        $status = trim((string) ($params['status'] ?? ''));
        if ($status !== '' && ($sql = $this->statusSql())) {
            $raw = $this->statusToRaw($status, strict: false);
            if (is_bool($raw)) {
                $q->whereRaw("coalesce({$sql}, false) = " . ($raw ? 'true' : 'false'));
            } else {
                $q->whereRaw("({$sql})::text = ?", [$raw]);
            }
        }

        // optional created/other date range: ?dateFrom=YYYY-MM-DD&dateTo=YYYY-MM-DD
        if (! empty($this->def['dateFilter'])) {
            $col = "t.{$this->def['dateFilter']['column']}";
            foreach (['dateFrom' => '>=', 'dateTo' => '<='] as $param => $op) {
                $value = (string) ($params[$param] ?? '');
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $q->whereRaw("{$col}::date {$op} ?", [$value]);
                }
            }
        }

        $total = (clone $q)->count();

        $sortBy = (string) ($params['sortBy'] ?? '');
        $dir = strtolower((string) ($params['sortDir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        if ($sortBy === 'status' && ($sql = $this->statusSql())) {
            $q->orderByRaw("{$sql} {$dir} nulls last");
        } elseif ($sortBy === 'id') {
            $q->orderBy('t.id', $dir);
        } elseif ($sortBy !== '' && isset($this->def['fields'][$sortBy]) && ($sql = $this->fieldSql($this->def['fields'][$sortBy]))) {
            $q->orderByRaw("{$sql} {$dir} nulls last");
        } else {
            $q->orderBy('t.id', 'desc');
        }

        $pageSize = max(1, min(self::MAX_PAGE_SIZE, (int) ($params['pageSize'] ?? 10)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $rows = $q->forPage($page, $pageSize)->get();

        return [
            'items' => $rows->map(fn ($r) => $this->format($r))->values()->all(),
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    public function find(int $id): array
    {
        $row = $this->selectQuery()->where('t.id', $id)->first();
        if (! $row) {
            throw new HttpException(404, "{$this->def['title']} record #{$id} not found.");
        }

        return $this->format($row);
    }

    private function format(object $row): array
    {
        $out = ['id' => (string) $row->id];

        foreach ($this->def['fields'] as $key => $spec) {
            $value = $row->{$key} ?? null;
            $out[$key] = $this->formatValue($spec, $value);
        }

        $s = $this->def['status'];
        $raw = $row->__status ?? null;
        $out['status'] = match ($s['kind']) {
            'const' => $s['value'],
            'bool' => $this->boolRead($s, $raw) ? $s['labels'][0] : $s['labels'][1],
            'expr' => (string) $raw,
            default => (string) (F::humanize($raw === null ? null : (string) $raw) ?? ''),
        };

        // which row actions apply to this row (comma list keeps HrRecord values scalar)
        if (! empty($this->def['rowActions'])) {
            $keys = [];
            foreach ($this->def['rowActions'] as $key => $action) {
                if ($this->actionAllowed($action)
                    && (! isset($action['visible']) || ($action['visible'])($out, $this))) {
                    $keys[] = $key;
                }
            }
            $out['_actions'] = implode(',', $keys);
        }

        return $out;
    }

    /** Read a boolean spec's stored value (real bool, 1/0, 't', or custom raw like 'on'/'off'). */
    public function boolRead(array $spec, mixed $value): bool
    {
        if (! empty($spec['raw'])) {
            return (string) $value === (string) $spec['raw'][0];
        }

        return $value !== null && $this->truthy($value);
    }

    /** SPA label → stored boolean value for a bool spec. */
    public function boolWrite(array $spec, string $label): mixed
    {
        $on = F::normalize($label) === F::normalize($spec['labels'][0])
            || in_array(F::normalize($label), ['1', 'true', 'yes', 'on'], true);

        return ! empty($spec['raw']) ? $spec['raw'][$on ? 0 : 1] : $on;
    }

    private function formatValue(array $spec, mixed $value): string|int|float|null
    {
        if ($spec['kind'] === 'bool') {
            return $this->boolRead($spec, $value) ? $spec['labels'][0] : $spec['labels'][1];
        }
        if ($value === null) {
            return null;
        }

        $cast = $spec['cast'] ?? null;
        if ($cast === null && $spec['kind'] === 'col' && ! str_contains($spec['col'], '.')) {
            $cast = $this->castForType(SchemaCache::columnType($this->table(), $spec['col']));
        }

        $formatted = match ($cast) {
            'date' => substr((string) $value, 0, 10),
            'datetime' => substr((string) $value, 0, 16),
            'time' => substr((string) $value, 0, 5),
            'number' => is_numeric($value) ? $value + 0 : $value,
            'int' => (int) $value,
            default => is_bool($value) ? ($value ? 'Yes' : 'No') : $value,
        };

        if ($spec['kind'] === 'col' && ($this->allowedValues($spec) !== null) && is_string($formatted)) {
            return F::humanize($formatted);
        }

        return is_numeric($formatted) && ! is_string($formatted) ? $formatted : (is_scalar($formatted) ? $formatted : json_encode($formatted));
    }

    private function castForType(?string $type): ?string
    {
        return match ($type) {
            'date' => 'date',
            'time' => 'time',
            'timestamp', 'timestamptz' => 'datetime',
            'numeric', 'float4', 'float8', 'int2', 'int4', 'int8' => 'number',
            default => null,
        };
    }

    private function truthy(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 't' || $v === 'true';
    }

    private function allowedValues(array $spec): ?array
    {
        if (! empty($spec['values'])) {
            return $spec['values'];
        }
        if (isset($spec['col']) && ! str_contains($spec['col'], '.')) {
            return SchemaCache::enum($this->table(), $spec['col']);
        }

        return null;
    }

    // ------------------------------------------------------------------ write

    public function create(array $input): array
    {
        $this->authorize('create');
        $this->validateInput($input, true);
        $this->assertUnique($input, null);

        $id = $this->guarded(function () use ($input) {
            if (isset($this->def['create'])) {
                return ($this->def['create'])($input, $this);
            }
            $row = $this->toDbRow($input, true);
            $row = $this->autofill($this->table(), $row);
            $id = DB::table($this->table())->insertGetId($row);
            if (isset($this->def['afterSave'])) {
                ($this->def['afterSave'])($id, $input, true, $this);
            }

            return $id;
        });

        return $this->find((int) $id);
    }

    public function update(int $id, array $input): array
    {
        $this->authorize('update');
        $current = $this->find($id); // scope + existence check
        $this->assertEmployeeOwnsRow($id);
        $this->validateInput($input, false, $current);
        $this->assertUnique($input + $current, $id);

        $this->guarded(function () use ($id, $input) {
            if (isset($this->def['update'])) {
                ($this->def['update'])($id, $input, $this);

                return;
            }
            $row = $this->toDbRow($input, false, $id);
            if ($row) {
                if (SchemaCache::hasColumn($this->table(), 'updated_at')) {
                    $row['updated_at'] = now();
                }
                if (SchemaCache::hasColumn($this->table(), 'updated_by')) {
                    $row['updated_by'] = $this->ctx->user->id;
                }
                DB::table($this->table())->where('id', $id)->update($row);
            }
            if (isset($this->def['afterSave'])) {
                ($this->def['afterSave'])($id, $input, false, $this);
            }
        });

        return $this->find($id);
    }

    public function delete(int $id): void
    {
        $this->authorize('delete');
        $this->find($id);
        $this->assertEmployeeOwnsRow($id);
        $this->assertNoDependents($id);

        $this->guarded(function () use ($id) {
            if (isset($this->def['delete'])) {
                ($this->def['delete'])($id, $this);

                return;
            }
            if (SchemaCache::hasColumn($this->table(), 'deleted_at')) {
                DB::table($this->table())->where('id', $id)->update(['deleted_at' => now()]);
            } else {
                DB::table($this->table())->where('id', $id)->delete();
            }
        });
    }

    // ------------------------------------------------------------------ validation (QA C1 / C3 / C5)

    /**
     * SPA keys that must be supplied on create: the definition's `required` list plus every field
     * whose column (or FK) is NOT NULL without a DB default — minus `optional` (filled by derive).
     * Nothing a user can see is invented any more; autofill only covers hidden/audit columns.
     */
    public function requiredKeys(): array
    {
        $keys = $this->def['required'] ?? [];
        if (empty($this->def['noAutoRequired'])) {
            foreach ($this->def['fields'] as $key => $spec) {
                $column = match ($spec['kind']) {
                    'col', 'bool' => str_contains($spec['col'], '.') ? null : $spec['col'],
                    'ref', 'user' => $spec['fk'],
                    default => null,
                };
                if ($column && (SchemaCache::column($this->table(), $column)['required'] ?? false)) {
                    $keys[] = $key;
                }
            }
        }
        $keys = array_diff(array_unique($keys), $this->def['optional'] ?? []);
        // employees filing their own records: the employee field is forced to themselves
        if ($this->ctx->isEmployee() && ($self = $this->selfColumn())) {
            $keys = array_filter($keys, fn ($k) => ! (($this->def['fields'][$k]['kind'] ?? '') === 'user' && ($this->def['fields'][$k]['fk'] ?? '') === $self));
        }

        return array_values($keys);
    }

    /** key => {type, label} for every field the server reads (F::none excluded), for the SPA's tables/forms. */
    public function fieldTypes(): array
    {
        $out = [];
        foreach ($this->def['fields'] as $key => $spec) {
            if ($spec['kind'] === 'none') {
                continue;
            }
            $cast = $spec['cast'] ?? null;
            $dbType = null;
            if ($spec['kind'] === 'col' && ! str_contains($spec['col'], '.')) {
                $dbType = SchemaCache::columnType($this->table(), $spec['col']);
                $cast ??= $this->castForType($dbType);
            }
            $type = match (true) {
                $spec['kind'] === 'bool' => 'select',
                $spec['kind'] === 'col' && $this->allowedValues($spec) !== null => 'select',
                $cast === 'date' => 'date',
                $cast === 'time' => 'time',
                $cast === 'number', $cast === 'int' => 'number',
                $dbType === 'text' || $dbType === 'json' || $dbType === 'jsonb' => 'textarea',
                default => 'text',
            };
            $out[$key] = ['type' => $type, 'label' => $this->fieldLabel($key)];
        }

        return $out;
    }

    /** SPA keys the server shows but cannot store (F::none). */
    public function unstoredKeys(): array
    {
        return array_keys(array_filter($this->def['fields'], fn ($s) => $s['kind'] === 'none'));
    }

    /** Keys the SPA may write although they read through an expression (consumed by derive/afterSave). */
    private function writableKeys(): array
    {
        $keys = array_merge($this->def['writableExpr'] ?? [], $this->def['unstoredOk'] ?? []);
        foreach ($this->def['form'] ?? [] as $field) {
            $keys[] = $field['key'];
        }

        return array_unique($keys);
    }

    private function fieldLabel(string $key): string
    {
        foreach ($this->def['form'] ?? [] as $field) {
            if (($field['key'] ?? null) === $key) {
                return $field['label'];
            }
        }

        return ucfirst($this->labelOf($key));
    }

    /** 422 with every missing required field (create), or a required field being blanked (update). */
    public function validateInput(array $input, bool $creating, ?array $current = null): void
    {
        $errors = [];
        foreach ($this->requiredKeys() as $key) {
            $present = array_key_exists($key, $input);
            if ($creating ? (! $present || $this->blank($input[$key])) : ($present && $this->blank($input[$key]))) {
                $errors[$key] = $this->fieldLabel($key) . ' is required.';
            }
        }
        // QA M8-B11: a value for a field the server cannot store is an error, not silently dropped
        foreach ($this->unstoredKeys() as $key) {
            if (array_key_exists($key, $input) && ! $this->blank($input[$key])) {
                $errors[$key] = $this->fieldLabel($key) . ' cannot be saved (not stored by the server).';
            }
        }
        // cross-field rules see the merged record on update: fn(array $values, bool $creating, engine): ?array [key => msg]
        $values = $current ? array_merge($current, $input) : $input;
        foreach ($this->def['rules'] ?? [] as $rule) {
            if ($found = $rule($values, $creating, $this, $input)) {
                $errors += $found;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Per-tenant uniqueness (`unique` => [['name'], ['employee', 'cycle'], …] of SPA keys).
     * Compared case-insensitively on what the user sees, ignoring soft-deleted rows.
     */
    public function assertUnique(array $values, ?int $id): void
    {
        foreach ($this->def['unique'] ?? [] as $keys) {
            $q = $this->baseQuery();
            foreach ($keys as $key) {
                $value = $values[$key] ?? null;
                if ($this->blank($value)) {
                    continue 2; // incomplete combination: nothing to compare
                }
                $spec = $this->def['fields'][$key];
                $sql = $this->fieldSql($spec);
                if ($spec['kind'] === 'col' && in_array(SchemaCache::columnType($this->table(), $spec['col']), ['date', 'timestamp'], true)) {
                    $q->whereRaw("({$sql})::date = ?::date", [(string) $value]);
                } else {
                    $q->whereRaw("lower(trim(({$sql})::text)) = lower(trim(?))", [(string) $value]);
                }
            }
            if ($id) {
                $q->where('t.id', '!=', $id);
            }
            if ($q->exists()) {
                $what = implode(' + ', array_map(fn ($k) => strtolower($this->fieldLabel($k)), $keys));
                throw ValidationException::withMessages([$keys[0] => "A {$this->singularTitle()} with this {$what} already exists."]);
            }
        }
    }

    private function singularTitle(): string
    {
        $t = strtolower($this->def['title']);

        return str_ends_with($t, 'ies') ? substr($t, 0, -3) . 'y' : (str_ends_with($t, 's') ? substr($t, 0, -1) : $t);
    }

    /**
     * QA C3: refuse to delete a record other records still point at (instead of cascading or
     * nulling them silently). Pivot/log tables in DELETE_IGNORE don't count. For people
     * (users/employees) only HR history columns (employee_id, user_id, …) are checked.
     */
    public function assertNoDependents(int $id): void
    {
        $table = $this->table();
        $columnsFilter = null;
        if ($table === 'employees') {
            $id = (int) DB::table('employees')->where('id', $id)->value('user_id');
            $table = 'users';
        }
        if ($table === 'users') {
            if (! in_array($this->key, ['employees', 'users', 'staff'], true)) {
                return; // companies: deleting a tenant is a separate, deliberate action
            }
            $columnsFilter = ['employee_id', 'user_id', 'assigned_to', 'organizer_id', 'reviewer_id', 'buddy_employee_id', 'referring_employee_id'];
        }
        $allowed = $this->def['cascadeOk'] ?? [];
        $uses = [];
        foreach (SchemaCache::referencedBy($table) as $ref) {
            if ($ref['table'] === $table || in_array($ref['table'], self::DELETE_IGNORE, true) || in_array($ref['table'], $allowed, true)) {
                continue;
            }
            if ($columnsFilter !== null && ! in_array($ref['column'], $columnsFilter, true)) {
                continue;
            }
            if ($table === 'users' && $ref['table'] === 'employees') {
                continue; // the employee profile itself is removed with the person
            }
            $q = DB::table($ref['table'])->where($ref['column'], $id);
            if (SchemaCache::hasColumn($ref['table'], 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            if ($n = $q->count()) {
                $uses[$ref['table']] = ($uses[$ref['table']] ?? 0) + $n;
            }
        }
        if ($uses) {
            $list = implode(', ', array_map(fn ($t, $n) => $n . ' ' . str_replace('_', ' ', $t), array_keys($uses), $uses));
            throw ValidationException::withMessages(['_' => "Can't delete: still used by {$list}. Remove or reassign those first."]);
        }
    }

    /** Translate a flat SPA payload into base-table columns. */
    public function toDbRow(array $input, bool $creating, ?int $id = null): array
    {
        $row = [];
        foreach ($this->def['fields'] as $key => $spec) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            switch ($spec['kind']) {
                case 'col':
                    if (str_contains($spec['col'], '.')) {
                        break; // joined column: handled by a custom hook
                    }
                    $row[$spec['col']] = $this->convert($this->table(), $spec['col'], $value, $key, $spec);
                    break;
                case 'bool':
                    if (! str_contains($spec['col'], '.')) {
                        $row[$spec['col']] = $this->boolWrite($spec, (string) $value);
                    }
                    break;
                case 'ref':
                    $row[$spec['fk']] = $this->blank($value) ? null : $this->resolveRef($spec, (string) $value, $key);
                    break;
                case 'user':
                    $row[$spec['fk']] = $this->blank($value) ? null : $this->resolveUser((string) $value, $key);
                    break;
            }
        }

        if (array_key_exists('status', $input) && ! $this->blank($input['status']) && empty($this->def['statusLocked'])) {
            $s = $this->def['status'];
            if (in_array($s['kind'], ['col', 'bool'], true) && ! str_contains($s['col'], '.')) {
                $row[$s['col']] = $this->statusToRaw((string) $input['status'], strict: true);
            }
        }

        // employees can only file records for themselves
        if ($this->ctx->isEmployee() && ($self = $this->selfColumn()) && $creating) {
            $row[$self] = $this->ctx->user->id;
        }

        if (isset($this->def['derive'])) {
            $row = ($this->def['derive'])($row, $input, $creating, $this, $id);
        }

        // never write NULL into a NOT NULL column on update
        if (! $creating) {
            $cols = SchemaCache::columns($this->table());
            foreach ($row as $col => $val) {
                if ($val === null && ($cols[$col]['required'] ?? false)) {
                    unset($row[$col]);
                }
            }
        }

        return $row;
    }

    public function blank(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }

    /** Status label from the SPA → raw DB value (string or bool). */
    public function statusToRaw(string $label, bool $strict): string|bool
    {
        $s = $this->def['status'];
        if ($s['kind'] === 'bool') {
            return $this->boolWrite($s, $label);
        }
        if ($s['kind'] === 'expr' || $s['kind'] === 'const') {
            return $label;
        }
        $allowed = $s['values'] ?? SchemaCache::enum($this->table(), $s['col']);
        if ($allowed) {
            $raw = F::matchValue($label, $allowed);
            if ($raw === null && $strict) {
                throw ValidationException::withMessages([
                    'status' => "Invalid status '{$label}'. Allowed: " . implode(', ', array_map([F::class, 'humanize'], $allowed)) . '.',
                ]);
            }

            return $raw ?? $label;
        }

        return $label;
    }

    /** Cast a SPA value for a column, mapping enum labels to raw values. */
    public function convert(string $table, string $column, mixed $value, string $key, array $spec = []): mixed
    {
        if ($this->blank($value)) {
            return null;
        }
        $allowed = ! empty($spec['values']) ? $spec['values'] : SchemaCache::enum($table, $column);
        if ($allowed) {
            $raw = F::matchValue((string) $value, $allowed);
            if ($raw === null) {
                throw ValidationException::withMessages([
                    $key => "Invalid value '{$value}'. Allowed: " . implode(', ', array_map([F::class, 'humanize'], $allowed)) . '.',
                ]);
            }

            return $raw;
        }

        $type = SchemaCache::columnType($table, $column);
        switch ($type) {
            case 'date':
            case 'time':
            case 'timestamp':
            case 'timestamptz':
                $ts = strtotime((string) $value);
                if ($ts === false) {
                    throw ValidationException::withMessages([$key => "'{$value}' is not a valid date/time."]);
                }

                return date(['date' => 'Y-m-d', 'time' => 'H:i:s'][$type] ?? 'Y-m-d H:i:s', $ts);
            case 'int2':
            case 'int4':
            case 'int8':
            case 'numeric':
            case 'float4':
            case 'float8':
                $clean = is_string($value) ? str_replace([',', ' '], '', $value) : $value;
                if (! is_numeric($clean)) {
                    throw ValidationException::withMessages([$key => "'{$value}' must be a number."]);
                }
                $number = (float) $clean;
                $min = array_key_exists('min', $spec) ? $spec['min'] : (in_array($column, self::SIGNED_COLUMNS, true) ? null : 0);
                if ($min !== null && $number < $min) {
                    throw ValidationException::withMessages([$key => $min == 0 ? 'Must not be negative.' : "Must be at least {$min}."]);
                }
                if (isset($spec['max']) && $number > $spec['max']) {
                    throw ValidationException::withMessages([$key => "Must be at most {$spec['max']}."]);
                }
                $meta = SchemaCache::column($table, $column);
                if ($meta && $meta['precision'] !== null) {
                    $limit = 10 ** ($meta['precision'] - (int) $meta['scale']);
                    if (abs((float) $clean) >= $limit) {
                        throw ValidationException::withMessages([$key => "'{$value}' is too large (must be below {$limit})."]);
                    }
                }

                return str_starts_with($type, 'int') ? (int) round((float) $clean) : (float) $clean;
            case 'bool':
                return in_array(F::normalize((string) $value), ['1', 'true', 'yes', 'y', 'on', 'active'], true);
            case 'json':
            case 'jsonb':
                return is_string($value) ? $value : json_encode($value);
            default:
                $text = is_scalar($value) ? trim((string) $value) : json_encode($value);
                $max = SchemaCache::column($table, $column)['max'] ?? null;
                if ($max !== null && mb_strlen($text) > $max) {
                    throw ValidationException::withMessages([$key => "Must be at most {$max} characters."]);
                }

                return $text;
        }
    }

    /** Run a write and turn constraint violations into 422 validation errors. */
    private function guarded(\Closure $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (\Illuminate\Database\QueryException $e) {
            $state = $e->errorInfo[0] ?? $e->getCode();
            $message = match ((string) $state) {
                '23505' => 'A record with these values already exists.',
                '23503' => 'This record is still used by other records, or refers to one that does not exist.',
                '22001' => 'One of the values is too long.',
                '22003' => 'One of the numbers is out of range.',
                '22007', '22008' => 'One of the dates or times is invalid.',
                '23502' => 'A required value is missing.',
                '23514' => 'One of the values is not allowed.',
                default => null,
            };
            if ($message === null) {
                throw $e;
            }
            throw ValidationException::withMessages(['_' => $message]);
        }
    }

    /** Label → id of a referenced row (scoped to the tenant); creates it when allowed. */
    public function resolveRef(array $spec, string $value, string $key): int
    {
        $table = $spec['table'];
        $q = DB::table("{$table} as r");
        $this->applyTenantScope($q, $table, 'r');
        if (SchemaCache::hasColumn($table, 'deleted_at')) {
            $q->whereNull('r.deleted_at');
        }
        $id = (clone $q)->whereRaw("lower(({$spec['label']})::text) = lower(?)", [trim($value)])->value('r.id');
        if ($id) {
            return (int) $id;
        }
        if (ctype_digit(trim($value))) {
            $byId = (clone $q)->where('r.id', (int) $value)->value('r.id');
            if ($byId) {
                return (int) $byId;
            }
        }

        if (! $spec['create']) {
            throw ValidationException::withMessages([$key => "No {$this->labelOf($key)} named '{$value}' was found."]);
        }

        $attrs = isset($spec['make']) ? ($spec['make'])(trim($value), $this) : null;
        if ($attrs === null) {
            if (! preg_match('/^r\.(\w+)$/', $spec['label'], $m)) {
                throw ValidationException::withMessages([$key => "No {$this->labelOf($key)} named '{$value}' was found."]);
            }
            $attrs = [$m[1] => trim($value)];
        }

        return (int) DB::table($table)->insertGetId($this->autofill($table, $attrs));
    }

    /** User name / email / id → users.id within the caller's company. */
    public function resolveUser(string $value, string $key): int
    {
        $value = trim($value);
        $q = DB::table('users');
        if (! $this->ctx->isSuperAdmin()) {
            $q->whereIn('id', $this->ctx->companyUserIds);
        }
        $id = (clone $q)->where(function ($w) use ($value) {
            $w->whereRaw('lower(name) = lower(?)', [$value])->orWhereRaw('lower(email) = lower(?)', [$value]);
        })->value('id');
        if (! $id && ctype_digit($value)) {
            $id = (clone $q)->where('id', (int) $value)->value('id');
        }
        if (! $id) {
            throw ValidationException::withMessages([
                $key => "No person named '{$value}' exists in your company. Add them under Employees first.",
            ]);
        }

        return (int) $id;
    }

    private function labelOf(string $key): string
    {
        return strtolower(trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $key)));
    }

    /**
     * Fill every NOT NULL column the payload left empty with a safe value, plus
     * tenant/audit columns. Required FKs get the tenant's first parent row (created if needed).
     */
    public function autofill(string $table, array $row, int $depth = 0): array
    {
        $cols = SchemaCache::columns($table);
        $uid = $this->ctx->user->id;
        $now = now();

        foreach (['created_by' => $uid, 'updated_by' => $uid] as $col => $val) {
            if (isset($cols[$col]) && ! isset($row[$col])) {
                $row[$col] = $val;
            }
        }
        if (isset($cols['company_id']) && ! isset($row['company_id'])) {
            $row['company_id'] = $this->ctx->companyId ?? $uid;
        }
        foreach (['created_at', 'updated_at'] as $col) {
            if (isset($cols[$col]) && ! isset($row[$col])) {
                $row[$col] = $now;
            }
        }

        foreach (SchemaCache::requiredColumns($table) as $col) {
            if (array_key_exists($col, $row) && $row[$col] !== null) {
                continue;
            }
            $row[$col] = $this->defaultFor($table, $col, $depth);
        }

        return $row;
    }

    private function defaultFor(string $table, string $col, int $depth): mixed
    {
        $target = SchemaCache::fkTarget($table, $col);
        if ($target === 'users') {
            return $this->ctx->user->id;
        }
        if ($target) {
            return $this->ensureParent($target, $depth + 1);
        }
        if ($enum = SchemaCache::enum($table, $col)) {
            return $enum[0];
        }

        $type = SchemaCache::columnType($table, $col);

        return match (true) {
            $type === 'date' => now()->toDateString(),
            in_array($type, ['timestamp', 'timestamptz'], true) => now(),
            $type === 'time' => '09:00:00',
            in_array($type, ['int2', 'int4', 'int8', 'numeric', 'float4', 'float8'], true) => 0,
            $type === 'bool' => false,
            in_array($type, ['json', 'jsonb'], true) => '[]',
            $type === 'uuid' => (string) Str::uuid(),
            in_array($col, ['name', 'title', 'topic', 'task_name', 'assessment_name', 'subject', 'purpose', 'destination'], true) => 'General',
            $col === 'first_name' => 'Unknown',
            $col === 'last_name' => '-',
            str_contains($col, 'code') || str_ends_with($col, '_number') => strtoupper(Str::substr(Str::slug($table, ''), 0, 3)) . '-' . strtoupper(Str::random(6)),
            default => '',
        };
    }

    /** First row of a parent table in the tenant, created with defaults when none exists. */
    public function ensureParent(string $table, int $depth = 0): int
    {
        if ($depth > 5) {
            throw ValidationException::withMessages(['_' => "Could not prepare required '{$table}' data automatically."]);
        }
        $q = DB::table("{$table} as r");
        $this->applyTenantScope($q, $table, 'r');
        if (SchemaCache::hasColumn($table, 'deleted_at')) {
            $q->whereNull('r.deleted_at');
        }
        $id = $q->orderBy('r.id')->value('r.id');
        if ($id) {
            return (int) $id;
        }

        $attrs = [];
        foreach (['name', 'title'] as $label) {
            if (SchemaCache::hasColumn($table, $label)) {
                $attrs[$label] = 'General';
            }
        }

        return (int) DB::table($table)->insertGetId($this->autofill($table, $attrs, $depth));
    }

    // ------------------------------------------------------------------ meta

    /** Option lists, statuses and allowed actions for the SPA form/table of this module. */
    public function meta(): array
    {
        $options = [];
        $readonly = [];
        foreach ($this->def['fields'] as $key => $spec) {
            switch ($spec['kind']) {
                case 'ref':
                    $q = DB::table("{$spec['table']} as r");
                    $this->applyTenantScope($q, $spec['table'], 'r');
                    if (SchemaCache::hasColumn($spec['table'], 'deleted_at')) {
                        $q->whereNull('r.deleted_at');
                    }
                    $options[$key] = $q->selectRaw("({$spec['label']})::text as label")->orderBy('label')
                        ->limit(300)->pluck('label')->filter()->unique()->values()->all();
                    break;
                case 'user':
                    $q = DB::table('users')->where('type', '!=', 'superadmin');
                    if (! $this->ctx->isSuperAdmin()) {
                        $q->whereIn('id', $this->ctx->companyUserIds);
                    }
                    $options[$key] = $q->orderBy('name')->limit(500)->pluck('name')->values()->all();
                    break;
                case 'bool':
                    $options[$key] = $spec['labels'];
                    break;
                case 'col':
                    if (($values = $this->allowedValues($spec)) !== null) {
                        $options[$key] = array_map([F::class, 'humanize'], $values);
                    }
                    break;
                case 'expr':
                case 'none':
                    $readonly[] = $key;
                    break;
            }
        }
        // QA M3-B6: fields the form edits (role, branch, audience…) are not read-only
        $readonly = array_values(array_diff($readonly, $this->writableKeys()));
        $canWrite = $this->allows('create') || $this->allows('update');

        $s = $this->def['status'];
        $statuses = match ($s['kind']) {
            'bool' => $s['labels'],
            'const' => [$s['value']],
            'expr' => $s['labels'],
            default => array_map([F::class, 'humanize'], $s['values'] ?? SchemaCache::enum($this->table(), $s['col']) ?? []),
        };

        $actions = [];
        foreach ($this->def['rowActions'] ?? [] as $key => $action) {
            if (! $this->actionAllowed($action)) {
                continue;
            }
            $actions[] = [
                'key' => $key,
                'label' => $action['label'],
                'icon' => $action['icon'] ?? null,
                'tone' => $action['tone'] ?? null,
                'confirm' => $action['confirm'] ?? null,
                'fields' => $this->resolveFormFields($action['fields'] ?? []),
            ];
        }

        return [
            'key' => $this->key,
            'statuses' => array_values($statuses),
            'statusEditable' => in_array($s['kind'], ['col', 'bool'], true) && empty($this->def['statusLocked']),
            'options' => $options,
            'readonly' => $readonly,
            'unstored' => $this->unstoredKeys(),
            'fields' => $this->fieldTypes(), // QA C7: the SPA syncs its registry fields with these

            'required' => $this->requiredKeys(),
            // QA M3-B5: no form for callers who can't write
            'form' => isset($this->def['form']) && $canWrite ? $this->resolveFormFields($this->def['form']) : null,
            'actions' => $actions,
            'dateFilter' => isset($this->def['dateFilter']) ? $this->def['dateFilter']['label'] : null,
            'can' => [
                'create' => $this->allows('create'),
                'read' => $this->allows('read'),
                'update' => $this->allows('update'),
                'delete' => $this->allows('delete'),
            ],
        ];
    }

    /** Resolve dynamic `options` (Closure) in server-defined form fields. */
    public function resolveFormFields(array $fields): array
    {
        return array_map(function (array $field) {
            if (isset($field['options']) && $field['options'] instanceof \Closure) {
                $field['options'] = array_values(($field['options'])($this));
            }

            return $field;
        }, $fields);
    }

    // ------------------------------------------------------------------ row actions

    /** CRUD ability for the action, plus `admin` actions (approvals) only for company owners / HR. */
    public function actionAllowed(array $action): bool
    {
        if (! empty($action['admin']) && ! $this->ctx->isTenantAdmin()) {
            return false;
        }
        // staff need the action's own permission (approve-leave-applications, assign-assets, …)
        if ($this->ctx->isStaff() && ! empty($action['permission'])) {
            return $this->ctx->can($action['permission']);
        }

        return $this->allows($action['ability'] ?? 'update');
    }

    /**
     * POST /modules/{key}/{id}/actions/{action}. The handler gets the row id, the validated
     * input and this engine, and returns ['message' => …, 'data' => …] (data optional).
     */
    public function runAction(int $id, string $action, array $input): array
    {
        $spec = $this->def['rowActions'][$action] ?? null;
        if (! $spec) {
            throw new HttpException(404, "Unknown action '{$action}'.");
        }
        if (! $this->actionAllowed($spec)) {
            throw new HttpException(403, "You are not allowed to {$spec['label']}.");
        }
        // QA M3-B4: acting on your own account is refused clearly (your row is outside the tenant user scope)
        if ($this->table() === 'users' && $id === (int) $this->ctx->user->id) {
            throw ValidationException::withMessages(['_' => "You can't {$spec['label']} on your own account."]);
        }
        $row = $this->find($id);
        if (isset($spec['visible']) && ! ($spec['visible'])($row, $this)) {
            throw ValidationException::withMessages(['_' => "{$spec['label']} is not available for this record."]);
        }

        foreach ($spec['fields'] ?? [] as $field) {
            $value = $input[$field['key']] ?? null;
            if (($field['required'] ?? false) === true && $this->blank($value)) {
                throw ValidationException::withMessages([$field['key'] => "{$field['label']} is required."]);
            }
            if (($field['type'] ?? '') === 'password' && ! $this->blank($value) && mb_strlen((string) $value) < 8) {
                throw ValidationException::withMessages([$field['key'] => 'Password must be at least 8 characters.']);
            }
        }

        $result = $this->guarded(fn () => ($spec['handle'])($id, $input, $this));
        $result = is_array($result) ? $result : ['message' => (string) $result];

        try {
            $result['row'] = $this->find($id);
        } catch (HttpException) {
            $result['row'] = null; // e.g. the action removed the record
        }

        return $result;
    }
}
