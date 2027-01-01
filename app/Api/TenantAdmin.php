<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Multi-tenant administration (requirements Section A) on top of Tenants (lifecycle):
 *  - provisioning: Indian starter masters for a new company (idempotent)
 *  - full backups per company (server-side, gzip JSON) and restore by the super admin
 *  - per-company API keys (Sanctum tokens named "api-key:…", read-only or read & write)
 *  - per-company API rate limit, data-retention policy and storage use (media + documents)
 */
class TenantAdmin
{
    // ------------------------------------------------------------------ platform settings

    public static function platformSetting(string $key, $default = null)
    {
        $v = DB::table('settings')->where('key', $key)
            ->whereIn('user_id', DB::table('users')->where('type', 'superadmin')->pluck('id'))->value('value');

        return $v === null || $v === '' ? $default : $v;
    }

    public static function companySetting(int $companyId, string $key, $default = null)
    {
        $v = DB::table('settings')->where('user_id', $companyId)->where('key', $key)->value('value');

        return $v === null || $v === '' ? $default : $v;
    }

    /** Requests per minute for one company (all its users and API keys together). */
    public static function rateLimit(): int
    {
        $v = (int) self::platformSetting('tenant_api_rate_per_minute', 0);

        return $v >= 60 ? min($v, 100000) : 1200;
    }

    // ------------------------------------------------------------------ provisioning

