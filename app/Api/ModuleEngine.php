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
            // client confidentiality: the platform sees platform modules only, never a client's
            // employee data (support works through a consented support session instead)
            return false;
        }
        // feature-based licensing: module groups outside the company's plan (and its per-company
        // switches, Companies → Module switches) are closed for everyone in that company
        if ($ctx->companyId !== null && ! Billing::planAllows($ctx->companyId, $this->key)) {
            return false;
        }
        if ($ctx->isStaff()) {
            // HR / Manager / custom roles: the role's real permissions decide
            return $ctx->can($this->permissions()[$action] ?? []);
        }
        if ($ctx->isTenantAdmin()) {
            return true;
        }

        // employee
        if (($this->def['employee'] ?? 'read') === 'hidden') {
            return false;
        }
        if ($action === 'read') {
            return true;
        }

        return ! empty($this->def['selfService']);
    }

    /** Spatie permission names for this module (see PermissionMap). */
    public function permissions(): array
    {
        return PermissionMap::for($this->key, $this->table());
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
            if ($this->ctx->companyId !== null && ! $this->ctx->isSuperAdmin() && empty($this->def['platform'])
                && ! Billing::planAllows($this->ctx->companyId, $this->key)) {
                throw new HttpException(403, "{$this->def['title']} is not included in your company's plan. Upgrade the plan to use it.");
            }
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

        if ($this->ctx->isEmployee() && ($self = $this->selfColumn())) {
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

        // branch / department / own-records scope of HR, managers and custom roles
        if (($allowed = AccessScope::allowedUserIds($this->ctx)) !== null) {
            $self = $this->table() === 'users' ? 'id' : $this->selfColumn();
            if ($self) {
                $q->whereIn("t.{$self}", $allowed ?: [0]);
            }
        }

        // soft-deleted rows must disappear from lists, finds, updates and deletes
        if (SchemaCache::hasColumn($this->table(), 'deleted_at')) {
            $q->whereNull('t.deleted_at');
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
        if (! empty($this->def['sensitive']) && ($self = $this->selfColumn())) {
            $selects[] = DB::raw("t.{$self} as \"__owner\"");
        }

        return $q->select($selects);
    }

    public function list(array $params): array
    {
        $q = $this->selectQuery();

        $search = trim((string) ($params['search'] ?? ''));
        if ($search !== '') {
            $exprs = ['t.id::text'];
            $restricted = $this->sensitiveRestrictions();
            foreach ($this->def['fields'] as $fieldKey => $spec) {
                if (! empty($spec['encrypted']) || isset($restricted[$fieldKey])) {
                    continue; // never search inside encrypted or masked values
                }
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

        // child rows of one parent record (e.g. the tasks of one onboarding): ?parentId=<id>
        if (! empty($this->def['parent']) && ctype_digit((string) ($params['parentId'] ?? ''))) {
            $q->where("t.{$this->def['parent']}", (int) $params['parentId']);
        }
        // rows of one employee (profile sections): ?employeeUserId=<users.id>
        if (ctype_digit((string) ($params['employeeUserId'] ?? '')) && ($self = $this->selfColumn())) {
            $q->where("t.{$self}", (int) $params['employeeUserId']);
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
        $this->loadCustomValues($rows->pluck('id')->map(fn ($id) => (int) $id)->all());

        return [
            'items' => $rows->map(fn ($r) => $this->format($r))->values()->all(),
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * Phase 2 row 146: may the caller export this module's list? Company owner always (when they can read it);
     * HR / Manager / custom roles need export-{slug}; employees never.
     */
    public function canExport(): bool
    {
        if (! $this->allows('read')) {
            return false;
        }
        if ($this->ctx->isSuperAdmin() || $this->ctx->tier === 'company') {
            return true;
        }
        if (! $this->ctx->isStaff()) {
            return false;
        }
        $perm = RoleAccess::exportPermission($this->key, $this->def);

        return $perm !== null && $this->ctx->can($perm);
    }

    /** CSV of every row the caller can see with the given filters (same scope / masking as the list). */
    public function exportCsv(array $params): array
    {
        $rows = [];
        $page = 1;
        do {
            $chunk = $this->list(['page' => $page, 'pageSize' => self::MAX_PAGE_SIZE] + $params);
            array_push($rows, ...$chunk['items']);
            $page++;
        } while (count($chunk['items']) === self::MAX_PAGE_SIZE && count($rows) < 20000);
        $labels = $this->def['formConfig']['labels'] ?? [];
        $cols = [];
        foreach ($rows as $r) {
            foreach (array_keys($r) as $k) {
                if (! str_starts_with((string) $k, '_') && ! isset($cols[$k]) && ! is_array($r[$k])) {
                    $cols[$k] = $k === 'id' ? 'ID' : ($labels[$k] ?? \Illuminate\Support\Str::headline((string) $k));
                }
            }
        }
        $safe = fn ($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v) ? "'" . $v : $v;
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_values($cols));
        foreach ($rows as $r) {
            fputcsv($fh, array_map(fn ($k) => $safe(is_bool($r[$k] ?? null) ? (($r[$k] ?? false) ? 'Yes' : 'No') : ($r[$k] ?? '')), array_keys($cols)));
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        return [$csv, count($rows)];
    }

    public function find(int $id): array
    {
        $row = $this->selectQuery()->where('t.id', $id)->first();
        if (! $row) {
            throw new HttpException(404, "{$this->def['title']} record #{$id} not found.");
        }
        $this->loadCustomValues([$id]);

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
                if ($this->actionAllowed($action, $key)
                    && (! isset($action['visible']) || ($action['visible'])($out, $this))) {
                    $keys[] = $key;
                }
            }
            $out['_actions'] = implode(',', $keys);
        }

        if (FormConfig::enabled($this->def)) {
            foreach (FormConfig::customFields($this->ctx->companyId, $this->key) as $field) {
                $out[$field['key']] = $this->customValues[(int) $row->id][$field['key']] ?? null;
            }
        }
        // sensitive data: the person's own row is never masked; others need the permission
        $own = isset($row->__owner) && (int) $row->__owner === (int) $this->ctx->user->id;
        if (! $own) {
            foreach ($this->sensitiveRestrictions() as $key => $mode) {
                if ($mode === 'mask' && isset($out[$key]) && $out[$key] !== '') {
                    $out[$key] = self::mask((string) $out[$key]);
                } elseif ($mode === 'hidden') {
                    unset($out[$key]);
                }
            }
        }
        foreach ($own ? FieldAccess::forContext($this->ctx, $this->key) : $this->fieldAccess() as $key => $access) {
            if ($access === 'hidden' && $key !== 'id') {
                unset($out[$key]);
            }
        }
        // per-viewer presentation (e.g. 360° feedback content hidden from the person it is about)
        if (isset($this->def['present'])) {
            $out = ($this->def['present'])($out, $this);
        }

        return $out;
    }

    // ------------------------------------------------------------------ configuration

    /** @var array<int, array<string, string>> custom field values of the rows being formatted */
    private array $customValues = [];

    private function loadCustomValues(array $ids): void
    {
        $this->customValues = FormConfig::enabled($this->def)
            ? FormConfig::loadValues($this->ctx->companyId, $this->key, $ids)
            : [];
    }

    /** field => read|hidden for the caller (field-level security). */
    public function fieldAccess(): array
    {
        $access = FieldAccess::forContext($this->ctx, $this->key);
        // employees only ever write their own rows (self service), where nothing is masked
        $ownWritesOnly = $this->ctx->isEmployee() && $this->selfColumn();
        foreach ($ownWritesOnly ? [] : $this->sensitiveRestrictions() as $key => $mode) {
            // masked = read-only for this caller; restricted groups disappear entirely
            if (($access[$key] ?? null) !== 'hidden') {
                $access[$key] = $mode === 'hidden' ? 'hidden' : 'read';
            }
        }

        return $access;
    }

    /**
     * `sensitive` => [field => ['mask'|'hidden', permission]]: what this caller may not see in
     * clear. Company owners and the super admin see everything; HR / custom roles need the
     * permission; employees only see their own values (see format()).
     *
     * @return array<string, string> field => mask|hidden
     */
    public function sensitiveRestrictions(): array
    {
        if (empty($this->def['sensitive']) || $this->ctx->isSuperAdmin() || ($this->ctx->tier === 'company' && ! $this->ctx->support)) {
            return [];
        }
        $out = [];
        foreach ($this->def['sensitive'] as $key => [$mode, $permission]) {
            // platform support sessions never see sensitive values, whatever the account may see
            if ($this->ctx->support || ! $this->ctx->isStaff() || ! $this->ctx->can($permission)) {
                $out[$key] = $mode;
            }
        }

        return $out;
    }

    /** "123456789012" → "XXXXXXXX9012" */
    public static function mask(string $value): string
    {
        $len = mb_strlen($value);

        return $len <= 4 ? str_repeat('X', $len) : str_repeat('X', $len - 4) . mb_substr($value, -4);
    }

    /**
     * Company configuration + field security on a write payload. Returns the payload for the
     * built-in fields and the custom field values to store after the write.
     *
     * @return array{0: array, 1: array<string, ?string>}
     */
    private function prepareInput(array $input, bool $creating): array
    {
        $locked = [];
        foreach ($this->fieldAccess() as $key => $access) {
            unset($input[$key]); // read-only and hidden fields are never written by this role
            $locked[] = $key;
        }
        if (! FormConfig::enabled($this->def) || ! $this->ctx->companyId) {
            return [$input, []];
        }

        return FormConfig::apply($this->ctx->companyId, $this->key, $this->def, $input, $creating, $locked);
    }

    private function saveCustomValues(int $id, array $values): void
    {
        if ($values && $this->ctx->companyId) {
            FormConfig::saveValues($this->ctx->companyId, $this->key, $id, $values);
        }
    }

    /** Short human reference of a row for the audit trail ("Users #12 Priya Patel"). */
    private function auditLabel(array $row): string
    {
        $first = array_key_first($this->def['fields']);
        $name = $first !== null && isset($row[$first]) && is_scalar($row[$first]) ? ' ' . $row[$first] : '';

        return "{$this->def['title']} #{$row['id']}{$name}";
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
        if (! empty($spec['encrypted']) && $value !== null && $value !== '') {
            try {
                return \Illuminate\Support\Facades\Crypt::decryptString((string) $value);
            } catch (\Throwable) {
                return null; // unreadable (other app key): never leak the cipher text
            }
        }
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
        [$input, $custom] = $this->prepareInput($input, true);
        $this->assertUnique($input, null);

        $id = $this->guarded(function () use ($input, $custom) {
            if (isset($this->def['create'])) {
                $id = (int) ($this->def['create'])($input, $this);
            } else {
                $row = $this->toDbRow($input, true);
                $row = $this->autofill($this->table(), $row);
                $id = DB::table($this->table())->insertGetId($row);
                if (isset($this->def['afterSave'])) {
                    ($this->def['afterSave'])($id, $input, true, $this);
                }
            }
            $this->saveCustomValues((int) $id, $custom);

            return $id;
        });

        AccessScope::flush();
        $created = $this->find((int) $id);
        AuditLog::record('created', $this->key, $id, 'Created ' . $this->auditLabel($created),
            array_map(fn ($v) => [null, $v], array_filter($created, fn ($v, $k) => $v !== null && $v !== '' && ! str_starts_with($k, '_'), ARRAY_FILTER_USE_BOTH)), $this->ctx->user, $this->ctx->companyId);

        return $created;
    }

    public function update(int $id, array $input): array
    {
        $this->authorize('update');
        $before = $this->find($id); // scope + existence check
        $this->assertStillPending($id, 'changed');
        [$input, $custom] = $this->prepareInput($input, false);
        $this->assertUnique($input, $id);

        $this->guarded(function () use ($id, $input, $custom) {
            $this->saveCustomValues($id, $custom);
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

        AccessScope::flush();
        $after = $this->find($id);
        $changes = AuditLog::diff($before, $after);
        if ($changes) {
            AuditLog::record('updated', $this->key, $id, 'Updated ' . $this->auditLabel($after), $changes, $this->ctx->user, $this->ctx->companyId);
        }

        return $after;
    }

    public function delete(int $id): void
    {
        $this->authorize('delete');
        $before = $this->find($id);
        $this->assertStillPending($id, 'cancelled');
        // Phase 2 (row 141): an employee withdrawing their own pending request cancels it, so it
        // stays in the request history instead of disappearing (RequestHistory::apply)
        if (isset($this->def['cancelOnDelete']) && $this->ctx->isEmployee()) {
            $this->guarded(fn () => ($this->def['cancelOnDelete'])($id));
            AuditLog::record('cancelled', $this->key, $id, 'Cancelled ' . $this->auditLabel($before), ['status' => [$before['status'] ?? 'Pending', 'Cancelled']], $this->ctx->user, $this->ctx->companyId);

            return;
        }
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
        if (FormConfig::enabled($this->def) && ! SchemaCache::hasColumn($this->table(), 'deleted_at')) {
            FormConfig::deleteValues($this->key, $id);
        }
        AuditLog::record('deleted', $this->key, $id, 'Deleted ' . $this->auditLabel($before),
            array_map(fn ($v) => [$v, null], array_filter($before, fn ($v, $k) => $v !== null && $v !== '' && ! str_starts_with($k, '_'), ARRAY_FILTER_USE_BOTH)), $this->ctx->user, $this->ctx->companyId);
    }

    /**
     * `lockAfterDecision`: an employee may edit or cancel their own request only while it is
     * still pending. Once a manager approved/rejected it, the record is history.
     */
    private function assertStillPending(int $id, string $verb): void
    {
        if (empty($this->def['lockAfterDecision']) || ! $this->ctx->isEmployee()) {
            return;
        }
        $status = strtolower((string) DB::table($this->table())->where('id', $id)->value('status'));
        if ($status !== '' && $status !== 'pending') {
            throw ValidationException::withMessages(['_' => "This request is already {$status} and can no longer be {$verb}."]);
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
                    if (! empty($spec['encrypted'])) {
                        $row[$spec['col']] = $this->blank($value) ? null : \Illuminate\Support\Facades\Crypt::encryptString(trim((string) $value));
                        break;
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
                    if ($row[$spec['fk']] !== null && ! AccessScope::covers($this->ctx, $row[$spec['fk']])) {
                        throw ValidationException::withMessages([$key => 'That person is outside your access scope.']);
                    }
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

        if ($creating) {
            $this->assertRequired($row, $input);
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
                if (isset($spec['min']) && (float) $clean < (float) $spec['min']) {
                    throw ValidationException::withMessages([$key => "Must be at least {$spec['min']}."]);
                }
                if (isset($spec['max']) && (float) $clean > (float) $spec['max']) {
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
                if (! empty($spec['upper'])) {
                    $text = strtoupper($text);
                }
                if ((isset($spec['min']) || isset($spec['max'])) && is_numeric($text)) {
                    if (isset($spec['min']) && (float) $text < (float) $spec['min']) {
                        throw ValidationException::withMessages([$key => "Must be at least {$spec['min']}."]);
                    }
                    if (isset($spec['max']) && (float) $text > (float) $spec['max']) {
                        throw ValidationException::withMessages([$key => "Must be at most {$spec['max']}."]);
                    }
                }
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

    /**
     * Every NOT NULL column that the SPA can write must be present when creating a row.
     * Stops the old behaviour of silently inventing "General" names and first-parent FKs.
     */
    private function assertRequired(array $row, array $input): void
    {
        $required = [];
        foreach ($this->def['fields'] as $key => $spec) {
            $column = match ($spec['kind']) {
                'col' => ! str_contains($spec['col'], '.') ? $spec['col'] : null,
                'ref', 'user' => $spec['fk'],
                default => null,
            };
            if ($column === null || ! SchemaCache::hasColumn($this->table(), $column)) {
                continue;
            }
            if (! (SchemaCache::column($this->table(), $column)['required'] ?? false)) {
                continue;
            }
            $required[$column] = $key;
        }

        $errors = [];
        foreach ($required as $column => $key) {
            if (! array_key_exists($column, $row) || $row[$column] === null || $row[$column] === '') {
                $errors[$key] = $this->labelOf($key) . ' is required.';
            }
        }
        // status is a first-class SPA field even when it is not in `fields`
        $s = $this->def['status'];
        if (empty($this->def['statusLocked']) && in_array($s['kind'], ['col'], true) && ! str_contains($s['col'], '.')
            && (SchemaCache::column($this->table(), $s['col'])['required'] ?? false)
            && ! array_key_exists($s['col'], $row)) {
            $errors['status'] ??= 'status is required.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Def-level `unique` rules: [[column, …], …] or [column => label]. */
    private function assertUnique(array $input, ?int $id): void
    {
        foreach ($this->def['unique'] ?? [] as $ruleKey => $rule) {
            $columns = is_array($rule) ? $rule : [$rule];
            $where = [];
            foreach ($columns as $column) {
                $key = $this->fieldKeyFor($column);
                $value = $input[$key] ?? null;
                // employees always write their own rows: the owner column is theirs even when not sent
                if ($this->ctx->isEmployee() && $column === $this->selfColumn()) {
                    $value = (string) $this->ctx->user->id;
                }
                if ($this->blank($value)) {
                    continue 2; // nothing supplied: nothing to clash with
                }
                $spec = $this->def['fields'][$key] ?? null;
                try {
                    $where[$column] = match ($spec['kind'] ?? 'col') {
                        // never create a reference just to run a uniqueness check
                        'ref' => $this->resolveRef($spec + ['create' => false], (string) $value, $key),
                        'user' => $this->resolveUser((string) $value, $key),
                        'bool' => $this->boolWrite($spec, (string) $value),
                        default => $this->convert($this->table(), $column, $value, $key, $spec ?? []),
                    };
                } catch (ValidationException) {
                    return; // unknown reference: the write itself will report it
                }
            }
            if (! $where) {
                continue;
            }
            $q = DB::table($this->table())->where($where);
            if ($id !== null) {
                $q->where('id', '!=', $id);
            }
            if (SchemaCache::hasColumn($this->table(), 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            if (SchemaCache::hasColumn($this->table(), 'company_id')) {
                $q->where('company_id', $this->ctx->companyId);
            } elseif (SchemaCache::hasColumn($this->table(), 'created_by') && ! $this->ctx->isSuperAdmin()) {
                $q->whereIn('created_by', $this->ctx->companyUserIds);
            }
            if ($q->exists()) {
                $labels = array_map(fn ($c) => $this->labelOf($this->fieldKeyFor($c)), array_keys($where));
                throw ValidationException::withMessages([
                    $this->fieldKeyFor($columns[0]) => implode(' + ', $labels) . ' already exists.',
                ]);
            }
        }
    }

    private function fieldKeyFor(string $column): string
    {
        foreach ($this->def['fields'] as $key => $spec) {
            if (($spec['kind'] === 'col' && ($spec['col'] ?? null) === $column)
                || (in_array($spec['kind'], ['ref', 'user'], true) && ($spec['fk'] ?? null) === $column)) {
                return $key;
            }
        }

        return $column;
    }

    /** Def-level `protect`: child tables that must not be orphaned or silently cascaded. */
    private function assertNoDependents(int $id): void
    {
        foreach ($this->def['protect'] ?? [] as $table => $column) {
            if (! SchemaCache::hasTable($table) || ! SchemaCache::hasColumn($table, $column)) {
                continue;
            }
            $q = DB::table($table)->where($column, $id);
            if (SchemaCache::hasColumn($table, 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            $count = $q->count();
            if ($count > 0) {
                throw ValidationException::withMessages([
                    '_' => "This {$this->def['title']} is still used by {$count} " . str_replace('_', ' ', $table) . ' record(s). Remove or reassign them first.',
                ]);
            }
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
    /**
     * Select options for one writable field. Safe to call from a form-option closure: unlike
     * meta() it never resolves the module's whole meta payload (which would recurse).
     */
    public function optionValues(string $key): array
    {
        $spec = $this->def['fields'][$key] ?? null;
        if (! $spec) {
            return [];
        }

        switch ($spec['kind']) {
            case 'ref':
                $q = DB::table("{$spec['table']} as r");
                $this->applyTenantScope($q, $spec['table'], 'r');
                if (SchemaCache::hasColumn($spec['table'], 'deleted_at')) {
                    $q->whereNull('r.deleted_at');
                }

                return $q->selectRaw("({$spec['label']})::text as label")->orderBy('label')
                    ->limit(300)->pluck('label')->filter()->unique()->values()->all();
            case 'user':
                $q = DB::table('users')->where('type', '!=', 'superadmin');
                if (! $this->ctx->isSuperAdmin()) {
                    $q->whereIn('id', $this->ctx->companyUserIds);
                }
                if (($allowed = AccessScope::allowedUserIds($this->ctx)) !== null) {
                    $q->whereIn('id', $allowed ?: [0]);
                }

                return $q->orderBy('name')->limit(500)->pluck('name')->values()->all();
            case 'bool':
                return $spec['labels'];
            case 'expr':
                return isset($spec['options']) && $spec['options'] instanceof \Closure ? array_values(($spec['options'])($this)) : [];
            case 'col':
                $values = $this->allowedValues($spec);

                return $values === null ? [] : array_map([F::class, 'humanize'], $values);
            default:
                return [];
        }
    }

    /** Allowed status labels for this module (same list meta() exposes as `statuses`). */
    public function statusValues(): array
    {
        $s = $this->def['status'];

        return array_values(match ($s['kind']) {
            'bool' => $s['labels'],
            'const' => [$s['value']],
            'expr' => $s['labels'],
            default => array_map([F::class, 'humanize'], $s['values'] ?? SchemaCache::enum($this->table(), $s['col']) ?? []),
        });
    }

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
                    if (($allowed = AccessScope::allowedUserIds($this->ctx)) !== null) {
                        $q->whereIn('id', $allowed ?: [0]);
                    }
                    $options[$key] = $q->orderBy('name')->limit(500)->pluck('name')->values()->all();
                    break;
                case 'bool':
                    $options[$key] = $spec['labels'];
                    break;
                case 'col':
                    if (($values = $this->allowedValues($spec)) !== null) {
                        $options[$key] = array_map([F::class, 'humanize'], $values);
                    } elseif (isset($spec['options'])) {
                        $options[$key] = array_values($spec['options'] instanceof \Closure ? ($spec['options'])($this) : $spec['options']);
                    }
                    break;
                case 'expr':
                    if (empty($spec['writable'])) {
                        $readonly[] = $key;
                    } elseif (isset($spec['options']) && $spec['options'] instanceof \Closure) {
                        $options[$key] = array_values(($spec['options'])($this));
                    }
                    break;
                case 'none':
                    $readonly[] = $key;
                    break;
            }
        }

        $s = $this->def['status'];
        $statuses = match ($s['kind']) {
            'bool' => $s['labels'],
            'const' => [$s['value']],
            'expr' => $s['labels'],
            default => array_map([F::class, 'humanize'], $s['values'] ?? SchemaCache::enum($this->table(), $s['col']) ?? []),
        };

        $actions = [];
        foreach ($this->def['rowActions'] ?? [] as $key => $action) {
            if (! $this->actionAllowed($action, $key)) {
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

        // field-level security: read-only fields leave the form, hidden ones disappear entirely
        $access = $this->fieldAccess();
        $hidden = array_keys(array_filter($access, fn ($a) => $a === 'hidden'));
        $readonly = array_values(array_unique(array_merge($readonly, array_keys(array_filter($access, fn ($a) => $a === 'read')))));
        foreach ($hidden as $key) {
            unset($options[$key]);
        }
        $configurable = FormConfig::enabled($this->def) && $this->ctx->companyId;
        $customFields = $configurable
            ? array_values(array_filter(FormConfig::customFields($this->ctx->companyId, $this->key), fn ($f) => ! in_array($f['key'], $hidden, true)))
            : [];

        return [
            'key' => $this->key,
            'hidden' => $hidden,
            // fields this caller may see but never write (field security, masked sensitive data)
            'locked' => array_keys($access),
            'customFields' => $customFields,
            'fieldSettings' => $configurable ? (object) FormConfig::overrides($this->ctx->companyId, $this->key, $this->def) : (object) [],
            'configurable' => (bool) $configurable,
            'statuses' => array_values($statuses),
            'statusEditable' => in_array($s['kind'], ['col', 'bool'], true) && empty($this->def['statusLocked']),
            'options' => $options,
            'readonly' => $readonly,
            // Shape of the module for clients that have no record to copy (mobile "new" form)
            'fields' => $this->fieldManifest($options, $readonly),
            'form' => isset($this->def['form']) ? $this->resolveFormFields($this->def['form']) : null,
            'actions' => $actions,
            'dateFilter' => isset($this->def['dateFilter']) ? $this->def['dateFilter']['label'] : null,
            // Phase 2: edits take an "Effective from" date (EffectiveDating)
            'effectiveDated' => ! empty($this->def['effectiveDated']),
            'can' => [
                'create' => $this->allows('create'),
                'read' => $this->allows('read'),
                'update' => $this->allows('update'),
                'delete' => $this->allows('delete'),
            ],
        ];
    }

    /**
     * Writability + control type for every field, so a client can render a create form
     * without an existing record to inspect.
     */
    private function fieldManifest(array $options, array $readonly): array
    {
        $out = [];
        foreach ($this->def['fields'] as $key => $spec) {
            if (in_array($key, $readonly, true)) {
                continue;
            }
            $cast = $spec['cast'] ?? null;
            $types = ['number' => 'number', 'int' => 'number', 'money' => 'money', 'date' => 'date', 'time' => 'text', 'datetime' => 'text'];
            $type = match (true) {
                $spec['kind'] === 'bool' => 'select',
                in_array($spec['kind'], ['ref', 'user'], true) => 'select',
                isset($options[$key]) => 'select',
                isset($spec['min'], $spec['max']) => 'number',
                $cast !== null && isset($types[$cast]) => $types[$cast],
                default => 'text',
            };
            $column = $spec['kind'] === 'col' && ! str_contains($spec['col'], '.') ? $spec['col'] : null;
            $out[] = [
                'key' => $key,
                'type' => $type,
                'required' => $column !== null && (SchemaCache::column($this->table(), $column)['required'] ?? false),
                'options' => $options[$key] ?? null,
            ];
        }

        return $out;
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
    public function actionAllowed(array $action, ?string $key = null): bool
    {
        if ($key !== null && $this->ctx->support && in_array($key, SupportAccess::BLOCKED_ACTIONS, true)) {
            return false; // files, letters, passwords and sign-ins stay out of support sessions
        }
        if (! empty($action['admin']) && ! $this->ctx->isTenantAdmin()) {
            return false;
        }
        // Phase 2 row 146: approval-type actions follow the role matrix (approve-{slug} / reject-{slug})
        if ($this->ctx->isStaff() && $key !== null && ($matrix = RoleAccess::actionPermission($this->key, $this->def, $key))) {
            return $this->ctx->can($matrix);
        }
        // staff need the action's own permission (assign-assets, process-payroll-runs, …)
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
        if (! $this->actionAllowed($spec, $action)) {
            throw new HttpException(403, "You are not allowed to {$spec['label']}.");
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
        AuditLog::record('action', $this->key, $id, "{$spec['label']}: " . $this->auditLabel($row) . (isset($result['message']) ? " — {$result['message']}" : ''), [], $this->ctx->user, $this->ctx->companyId);

        try {
            $result['row'] = $this->find($id);
        } catch (HttpException) {
            $result['row'] = null; // e.g. the action removed the record
        }

        return $result;
    }
}
