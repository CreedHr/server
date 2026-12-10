<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Tenant (company account) lifecycle — requirements Section A, "Tenant Lifecycle Management".
 *
 *  active     normal (tenant_state null)
 *  suspended  nobody in the company can sign in (unpaid, abuse, on request); reversible
 *  archived   read-only: only the account owner can sign in, to look things up or export
 *  closing    deletion scheduled: like archived, until deletion_due_at; can be cancelled
 *  deleted    purged; the company row stays as an anonymised placeholder so GST invoices
 *             and payment orders (which the platform must keep) still point somewhere
 *
 * export() and purge() share one map of "which rows belong to this company", built from the
 * schema: company_id / created_by / user_id columns, then child tables through foreign keys.
 */
class Tenants
{
    public const LABELS = [
        'active' => 'Active', 'suspended' => 'Suspended', 'archived' => 'Archived (read-only)',
        'closing' => 'Deletion scheduled', 'deleted' => 'Deleted',
    ];

    /** Platform tables that never hold one company's data. */
    private const SKIP = [
        'migrations', 'personal_access_tokens', 'password_reset_tokens', 'password_resets', 'sessions',
        'jobs', 'job_batches', 'failed_jobs', 'cache', 'cache_locks', 'plans', 'permissions',
        'tenant_exports', 'tenant_events', 'languages', 'currencies', 'coupons', 'landing_page_settings',
    ];

    /** Kept after deletion: the platform's own tax and payment records (GST law: keep invoices). */
    private const RETAIN = ['invoices', 'plan_orders'];