    /** Indian starter data. Only adds what is missing (matched by name), so it can run twice. */
    public static function provision(int $companyId, ?User $actor = null): array
    {
        $now = now();
        $year = (int) now('Asia/Kolkata')->format('Y');
        $added = [];
        $put = function (string $table, array $rows) use ($companyId, $now, &$added) {
            if (! Schema::hasTable($table)) {
                return;
            }
            $have = DB::table($table)->whereIn('created_by', Tenants::userIds($companyId))->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
            $n = 0;
            foreach ($rows as $row) {
                if (in_array(mb_strtolower($row['name']), $have, true)) {
                    continue;
                }
                $row += ['created_by' => $companyId, 'created_at' => $now, 'updated_at' => $now];
                if (Schema::hasColumn($table, 'company_id') && ! isset($row['company_id'])) {
                    $row['company_id'] = $companyId;
                }
                // empty values are left out so the column defaults apply (several columns are NOT NULL with a default)
                DB::table($table)->insert(array_filter(array_intersect_key($row, array_flip(Schema::getColumnListing($table))), fn ($v) => $v !== null));
                $n++;
            }
            $added[$table] = $n;
        };

        DB::transaction(function () use ($put, $year) {
            $put('departments', array_map(fn ($n) => ['name' => $n, 'status' => 'active'],
                ['Human Resources', 'Finance & Accounts', 'Sales & Marketing', 'Operations', 'Information Technology', 'Administration']));
            $put('designations', array_map(fn ($n) => ['name' => $n, 'status' => 'active'],
                ['Manager', 'Team Lead', 'Senior Executive', 'Executive', 'Associate', 'Intern']));
            $put('leave_types', [
                ['name' => 'Casual Leave', 'description' => 'Short personal leave.', 'max_days_per_year' => 12, 'is_paid' => true, 'color' => '#3b82f6', 'status' => 'active'],
                ['name' => 'Sick Leave', 'description' => 'Illness or medical appointments.', 'max_days_per_year' => 12, 'is_paid' => true, 'color' => '#ef4444', 'status' => 'active'],
                ['name' => 'Earned Leave', 'description' => 'Privilege leave earned with service; can be carried forward.', 'max_days_per_year' => 15, 'is_paid' => true, 'color' => '#10b981', 'status' => 'active'],
                ['name' => 'Maternity Leave', 'description' => 'Maternity Benefit Act: 26 weeks for the first two children.', 'max_days_per_year' => 182, 'is_paid' => true, 'color' => '#ec4899', 'status' => 'active'],
                ['name' => 'Loss of Pay', 'description' => 'Unpaid leave when no balance is left.', 'max_days_per_year' => 0, 'is_paid' => false, 'color' => '#6b7280', 'status' => 'active'],
            ]);
            $put('holidays', [
                ['name' => 'Republic Day', 'start_date' => "{$year}-01-26", 'end_date' => "{$year}-01-26", 'category' => 'National', 'is_recurring' => true, 'is_paid' => true, 'is_half_day' => false],
                ['name' => 'Independence Day', 'start_date' => "{$year}-08-15", 'end_date' => "{$year}-08-15", 'category' => 'National', 'is_recurring' => true, 'is_paid' => true, 'is_half_day' => false],
                ['name' => 'Gandhi Jayanti', 'start_date' => "{$year}-10-02", 'end_date' => "{$year}-10-02", 'category' => 'National', 'is_recurring' => true, 'is_paid' => true, 'is_half_day' => false],
            ]);
            // earnings only: Basic comes from each salary, PF / ESIC / PT / TDS from the statutory engine
            $put('salary_components', [
                ['name' => 'House Rent Allowance', 'code' => 'HRA', 'description' => 'HRA, 40% of basic (50% in metro cities: edit as needed).', 'type' => 'earning', 'calculation_type' => 'percentage', 'default_amount' => 0, 'percentage_of_basic' => 40, 'is_taxable' => true, 'is_mandatory' => false, 'status' => 'active', 'pf_applicable' => false, 'esi_applicable' => true, 'pt_applicable' => true, 'part_of_ctc' => true, 'prorate' => true, 'component_group' => 'regular', 'sequence' => 10],
                ['name' => 'Conveyance Allowance', 'code' => 'CONV', 'description' => 'Fixed monthly travel allowance.', 'type' => 'earning', 'calculation_type' => 'fixed', 'default_amount' => 1600, 'percentage_of_basic' => null, 'is_taxable' => true, 'is_mandatory' => false, 'status' => 'active', 'pf_applicable' => false, 'esi_applicable' => true, 'pt_applicable' => true, 'part_of_ctc' => true, 'prorate' => true, 'component_group' => 'regular', 'sequence' => 20],
                ['name' => 'Special Allowance', 'code' => 'SPECIAL', 'description' => 'Balancing allowance: set per employee so the total matches the CTC.', 'type' => 'earning', 'calculation_type' => 'fixed', 'default_amount' => 0, 'percentage_of_basic' => null, 'is_taxable' => true, 'is_mandatory' => false, 'status' => 'active', 'pf_applicable' => false, 'esi_applicable' => true, 'pt_applicable' => true, 'part_of_ctc' => true, 'prorate' => true, 'component_group' => 'regular', 'sequence' => 30],
            ]);
        });

        $total = array_sum($added);
        Tenants::event($companyId, 'provisioned', "Indian defaults: {$total} records added", $actor);

        return ['added' => $added, 'total' => $total];
    }

    // ------------------------------------------------------------------ backups

    private static function backupDir(int $companyId): string
    {
        $dir = storage_path("app/private/tenant-backups/{$companyId}");
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }

    public static function backupPath(object $backup): string
    {
        return storage_path('app/private/' . $backup->path);
    }

