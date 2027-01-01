<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;

/**
 * Field-level change history of every business record (who changed what, from what to what,
 * when, from where and through which screen).
 *
 * Capture happens in the database: an AFTER INSERT/UPDATE/DELETE trigger on each business table
 * writes the changed columns to `record_changes`. That covers every path that writes data —
 * forms, approvals, payroll processing, imports, scheduled jobs — and nothing can bypass it.
 * Each request tags its database session with the actor (TrackChangesContext middleware); jobs
 * and commands are tagged "System". Writes rolled back with their transaction leave no trace.
 */
class ChangeHistory
{
    /** Tables without history: framework plumbing, logs themselves, raw machine punches. */
    public const SKIP = [
        'migrations', 'record_changes', 'audit_logs', 'personal_access_tokens', 'sessions', 'cache', 'cache_locks',
        'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'password_resets', 'retention_runs',
        'tenant_events', 'attendance_punches', 'notifications', 'migration_records', 'migration_batches',
    ];

    public static function enabled(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }

    /** Creates the trigger function and attaches it to every business table that lacks it. */
    public static function sync(): int
    {
        if (! self::enabled() || ! SchemaCache::hasTable('record_changes')) {
            return 0;
        }
        DB::unprepared(<<<'SQL'
create or replace function hrms_track_changes() returns trigger language plpgsql as $$
declare
  o jsonb; n jsonb; diff jsonb := '{}'::jsonb; k text; rid text; cid bigint; raw text;
  secret text[] := array['password','remember_token','google2fa_secret','api_token','token','aadhaar_number','account_number','tax_payer_id','passport_number','value_encrypted'];
begin
  if current_setting('hrms.track_off', true) = '1' then return null; end if;
  if TG_OP = 'INSERT' then n := to_jsonb(NEW); o := '{}'::jsonb;
  elsif TG_OP = 'UPDATE' then n := to_jsonb(NEW); o := to_jsonb(OLD);
  else n := '{}'::jsonb; o := to_jsonb(OLD); end if;
  for k in select jsonb_object_keys(o || n) loop
    continue when k in ('updated_at', 'created_at');
    if (o -> k) is distinct from (n -> k) then
      continue when TG_OP = 'INSERT' and coalesce(n -> k, 'null'::jsonb) = 'null'::jsonb;
      continue when TG_OP = 'DELETE' and coalesce(o -> k, 'null'::jsonb) = 'null'::jsonb;
      if k = any(secret) then
        diff := diff || jsonb_build_object(k, jsonb_build_array(
          case when coalesce(o -> k, 'null'::jsonb) <> 'null'::jsonb then '***' end,
          case when coalesce(n -> k, 'null'::jsonb) <> 'null'::jsonb then '***' end));
      else
        diff := diff || jsonb_build_object(k, jsonb_build_array(o -> k, n -> k));
      end if;
    end if;
  end loop;
  if TG_OP = 'UPDATE' and diff = '{}'::jsonb then return null; end if;
  rid := coalesce(n ->> 'id', o ->> 'id');
  raw := nullif(current_setting('hrms.company_id', true), '');
  if raw is null then raw := coalesce(n ->> 'company_id', o ->> 'company_id'); end if;
  cid := case when raw ~ '^\d+$' then raw::bigint end;
  insert into record_changes (company_id, table_name, row_id, op, changes, actor_id, actor_name, ip, source, created_at)
  values (cid, TG_TABLE_NAME, rid, left(TG_OP, 1), diff,
    case when current_setting('hrms.user_id', true) ~ '^\d+$' then current_setting('hrms.user_id', true)::bigint end,
    coalesce(nullif(current_setting('hrms.user_name', true), ''), 'System'),
    nullif(current_setting('hrms.ip', true), ''), nullif(current_setting('hrms.source', true), ''), now());
  return null;
end $$;
SQL);
        $tables = collect(DB::select("select table_name from information_schema.tables where table_schema = current_schema() and table_type = 'BASE TABLE'"))->pluck('table_name');
        $have = collect(DB::select("select event_object_table as t from information_schema.triggers where trigger_name = 'hrms_track_changes' and event_object_schema = current_schema()"))->pluck('t')->unique();
        $added = 0;
        foreach ($tables as $t) {
            if (in_array($t, self::SKIP, true)) {
                if ($have->contains($t)) {
                    DB::unprepared("drop trigger if exists hrms_track_changes on \"{$t}\"");
                }
                continue;
            }
            if ($have->contains($t)) {
                continue;
            }
            DB::unprepared("create trigger hrms_track_changes after insert or update or delete on \"{$t}\" for each row execute function hrms_track_changes()");
            $added++;
        }

        return $added;
    }