    /** Never exported in clear text. */
    private const SECRET_COLUMNS = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'google2fa_secret', 'api_token', 'token'];

    // ------------------------------------------------------------------ state

    public static function ready(): bool
    {
        return SchemaCache::hasColumn('users', 'tenant_state');
    }

    public static function state(?object $company): string
    {
        return $company && ! empty($company->tenant_state) ? (string) $company->tenant_state : 'active';
    }

    /** The company account id for any user (the company itself, or the company that created them). */
    public static function companyOf(?User $user): ?int
    {
        if (! $user || $user->type === 'superadmin') {
            return null;
        }

        return ActiveRole::companyId($user);
    }

    /** All user ids of a company: the owner account plus everyone it created. */
    public static function userIds(int $companyId): array
    {
        return array_map('intval', DB::table('users')->where('id', $companyId)->orWhere('created_by', $companyId)->pluck('id')->all());
    }

    /**
     * Whether a user of this company may sign in / use the API, and why not.
     * Returns null when allowed, otherwise [code, message].
     */
    public static function block(?object $company, ?User $user, string $method = 'GET'): ?array
    {
        $state = self::state($company);
        if ($state === 'active' || ! $user) {
            return null;
        }
        $owner = $user->type === 'company';
        if (in_array($state, ['suspended', 'deleted'], true)) {
            return ['tenant_suspended', $state === 'deleted'
                ? 'This company account has been deleted.'
                : 'This company account is suspended. ' . ($owner ? 'Contact support to reactivate it.' : 'Contact your company admin.')];
        }
        // archived / closing: owner only, read-only
        if (! $owner) {
            return ['tenant_archived', $state === 'closing'
                ? 'This company account is scheduled for deletion. Contact your company admin.'
                : 'This company account is archived. Contact your company admin.'];
        }
        if (! in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return ['tenant_read_only', $state === 'closing'
                ? 'The account is scheduled for deletion and is read-only. Cancel the deletion in Settings → Account & data to make changes.'
                : 'The account is archived and read-only. Contact support to restore it.'];
        }

        return null;
    }

    public static function graceDays(): int
    {
        $v = (int) (DB::table('settings')->where('key', 'tenant_deletion_grace_days')
            ->whereIn('user_id', DB::table('users')->where('type', 'superadmin')->pluck('id'))->value('value') ?? 0);

        return $v >= 1 && $v <= 365 ? $v : 30;
    }

    public static function event(int $companyId, string $event, ?string $note = null, ?User $actor = null): void
    {
        if (! Schema::hasTable('tenant_events')) {
            return;
        }
        DB::table('tenant_events')->insert([
            'company_id' => $companyId,
            'company_name' => DB::table('users')->where('id', $companyId)->value('name'),
            'event' => $event, 'note' => $note ? mb_substr($note, 0, 1000) : null,
            'actor_id' => $actor?->id, 'actor_name' => $actor?->name, 'created_at' => now(),
        ]);
        AuditLog::record('tenant_' . $event, 'companies', $companyId, $note, [], $actor, $companyId);
    }

    public static function revokeTokens(int $companyId, bool $exceptOwner = false): void
    {
        $ids = self::userIds($companyId);
        if ($exceptOwner) {
            $ids = array_values(array_diff($ids, [$companyId]));
        }
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $ids)->delete();
    }

    private static function company(int $id): object
    {
        $c = DB::table('users')->where('id', $id)->where('type', 'company')->first();
        if (! $c) {
            throw ValidationException::withMessages(['_' => 'Company not found.']);
        }

        return $c;
    }

    private static function setState(int $id, ?string $state, ?string $reason = null, ?Carbon $due = null): void
    {
        DB::table('users')->where('id', $id)->update([
            'tenant_state' => $state, 'tenant_state_reason' => $reason, 'tenant_state_at' => $state ? now() : null,
            'deletion_due_at' => $due, 'updated_at' => now(),
        ]);
    }

    public static function suspend(int $id, string $reason, ?User $actor): void
    {
        $c = self::company($id);
        if (in_array(self::state($c), ['deleted'], true)) {
            throw ValidationException::withMessages(['_' => 'This company has been deleted.']);
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for the suspension.']);
        }
        self::setState($id, 'suspended', $reason);
        self::revokeTokens($id);
        self::event($id, 'suspended', $reason, $actor);
        self::notify($c, 'Your account has been suspended', "Your {$c->name} account on " . self::appName() . " has been suspended.\n\nReason: {$reason}\n\nContact support to reactivate it.");
    }

    public static function archive(int $id, ?string $reason, ?User $actor): void
    {
        $c = self::company($id);
        if (self::state($c) === 'deleted') {
            throw ValidationException::withMessages(['_' => 'This company has been deleted.']);
        }
        self::setState($id, 'archived', $reason ?: null);
        self::revokeTokens($id, true);
        self::event($id, 'archived', $reason, $actor);
    }

    /** Back to active from suspended, archived or closing. */
    public static function reactivate(int $id, ?User $actor, string $event = 'reactivated'): void
    {
        $c = self::company($id);
        if (self::state($c) === 'deleted') {
            throw ValidationException::withMessages(['_' => 'A deleted company cannot be restored.']);
        }
        if (self::state($c) === 'active') {
            throw ValidationException::withMessages(['_' => 'The company is already active.']);
        }
        self::setState($id, null);
        self::event($id, $event, null, $actor);
    }

    public static function scheduleDeletion(int $id, ?string $reason, ?User $actor, ?int $days = null): Carbon
    {
        $c = self::company($id);
        if (in_array(self::state($c), ['closing', 'deleted'], true)) {
            throw ValidationException::withMessages(['_' => self::state($c) === 'deleted' ? 'This company has already been deleted.' : 'Deletion is already scheduled.']);
        }
        $due = now()->addDays($days ?? self::graceDays())->startOfDay();
        self::setState($id, 'closing', $reason ?: null, $due);
        self::revokeTokens($id, true);
        self::event($id, 'deletion_scheduled', trim(($reason ?: '') . ' (data deleted on ' . $due->format('d M Y') . ')'), $actor);
        self::notify($c, 'Your account is scheduled for deletion',
            "Your {$c->name} account on " . self::appName() . ' is scheduled for deletion on ' . $due->format('d M Y') . ".\n\n"
            . "Until then only the account owner can sign in, to export data or cancel the deletion (Settings → Account & data). After that date all company data is permanently deleted.");

        return $due;
    }

    /** Who scheduled the deletion: the owner can only cancel a deletion they asked for. */
    public static function scheduledByOwner(int $id): bool
    {
        $actor = DB::table('tenant_events')->where('company_id', $id)->where('event', 'deletion_scheduled')->orderByDesc('id')->value('actor_id');

        return (int) $actor === $id;
    }

    public static function cancelDeletion(int $id, ?User $actor): void
    {
        if (self::state(self::company($id)) !== 'closing') {
            throw ValidationException::withMessages(['_' => 'No deletion is scheduled for this company.']);
        }
        self::setState($id, null);
        self::event($id, 'deletion_cancelled', null, $actor);
    }

    // ------------------------------------------------------------------ feature overrides

    /** @return array{on: string[], off: string[]} */
    public static function overrides(?object $company): array
    {
        $raw = $company && ! empty($company->feature_overrides) ? json_decode((string) $company->feature_overrides, true) : [];
        $valid = array_keys(Billing::MODULE_GROUPS);

        return [
            'on' => array_values(array_intersect((array) ($raw['on'] ?? []), $valid)),
            'off' => array_values(array_intersect((array) ($raw['off'] ?? []), $valid)),
        ];
    }

    /** Plan module groups (null = all) adjusted by the company's own switches. */
    public static function applyOverrides(?array $planGroups, ?object $company): ?array
    {
        $o = self::overrides($company);
        if (! $o['on'] && ! $o['off']) {
            return $planGroups;
        }
        $groups = $planGroups ?? array_keys(Billing::MODULE_GROUPS);
        $groups = array_values(array_diff(array_unique(array_merge($groups, $o['on'])), $o['off']));

        return $groups;
    }

    /** Store switches from labels ("Payroll", …) or keys; groups equal to the plan are dropped. */
    public static function setOverrides(int $id, array $on, array $off, ?User $actor): array
    {
        $c = self::company($id);
        $toKey = function (array $list): array {
            $out = [];
            foreach ($list as $v) {
                $v = trim((string) $v);
                $key = array_key_exists($v, Billing::MODULE_GROUPS) ? $v : array_search($v, Billing::MODULE_GROUPS, true);
                if ($key === false || $key === null) {
                    throw ValidationException::withMessages(['_' => "Unknown module group '{$v}'."]);
                }
                $out[] = $key;
            }

            return array_values(array_unique($out));
        };
        $on = $toKey($on);
        $off = $toKey($off);
        if (array_intersect($on, $off)) {
            throw ValidationException::withMessages(['_' => 'A module group cannot be both switched on and switched off.']);
        }
        if (in_array('core', $off, true)) {
            throw ValidationException::withMessages(['_' => 'People & organization cannot be switched off.']);
        }
        $value = ($on || $off) ? json_encode(['on' => $on, 'off' => $off]) : null;
        DB::table('users')->where('id', $id)->update(['feature_overrides' => $value, 'updated_at' => now()]);
        $label = fn (array $l) => $l ? implode(', ', array_map(fn ($k) => Billing::MODULE_GROUPS[$k], $l)) : 'none';
        self::event($id, 'features_changed', 'Extra: ' . $label($on) . '; switched off: ' . $label($off), $actor);

        return ['on' => $on, 'off' => $off];
    }

    // ------------------------------------------------------------------ data map

    private static ?array $schema = null;

    /** @return array{cols: array<string, string[]>, fks: array<string, array<string, string>>} */
    private static function schema(): array
    {
        if (self::$schema === null) {
            $cols = [];
            foreach (DB::select("select table_name, column_name from information_schema.columns where table_schema = current_schema() order by table_name, ordinal_position") as $r) {
                $cols[$r->table_name][] = $r->column_name;
            }
            $fks = [];
            foreach (DB::select("select kcu.table_name, kcu.column_name, ccu.table_name as ref
                    from information_schema.table_constraints tc
                    join information_schema.key_column_usage kcu on kcu.constraint_name = tc.constraint_name and kcu.table_schema = tc.table_schema
                    join information_schema.constraint_column_usage ccu on ccu.constraint_name = tc.constraint_name and ccu.table_schema = tc.table_schema
                    where tc.constraint_type = 'FOREIGN KEY' and tc.table_schema = current_schema()") as $r) {
                $fks[$r->table_name][$r->column_name] = $r->ref;
            }
            self::$schema = ['cols' => $cols, 'fks' => $fks];
        }

        return self::$schema;
    }

    /**
     * table => SQL condition selecting this company's rows, with the order to process them
     * (parents first). Ids are integers from the database, so they are inlined safely.
     *
     * @return array<string, array{where: string, depth: int}>
     */
    public static function map(int $companyId): array
    {
        ['cols' => $cols, 'fks' => $fks] = self::schema();
        $ids = implode(',', self::userIds($companyId) ?: [0]);
        $cid = (int) $companyId;
        $map = [];

        foreach ($cols as $table => $columns) {
            if (in_array($table, self::SKIP, true)) {
                continue;
            }
            $has = fn (string $c) => in_array($c, $columns, true);
            $toUsers = fn (string $c) => $has($c) && (($fks[$table][$c] ?? 'users') === 'users');
            $conds = [];
            if ($table === 'users') {
                $conds[] = "id in ({$ids})";
            } else {
                if ($toUsers('company_id')) {
                    $conds[] = "company_id = {$cid}";
                }
                if ($toUsers('created_by')) {
                    $conds[] = "created_by in ({$ids})";
                }
                if ($toUsers('user_id')) {
                    $conds[] = "user_id in ({$ids})";
                }
                if ($has('employee_id') && ($fks[$table]['employee_id'] ?? null) === 'users') {
                    $conds[] = "employee_id in ({$ids})";
                }
                if (in_array($table, ['model_has_roles', 'model_has_permissions'], true)) {
                    $conds[] = "model_id in ({$ids})";
                }
                if ($has('tokenable_id')) {
                    $conds[] = "tokenable_id in ({$ids})";
                }
            }
            if ($conds) {
                $map[$table] = ['where' => '(' . implode(' or ', $conds) . ')', 'depth' => 0];
            }
        }

        // child tables: through declared foreign keys, then <name>_id → <names> by naming
        $plural = fn (string $s) => [$s . 's', $s . 'es', preg_replace('/y$/', 'ies', $s)];
        for ($depth = 1; $depth <= 4; $depth++) {
            $added = false;
            foreach ($cols as $table => $columns) {
                if (isset($map[$table]) || in_array($table, self::SKIP, true)) {
                    continue;
                }
                $conds = [];
                foreach ($columns as $col) {
                    if (! str_ends_with($col, '_id') || in_array($col, ['employee_id', 'user_id', 'company_id', 'model_id', 'parent_id'], true)) {
                        continue;
                    }
                    $parent = $fks[$table][$col] ?? null;
                    if ($parent === null) {
                        foreach ($plural(substr($col, 0, -3)) as $p) {
                            if (isset($cols[$p]) && in_array('id', $cols[$p], true)) {
                                $parent = $p;
                                break;
                            }
                        }
                    }
                    if ($parent && $parent !== 'users' && isset($map[$parent]) && $map[$parent]['depth'] < $depth) {
                        $conds[] = "{$col} in (select id from {$parent} where {$map[$parent]['where']})";
                    }
                }
                if ($conds) {
                    $map[$table] = ['where' => '(' . implode(' or ', $conds) . ')', 'depth' => $depth];
                    $added = true;
                }
            }
            if (! $added) {
                break;
            }
        }

        return $map;
    }

    // ------------------------------------------------------------------ export

    /** Builds a zip of CSV files (one per table) with everything the company owns. */
    public static function export(int $companyId, ?User $actor): object
    {
        $c = self::company($companyId);
        $map = self::map($companyId);
        $dir = storage_path('app/private/tenant-exports');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file = $dir . DIRECTORY_SEPARATOR . $companyId . '-' . now()->format('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new StoredZip($file);
        $summary = [];
        $totalRows = 0;
        ksort($map);
        foreach ($map as $table => $info) {
            $rows = DB::select("select * from {$table} where {$info['where']}" . (in_array('id', self::schema()['cols'][$table], true) ? ' order by id' : ''));
            if (! $rows) {
                continue;
            }
            $csv = fopen('php://temp', 'w+');
            fwrite($csv, "\xEF\xBB\xBF");
            fputcsv($csv, array_keys((array) $rows[0]), ',', '"', '');
            foreach ($rows as $r) {
                $r = (array) $r;
                foreach ($r as $k => $v) {
                    if (in_array($k, self::SECRET_COLUMNS, true) && $v !== null && $v !== '') {
                        $r[$k] = '[removed]';
                    } elseif ($table === 'settings' && $k === 'value' && preg_match('/secret|password|apikey|api_key|token/i', (string) ($r['key'] ?? ''))) {
                        $r[$k] = $v === null || $v === '' ? $v : '[removed]';
                    } elseif (is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v)) {
                        $r[$k] = "'" . $v;   // keeps spreadsheet apps from running cell text as a formula
                    }
                }
                fputcsv($csv, array_values($r), ',', '"', '');
            }
            rewind($csv);
            $zip->add("{$table}.csv", stream_get_contents($csv));
            fclose($csv);
            $summary[$table] = count($rows);
            $totalRows += count($rows);
        }
        $zip->add('manifest.json', json_encode([
            'company' => ['id' => $companyId, 'name' => $c->name, 'email' => $c->email],
            'exportedAt' => now()->toIso8601String(), 'exportedBy' => $actor?->name,
            'tables' => $summary, 'rows' => $totalRows,
            'notes' => 'One CSV file per table, UTF-8. Passwords, tokens and secret keys are removed. Uploaded files (documents, photos) are not included: download them from the app.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->close();

        $id = DB::table('tenant_exports')->insertGetId([
            'company_id' => $companyId, 'requested_by' => $actor?->id, 'status' => 'ready',
            'path' => 'tenant-exports/' . basename($file), 'size' => filesize($file),
            'tables' => count($summary), 'rows' => $totalRows, 'expires_at' => now()->addDays(7),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        self::event($companyId, 'exported', count($summary) . " tables, {$totalRows} rows", $actor);

        return DB::table('tenant_exports')->find($id);
    }

    public static function exportPath(object $export): string
    {
        return storage_path('app/private/' . $export->path);
    }

    /** Deletes expired export files. */
    public static function pruneExports(): int
    {
        $n = 0;
        foreach (DB::table('tenant_exports')->where('status', 'ready')->where('expires_at', '<', now())->get() as $x) {
            @unlink(self::exportPath($x));
            DB::table('tenant_exports')->where('id', $x->id)->update(['status' => 'expired', 'updated_at' => now()]);
            $n++;
        }

        return $n;
    }

    // ------------------------------------------------------------------ purge

    /**
     * Permanently deletes everything the company owns. Children go first; a table blocked by a
     * foreign key is retried on the next pass. The company row is kept, anonymised, for the
     * invoices and payment orders the platform must retain.
     *
     * @return array{tables: int, rows: int, failed: string[]}
     */
    public static function purge(int $companyId, ?User $actor = null): array
    {
        $c = self::company($companyId);
        $map = self::map($companyId);
        $ids = self::userIds($companyId);
        $others = array_values(array_diff($ids, [$companyId]));
        foreach (self::RETAIN as $t) {
            unset($map[$t]);
        }
        unset($map['users']);
        // deepest children first
        uksort($map, fn ($a, $b) => [$map[$b]['depth'], $a] <=> [$map[$a]['depth'], $b]);

        $deleted = 0;
        $done = [];
        $pending = array_keys($map);
        for ($pass = 0; $pass < 6 && $pending; $pass++) {
            $next = [];
            foreach ($pending as $table) {
                try {
                    $deleted += DB::transaction(fn () => DB::delete("delete from {$table} where {$map[$table]['where']}"));
                    $done[] = $table;
                } catch (\Throwable $e) {
                    $next[] = $table;
                }
            }
            $pending = $next;
        }

        DB::transaction(function () use ($companyId, $others, $ids, $c) {
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $ids)->delete();
            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->whereIn('user_id', $ids)->delete();
            }
            if ($others) {
                DB::table('users')->whereIn('id', $others)->delete();
            }
            DB::table('users')->where('id', $companyId)->update([
                'email' => "deleted-{$companyId}@deleted.invalid", 'password' => '', 'status' => 'inactive',
                'tenant_state' => 'deleted', 'tenant_state_at' => now(), 'deletion_due_at' => null,
                'avatar' => null, 'referral_code' => null, 'feature_overrides' => null, 'google2fa_secret' => null, 'updated_at' => now(),
            ]);
        });
        foreach (DB::table('tenant_exports')->where('company_id', $companyId)->get() as $x) {
            @unlink(self::exportPath($x));
        }
        DB::table('tenant_exports')->where('company_id', $companyId)->delete();
        self::event($companyId, 'deleted', count($done) . " tables, {$deleted} rows deleted" . ($pending ? '; could not delete: ' . implode(', ', $pending) : ''), $actor);

        return ['tables' => count($done), 'rows' => $deleted, 'failed' => $pending];
    }

    /** Daily job: purge companies whose deletion date has passed, drop old export files. */
    public static function runDue(): array
    {
        $purged = [];
        foreach (DB::table('users')->where('type', 'company')->where('tenant_state', 'closing')->where('deletion_due_at', '<=', now())->pluck('id') as $id) {
            $purged[(int) $id] = self::purge((int) $id);
        }

        return ['purged' => $purged, 'exportsExpired' => self::pruneExports()];
    }

    // ------------------------------------------------------------------ usage & setup

    public static function activity(int $companyId): array
    {
        $ids = self::userIds($companyId);
        $hasLogin = Schema::hasColumn('users', 'last_login_at');

        return [
            'lastActivity' => $hasLogin ? DB::table('users')->whereIn('id', $ids)->max('last_login_at') : null,
            'activeUsers30d' => $hasLogin ? DB::table('users')->whereIn('id', $ids)->where('last_login_at', '>=', now()->subDays(30))->count() : null,
        ];
    }

    /** Getting-started steps for a new company, computed from its data. */
    public static function setupChecklist(int $companyId): array
    {
        $ids = self::userIds($companyId);
        $count = function (string $table, ?callable $extra = null) use ($ids): int {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'created_by')) {
                return 0;
            }
            $q = DB::table($table)->whereIn('created_by', $ids);
            if ($extra) {
                $extra($q);
            }

            return $q->count();
        };
        // new accounts get the template's default paths (logo/logo-*.png): only a real upload counts
        $logo = DB::table('settings')->where('user_id', $companyId)->whereIn('key', ['logoLight', 'logoDark'])
            ->whereNotNull('value')->whereNotIn('value', ['', 'logo/logo-light.png', 'logo/logo-dark.png'])->pluck('value')
            ->contains(fn ($path) => \Illuminate\Support\Facades\Storage::disk('public')->exists((string) $path));
        $entity = Schema::hasTable('legal_entities')
            ? DB::table('legal_entities')->where(fn ($q) => $q->where('company_id', $companyId)->orWhereIn('created_by', $ids))->whereNotNull('pan')->where('pan', '!=', '')->exists()
            : false;

        $steps = [
            ['key' => 'profile', 'label' => 'Add company details', 'help' => 'Legal name, address, PAN / TAN and registrations.', 'module' => 'legalEntities', 'done' => $entity],
            ['key' => 'brand', 'label' => 'Upload your logo', 'help' => 'Shown in the sidebar, login page and payslips.', 'to' => '/settings', 'done' => $logo],
            ['key' => 'branches', 'label' => 'Add a branch / location', 'help' => 'Offices or sites where people work.', 'module' => 'branches', 'done' => $count('branches') > 0],
            ['key' => 'departments', 'label' => 'Add departments', 'help' => 'Used for approvals, reports and access.', 'module' => 'departments', 'done' => $count('departments') > 0],
            ['key' => 'designations', 'label' => 'Add designations', 'help' => 'Job titles for employees and letters.', 'module' => 'designations', 'done' => $count('designations') > 0],
            ['key' => 'leave', 'label' => 'Set up leave types', 'help' => 'Casual, sick, earned leave and their rules.', 'module' => 'leaveTypes', 'done' => $count('leave_types') > 0],
            ['key' => 'holidays', 'label' => 'Add the holiday list', 'help' => 'National and local holidays for this year.', 'module' => 'holidays', 'done' => $count('holidays') > 0],
            ['key' => 'payroll', 'label' => 'Set up salary components', 'help' => 'Basic, HRA, allowances, PF / ESIC deductions.', 'module' => 'salaryComponents', 'done' => $count('salary_components') > 0],
            ['key' => 'employees', 'label' => 'Add employees', 'help' => 'Add them one by one or import a spreadsheet.', 'module' => 'employees', 'done' => $count('employees') > 0],
        ];
        $done = count(array_filter($steps, fn ($s) => $s['done']));

        return ['steps' => $steps, 'done' => $done, 'total' => count($steps), 'complete' => $done === count($steps)];
    }

    // ------------------------------------------------------------------ helpers

    private static function appName(): string
    {
        return (string) (config('app.name') ?: 'HRMS');
    }

    private static function notify(object $company, string $subject, string $body): void
    {
        try {
            if ($company->email && ! str_ends_with((string) $company->email, '.invalid')) {
                \Illuminate\Support\Facades\Mail::raw($body, fn ($m) => $m->to($company->email)->subject($subject));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

/** Minimal zip writer (stored, no compression), so exports do not need the zip PHP extension. */
final class StoredZip
{
    private $fh;
    private array $central = [];
    private int $offset = 0;

    public function __construct(string $path)
    {
        $this->fh = fopen($path, 'wb');
    }

    public function add(string $name, string $data): void
    {
        $crc = crc32($data);
        $len = strlen($data);
        [$time, $date] = self::dosTime();
        $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $len, $len, strlen($name), 0) . $name;
        fwrite($this->fh, $header . $data);
        $this->central[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $time, $date, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $this->offset) . $name;
        $this->offset += strlen($header) + $len;
    }

    public function close(): void
    {
        $cd = implode('', $this->central);
        fwrite($this->fh, $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, count($this->central), count($this->central), strlen($cd), $this->offset, 0));
        fclose($this->fh);
    }

    private static function dosTime(): array
    {
        $t = getdate();

        return [($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2), (($t['year'] - 1980) << 9) | ($t['mon'] << 4) | $t['mday']];
    }
}