    /** Full snapshot of every row the company owns (passwords stay hashed; file uploads not included). */
    public static function backup(int $companyId, ?User $actor = null, string $kind = 'manual', ?string $note = null): object
    {
        $map = Tenants::map($companyId);
        $data = [];
        $rows = 0;
        foreach ($map as $table => $info) {
            $list = DB::select("select * from {$table} where {$info['where']}");
            if ($list) {
                $data[$table] = $list;
                $rows += count($list);
            }
        }
        $json = json_encode([
            'format' => 1, 'companyId' => $companyId, 'createdAt' => now()->toIso8601String(),
            'depth' => array_map(fn ($i) => $i['depth'], $map), 'tables' => $data,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $file = self::backupDir($companyId) . DIRECTORY_SEPARATOR . now()->format('Ymd-His') . "-{$kind}-" . bin2hex(random_bytes(3)) . '.json.gz';
        file_put_contents($file, gzencode($json, 6));

        $id = DB::table('tenant_backups')->insertGetId([
            'company_id' => $companyId, 'kind' => $kind, 'path' => "tenant-backups/{$companyId}/" . basename($file),
            'size' => filesize($file), 'tables' => count($data), 'rows' => $rows, 'created_by' => $actor?->id,
            'note' => $note, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($kind !== 'automatic') {
            Tenants::event($companyId, 'backed_up', ucfirst($kind) . ' backup: ' . count($data) . " tables, {$rows} rows", $actor);
        }

        return DB::table('tenant_backups')->find($id);
    }

    /**
     * Puts the company back exactly as it was in the backup: its current rows are replaced by the
     * snapshot (rows added since are removed). A pre-restore backup is taken first. Plan, billing
     * and lifecycle fields of the company account are not rolled back. Everyone is signed out.
     */
    public static function restore(int $backupId, ?User $actor = null): array
    {
        $b = DB::table('tenant_backups')->find($backupId);
        if (! $b || ! is_file(self::backupPath($b))) {
            throw ValidationException::withMessages(['_' => 'Backup file not found.']);
        }
        $companyId = (int) $b->company_id;
        $company = DB::table('users')->where('id', $companyId)->where('type', 'company')->first();
        if (! $company || Tenants::state($company) === 'deleted') {
            throw ValidationException::withMessages(['_' => 'The company no longer exists, so it cannot be restored.']);
        }
        $snap = json_decode(gzdecode((string) file_get_contents(self::backupPath($b))), true);
        if (! is_array($snap) || (int) ($snap['companyId'] ?? 0) !== $companyId) {
            throw ValidationException::withMessages(['_' => 'The backup file is damaged or belongs to another company.']);
        }

        $safety = self::backup($companyId, $actor, 'pre-restore', "Taken automatically before restoring backup #{$backupId}");
        $keep = ['plan_id', 'plan_expire_date', 'plan_is_active', 'requested_plan', 'is_trial', 'trial_day', 'trial_expire_date',
            'tenant_state', 'tenant_state_reason', 'tenant_state_at', 'deletion_due_at', 'feature_overrides', 'type', 'created_by', 'id'];
        $failed = [];
        $inserted = 0;

        DB::transaction(function () use ($companyId, $snap, $keep, &$failed, &$inserted) {
            // 1. remove the company's current data (same map and order as a purge, owner row kept)
            $map = Tenants::map($companyId);
            unset($map['users']);
            // tax records and the audit trail are never rolled back
            foreach (['invoices', 'plan_orders', 'audit_logs'] as $t) {
                unset($map[$t]);
            }
            uksort($map, fn ($a, $c) => [$map[$c]['depth'], $a] <=> [$map[$a]['depth'], $c]);
            $pending = array_keys($map);
            for ($pass = 0; $pass < 6 && $pending; $pass++) {
                $next = [];
                foreach ($pending as $table) {
                    try {
                        DB::transaction(fn () => DB::delete("delete from {$table} where {$map[$table]['where']}"));
                    } catch (\Throwable $e) {
                        $next[] = $table;
                    }
                }
                $pending = $next;
            }
            $others = array_values(array_diff(Tenants::userIds($companyId), [$companyId]));
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', array_merge([$companyId], $others))->delete();
            if ($others) {
                DB::table('users')->whereIn('id', $others)->delete();
            }

            // 2. put the snapshot back: users first, then parents before children (retry on FK order)
            $tables = $snap['tables'] ?? [];
            $depth = $snap['depth'] ?? [];
            foreach ($tables['users'] ?? [] as $u) {
                if ((int) $u['id'] === $companyId) {
                    DB::table('users')->where('id', $companyId)->update(array_diff_key($u, array_flip($keep)));
                } else {
                    DB::table('users')->insert($u);
                    $inserted++;
                }
            }
            unset($tables['users'], $tables['invoices'], $tables['plan_orders'], $tables['audit_logs']);
            $order = array_keys($tables);
            usort($order, fn ($a, $c) => [($depth[$a] ?? 0), $a] <=> [($depth[$c] ?? 0), $c]);
            $pending = $order;
            for ($pass = 0; $pass < 8 && $pending; $pass++) {
                $next = [];
                foreach ($pending as $table) {
                    if (! Schema::hasTable($table)) {
                        continue;
                    }
                    $cols = array_flip(Schema::getColumnListing($table));
                    try {
                        DB::transaction(function () use ($table, $tables, $cols) {
                            foreach (array_chunk($tables[$table], 200) as $chunk) {
                                DB::table($table)->insert(array_map(fn ($r) => array_intersect_key($r, $cols), $chunk));
                            }
                        });
                        $inserted += count($tables[$table]);
                    } catch (\Throwable $e) {
                        $next[] = $table;
                    }
                }
                $pending = $next;
            }
            $failed = $pending;
        });

        DB::table('tenant_backups')->where('id', $backupId)->update(['restored_at' => now(), 'updated_at' => now()]);
        Tenants::event($companyId, 'restored', "Backup #{$backupId} from " . substr((string) $b->created_at, 0, 16) . " restored ({$inserted} rows)"
            . ($failed ? '; not restored: ' . implode(', ', $failed) : '') . "; pre-restore backup #{$safety->id}", $actor);

        return ['rows' => $inserted, 'failed' => $failed, 'safetyBackupId' => (int) $safety->id];
    }

    public static function deleteBackup(int $id): void
    {
        $b = DB::table('tenant_backups')->find($id);
        if ($b) {
            @unlink(self::backupPath($b));
            DB::table('tenant_backups')->where('id', $id)->delete();
        }
    }

    /** Daily: automatic backups (when switched on) and removal of backups past the keep period. */
    public static function runBackups(): array
    {
        $keep = (int) self::platformSetting('tenant_backup_keep_days', 0);
        $made = 0;
        $removed = 0;
        if ($keep > 0) {
            $companies = DB::table('users')->where('type', 'company')
                ->where(fn ($q) => $q->whereNull('tenant_state')->orWhereIn('tenant_state', ['suspended', 'archived']))->pluck('id');
            foreach ($companies as $id) {
                $recent = DB::table('tenant_backups')->where('company_id', $id)->where('kind', 'automatic')->where('created_at', '>=', now()->subHours(20))->exists();
                if (! $recent) {
                    self::backup((int) $id, null, 'automatic');
                    $made++;
                }
            }
            foreach (DB::table('tenant_backups')->where('created_at', '<', now()->subDays($keep))->whereIn('kind', ['automatic', 'pre-restore'])->pluck('id') as $id) {
                self::deleteBackup((int) $id);
                $removed++;
            }
        }

        return ['made' => $made, 'removed' => $removed];
    }

    // ------------------------------------------------------------------ API keys

    public const KEY_PREFIX = 'api-key:';

    public static function apiKeys(int $companyId): array
    {
        return DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $companyId)
            ->where('name', 'like', self::KEY_PREFIX . '%')->orderByDesc('id')->get()
            ->map(fn ($t) => [
                'id' => (int) $t->id, 'name' => substr($t->name, strlen(self::KEY_PREFIX)),
                'access' => in_array('write', json_decode((string) $t->abilities, true) ?: [], true) ? 'Read & write' : 'Read only',
                'lastUsedAt' => $t->last_used_at, 'expiresAt' => $t->expires_at, 'createdAt' => $t->created_at,
            ])->all();
    }

    /** @return array{token: string, id: int} the plain key is shown once */
    public static function createApiKey(User $owner, string $name, bool $write, ?int $days): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => 'Give the key a name of up to 60 characters.']);
        }
        if (count(self::apiKeys((int) $owner->id)) >= 20) {
            throw ValidationException::withMessages(['name' => 'A company can have at most 20 API keys. Revoke an unused one first.']);
        }
        $expires = $days ? now()->addDays(max(1, min($days, 730))) : null;
        $token = $owner->createToken(self::KEY_PREFIX . $name, $write ? ['read', 'write'] : ['read'], $expires);
        Tenants::event((int) $owner->id, 'api_key_created', "{$name} (" . ($write ? 'read & write' : 'read only') . ')', $owner);