    /** Tags the database session with who is acting (called per request and per command). */
    public static function tag(?int $userId, ?string $name, ?int $companyId, ?string $ip, ?string $source): void
    {
        if (! self::enabled()) {
            return;
        }
        try {
            DB::select("select set_config('hrms.user_id', ?, false), set_config('hrms.user_name', ?, false), set_config('hrms.company_id', ?, false), set_config('hrms.ip', ?, false), set_config('hrms.source', ?, false)", [
                (string) ($userId ?? ''), mb_substr((string) ($name ?? ''), 0, 150), (string) ($companyId ?? ''), mb_substr((string) ($ip ?? ''), 0, 64), mb_substr((string) ($source ?? ''), 0, 200),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Runs $work without recording history, then removes earlier history of the given rows —
     * used when personal data is erased (retention, company deletion), so the old values do not
     * survive in the change log.
     */
    public static function erase(callable $work, ?string $table = null, array $rowIds = [], ?int $companyId = null)
    {
        if (! self::enabled() || ! SchemaCache::hasTable('record_changes')) {
            return $work();
        }
        DB::select("select set_config('hrms.track_off', '1', false)");
        try {
            $result = $work();
        } finally {
            DB::select("select set_config('hrms.track_off', '', false)");
        }
        if ($table && $rowIds) {
            foreach (array_chunk(array_map('strval', $rowIds), 1000) as $chunk) {
                DB::table('record_changes')->where('table_name', $table)->whereIn('row_id', $chunk)->delete();
            }
        }
        if ($companyId) {
            DB::table('record_changes')->where('company_id', $companyId)->delete();
        }

        return $result;
    }

    // ------------------------------------------------------------------ reading

    /** column => [label, fieldSpec|null] for a module's base table. */
    private static function labels(ModuleEngine $e): array
    {
        $formLabels = [];
        foreach (($e->def['form'] ?? []) as $f) {
            $formLabels[$f['key']] = $f['label'] ?? null;
        }
        $human = fn (string $s) => ucfirst(strtolower(trim(preg_replace('/(?<!^)[A-Z]/', ' $0', str_replace('_', ' ', $s)))));
        $map = [];
        foreach ($e->def['fields'] as $key => $spec) {
            $col = $spec['col'] ?? $spec['fk'] ?? null;
            // computed fields that simply show a column (e.g. Days = t.total_days)
            if (! $col && ($spec['kind'] ?? null) === 'expr' && preg_match('/^t\.(\w+)$/', trim((string) ($spec['sql'] ?? '')), $m)) {
                $col = $m[1];
            }
            if ($col && ! str_contains($col, '.') && ! isset($map[$col])) {
                $map[$col] = [$formLabels[$key] ?? $human($key), $spec, $key];
            }
        }
        if (isset($e->def['status']['col']) && ! str_contains($e->def['status']['col'], '.')) {
            $map[$e->def['status']['col']] ??= ['Status', null, 'status'];
        }

        return $map;
    }

    /** Readable value: names for people and linked records, dates without time, Yes/No. */
    private static function show($v, ?array $spec): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_array($v)) {
            return json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        $kind = $spec['kind'] ?? null;
        if ($kind === 'user' && ctype_digit((string) $v)) {
            return (string) (DB::table('users')->where('id', (int) $v)->value('name') ?? "#{$v}");
        }
        if ($kind === 'ref' && ctype_digit((string) $v)) {
            try {
                return (string) (DB::table("{$spec['table']} as r")->where('r.id', (int) $v)->selectRaw("({$spec['label']})::text as l")->value('l') ?? "#{$v}");
            } catch (\Throwable) {
                return "#{$v}";
            }
        }
        $s = (string) $v;
        if (preg_match('/^\d{4}-\d{2}-\d{2}T00:00:00/', $s) || preg_match('/^\d{4}-\d{2}-\d{2} 00:00:00$/', $s)) {
            return substr($s, 0, 10);
        }

        return mb_strlen($s) > 300 ? mb_substr($s, 0, 300) . '…' : $s;
    }

    /**
     * Timeline of one record: field changes from the database plus the actions logged by the app
     * (approvals, rejections …). Fields the caller may not see are left out.
     */
    public static function forRecord(ModuleEngine $e, int $id): array
    {
        $e->find($id); // read permission + company / access scope
        $meta = $e->meta();
        $hidden = array_flip($meta['hidden'] ?? []);
        $labels = self::labels($e);
        $out = [];
        if (self::enabled() && SchemaCache::hasTable('record_changes')) {
            $rows = DB::table('record_changes')->where('table_name', $e->table())->where('row_id', (string) $id)->orderByDesc('id')->limit(300)->get();
            foreach ($rows as $r) {
                $fields = [];
                foreach ((array) json_decode((string) $r->changes, true) as $col => [$old, $new]) {
                    [$label, $spec, $key] = $labels[$col] ?? [null, null, null];
                    if ($label === null || isset($hidden[$key])) {
                        continue;   // internal column, or a field this person may not see
                    }
                    $fields[] = ['field' => $label, 'from' => self::show($old, $spec), 'to' => self::show($new, $spec)];
                }
                if (! $fields && $r->op === 'U') {
                    continue;
                }
                $out[] = ['at' => $r->created_at, 'type' => ['I' => 'created', 'U' => 'changed', 'D' => 'deleted'][$r->op] ?? $r->op,
                    'by' => $r->actor_name, 'ip' => $r->ip, 'via' => self::via($r->source), 'fields' => $r->op === 'I' ? array_slice($fields, 0, 12) : $fields];
            }
        }
        foreach (DB::table('audit_logs')->where('module', $e->key)->where('record_id', (string) $id)->where('company_id', $e->ctx->companyId)
            ->whereNotIn('event', ['created', 'updated', 'deleted'])->orderByDesc('id')->limit(100)->get() as $a) {
            $out[] = ['at' => $a->created_at, 'type' => 'action', 'by' => $a->user_name ?: 'System', 'ip' => $a->ip, 'via' => null, 'note' => $a->description, 'fields' => []];
        }
        usort($out, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return $out;
    }

    /** "PUT modules/leave/12" → "Leave (edit)", "artisan payroll:process" → "Scheduled job". */
    private static function via(?string $source): ?string
    {
        if (! $source) {
            return null;
        }
        if (str_starts_with($source, 'artisan')) {
            return 'Scheduled job / command (' . trim(substr($source, 7)) . ')';
        }
        if (preg_match('#^(\w+) api/v1/modules/([A-Za-z]+)(?:/\d+)?(?:/actions/([A-Za-z]+))?#', $source, $m)) {
            $title = ModuleRegistry::get($m[2])['title'] ?? $m[2];

            return $title . ' — ' . (! empty($m[3]) ? 'action "' . $m[3] . '"' : ['POST' => 'create', 'PUT' => 'edit', 'PATCH' => 'edit', 'DELETE' => 'delete'][$m[1]] ?? strtolower($m[1]));
        }
        if (preg_match('#^(\w+) api/v1/(.+)$#', $source, $m)) {
            return $m[2];
        }

        return $source;
    }

    /** Company-wide feed of data changes (Audit logs → Data changes). */
    public static function feed(ApiContext $ctx, array $q): array
    {
        $page = max(1, (int) ($q['page'] ?? 1));
        $size = min(100, max(10, (int) ($q['pageSize'] ?? 25)));
        $base = DB::table('record_changes')->where('company_id', $ctx->companyId);
        if (! empty($q['table'])) {
            $base->where('table_name', (string) $q['table']);
        }
        if (! empty($q['userId']) && ctype_digit((string) $q['userId'])) {
            $base->where('actor_id', (int) $q['userId']);
        }
        if (! empty($q['op']) && in_array($q['op'], ['I', 'U', 'D'], true)) {
            $base->where('op', $q['op']);
        }
        foreach (['dateFrom' => '>=', 'dateTo' => '<='] as $p => $op) {
            if (! empty($q[$p]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $q[$p])) {
                $base->whereDate('created_at', $op, $q[$p]);
            }
        }
        if (! empty($q['search'])) {
            $needle = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_strtolower(trim((string) $q['search']))) . '%';
            $base->where(fn ($w) => $w->whereRaw('lower(actor_name) like ?', [$needle])->orWhereRaw('lower(changes::text) like ?', [$needle]));
        }
        $total = (clone $base)->count();
        $rows = (clone $base)->orderByDesc('id')->forPage($page, $size)->get();
        $tableTitles = [];
        foreach (ModuleRegistry::keys() as $k) {
            $t = ModuleRegistry::get($k)['table'] ?? null;
            if ($t && ! isset($tableTitles[$t])) {
                $tableTitles[$t] = ModuleRegistry::get($k)['title'];
            }
        }
        $items = $rows->map(function ($r) use ($tableTitles) {
            $changes = [];
            foreach ((array) json_decode((string) $r->changes, true) as $col => [$old, $new]) {
                $changes[] = ['field' => ucfirst(str_replace('_', ' ', $col)), 'from' => self::show($old, null), 'to' => self::show($new, null)];
            }

            return ['id' => (int) $r->id, 'at' => $r->created_at, 'record' => ($tableTitles[$r->table_name] ?? ucfirst(str_replace('_', ' ', $r->table_name))) . ' #' . $r->row_id,
                'table' => $r->table_name, 'type' => ['I' => 'Created', 'U' => 'Changed', 'D' => 'Deleted'][$r->op] ?? $r->op,
                'by' => $r->actor_name, 'ip' => $r->ip, 'via' => self::via($r->source), 'changes' => array_slice($changes, 0, 40)];
        })->all();
        $tables = DB::table('record_changes')->where('company_id', $ctx->companyId)->distinct()->orderBy('table_name')->pluck('table_name')
            ->map(fn ($t) => ['value' => $t, 'label' => $tableTitles[$t] ?? ucfirst(str_replace('_', ' ', $t))])->values()->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pageSize' => $size, 'tables' => $tables];
    }
}