        return ['token' => $token->plainTextToken, 'id' => (int) $token->accessToken->id];
    }

    public static function revokeApiKey(int $companyId, int $id, ?User $actor): void
    {
        $row = DB::table('personal_access_tokens')->where('id', $id)->where('tokenable_type', User::class)
            ->where('tokenable_id', $companyId)->where('name', 'like', self::KEY_PREFIX . '%')->first();
        if (! $row) {
            throw ValidationException::withMessages(['_' => 'API key not found.']);
        }
        DB::table('personal_access_tokens')->where('id', $id)->delete();
        Tenants::event($companyId, 'api_key_revoked', substr($row->name, strlen(self::KEY_PREFIX)), $actor);
    }

    // ------------------------------------------------------------------ retention & storage

    /** Company retention choices (days; 0 = keep forever), with the platform default for audit logs. */
    public static function retention(int $companyId): array
    {
        return [
            'auditDays' => (int) self::companySetting($companyId, 'retention_audit_days', self::platformSetting('retention_audit_days_default', 0)),
            'punchDays' => (int) self::companySetting($companyId, 'retention_punch_days', 0),
        ];
    }

    /** Daily: delete audit logs and raw attendance punches older than each company's policy. */
    public static function applyRetention(): array
    {
        $out = ['audit' => 0, 'punches' => 0];
        foreach (DB::table('users')->where('type', 'company')->where(fn ($q) => $q->whereNull('tenant_state')->orWhere('tenant_state', '!=', 'deleted'))->pluck('id') as $id) {
            $r = self::retention((int) $id);
            if ($r['auditDays'] >= 30 && Schema::hasTable('audit_logs')) {
                $out['audit'] += DB::table('audit_logs')->where('company_id', $id)->where('created_at', '<', now()->subDays($r['auditDays']))->delete();
            }
            if ($r['punchDays'] >= 30 && Schema::hasTable('attendance_punches')) {
                $out['punches'] += DB::table('attendance_punches')->where('company_id', $id)->where('created_at', '<', now()->subDays($r['punchDays']))->delete();
            }
        }

        return $out;
    }

    /** Bytes stored by the company: media library + employee documents. */
    public static function storageBytes(int $companyId): float
    {
        $ids = Tenants::userIds($companyId);
        $bytes = (float) DB::table('media')->whereIn('created_by', $ids)->sum('size');
        if (Schema::hasTable('employee_documents') && Schema::hasColumn('employee_documents', 'file_size')) {
            $bytes += (float) DB::table('employee_documents')->where(fn ($q) => $q->where('company_id', $companyId)->orWhereIn('created_by', $ids))
                ->whereNull('deleted_at')->sum('file_size');
        }

        return $bytes;
    }

    /** Refuse an upload that would take the company past its plan's storage (GB; 0 = unlimited). */
    public static function assertStorage(?int $companyId, int $uploadBytes): void
    {
        if (! $companyId || ! isSaas()) {
            return;
        }
        $gb = (float) DB::table('users as c')->join('plans as p', 'p.id', '=', 'c.plan_id')->where('c.id', $companyId)->value('p.storage_limit');
        if ($gb <= 0) {
            return;
        }
        $limit = $gb * 1024 * 1024 * 1024;
        if (self::storageBytes($companyId) + $uploadBytes > $limit) {
            throw ValidationException::withMessages(['file' => "Your plan's storage ({$gb} GB) is full. Delete old files or upgrade the plan."]);
        }
    }
}
