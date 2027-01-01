<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Effective dates for policies and configuration (Phase 2, client sheet "All Modules › Effective Date").
 *
 * Every edit of a module in MODULES carries an "Effective from" date (form field `effectiveFrom`):
 *   - today or earlier → applied now; the values it replaces are kept in config_versions with the
 *     dates they were valid (valid_from … effective − 1 day);
 *   - a future date    → stored in config_changes (status scheduled) and applied on that date by
 *     `config:apply-scheduled` (nightly) or lazily on the company's next request; it can be cancelled.
 * asOf() returns a record as it was on a given date, so calculations for a past date (attendance
 * processing: policy + shift) use the rules of that date and never rewrite history.
 *
 * Employee changes already had effective dates before this (job changes, promotions, transfers →
 * employee_job_changes + employees:apply-job-changes; salary revisions; statutory rules; leave
 * policies' effective_from rows) and are left as they are.
 */
class EffectiveDating
{
    /**
     * Policy / configuration modules: every edit is effective-dated and versioned (Version 1, 2, 3 …).
     * Row 137 (effective dates) started with the first ten; row 138 (version control) added the rest.
     */
    public const MODULES = [
        'attendancePolicies', 'shifts', 'leavePolicies', 'leaveTypes', 'salaryComponents', 'salaryStructures',
        'travelPolicies', 'expenseCategories', 'employmentRules', 'statutoryRules',
        // row 138: more policies, templates and numbering / classification configuration
        'numberingSeries', 'employmentTypes', 'grades', 'jobLevels', 'jobFamilies', 'holidays', 'travelBudgets',
        'competencies', 'onboardingChecklists', 'checklistItems',
        'letterTemplates', 'documentTemplates', 'offerTemplates', 'contractTemplates',
    ];

    /** Columns never written back when a version is restored. */
    private const SYSTEM_COLUMNS = ['id', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'company_id'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('config_changes') && Schema::hasTable('config_versions');
    }

    /** ModuleRegistry overlay: wraps the update of every module in MODULES. */
    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        foreach (self::MODULES as $key) {
            if (! isset($defs[$key]) || isset($defs[$key]['update'])) {
                continue; // a module with its own update handler keeps it
            }
            $defs[$key]['effectiveDated'] = true;
            $defs[$key]['fields']['nextChange'] = F::expr(
                "(select to_char(min(c.effective_from), 'DD Mon YYYY') from config_changes c where c.module = '{$key}' and c.record_id = t.id and c.status = 'scheduled')"
            );
            // row 138: the record's current version number (1 until its first change)
            $table = $defs[$key]['table'];
            $defs[$key]['fields']['version'] = F::expr(
                "(select coalesce(max(v.version_no), 0) + 1 from config_versions v where v.record_table = '{$table}' and v.record_id = t.id)", 'int'
            );
            $defs[$key]['update'] = fn (int $id, array $input, ModuleEngine $e) => self::update($id, $input, $e);
        }

        return $defs;
    }

    // ------------------------------------------------------------------ edits

    /** The engine's update handler for an effective-dated module. */
    public static function update(int $id, array $input, ModuleEngine $e): void
    {
        $from = self::dateFrom($input);
        unset($input['effectiveFrom']);
        $today = now()->toDateString();
        if ($from !== null && $from > $today) {
            self::schedule($id, $input, $from, $e);

            return;
        }
        self::applyNow($e, $id, $input, $from ?? $today);
    }

    private static function dateFrom(array $input): ?string
    {
        $raw = trim((string) ($input['effectiveFrom'] ?? ''));
        if ($raw === '') {
            return null;
        }
        $ts = strtotime($raw);
        if ($ts === false || ! preg_match('/^\d{4}-\d{2}-\d{2}/', $raw)) {
            throw ValidationException::withMessages(['effectiveFrom' => 'Enter the date this change takes effect (YYYY-MM-DD).']);
        }
        $date = date('Y-m-d', $ts);
        if ($date > now()->addYears(5)->toDateString()) {
            throw ValidationException::withMessages(['effectiveFrom' => 'The effective date can be at most 5 years ahead.']);
        }

        return $date;
    }

    /** Store a future-dated edit; the record itself does not change yet. */
    private static function schedule(int $id, array $input, string $from, ModuleEngine $e): void
    {
        $before = (array) DB::table($e->table())->find($id);
        $row = $e->toDbRow($input, false, $id); // validates the values now, not on the day
        $summary = self::summary($e, $before, $row);
        if ($summary === '') {
            throw ValidationException::withMessages(['effectiveFrom' => 'Nothing to schedule: these values are the same as the current ones.']);
        }
        $same = DB::table('config_changes')->where('module', $e->key)->where('record_id', $id)
            ->where('status', 'scheduled')->where('effective_from', $from)->first();
        if ($same) { // a second edit for the same day replaces the first
            $merged = array_merge(json_decode((string) $same->input, true) ?: [], $input);
            DB::table('config_changes')->where('id', $same->id)->update([
                'input' => json_encode($merged), 'summary' => Str::limit(self::summary($e, $before, $e->toDbRow($merged, false, $id)), 495),
                'created_by' => $e->ctx->user->id, 'updated_at' => now(),
            ]);
        } else {
            DB::table('config_changes')->insert([
                'company_id' => $e->ctx->companyId, 'module' => $e->key, 'record_id' => $id, 'effective_from' => $from,
                'input' => json_encode($input), 'summary' => Str::limit($summary, 495), 'status' => 'scheduled',
                'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        AuditLog::record('change_scheduled', $e->key, $id, "Scheduled a change of {$e->def['title']} #{$id} from " . date('d M Y', strtotime($from)) . ": {$summary}",
            [], $e->ctx->user, $e->ctx->companyId);
    }

    /**
     * Apply an edit as of $effective: keep the values it replaces as a version (… $effective − 1),
     * then write the record. Same-day re-edits overwrite without a version (those values never
     * applied for a full day). Back-dating before the last recorded change is refused.
     */
    public static function applyNow(ModuleEngine $e, int $id, array $input, string $effective, ?int $changeId = null): void
    {
        if (! DB::table($e->table())->where('id', $id)->exists()) {
            throw new HttpException(404, "{$e->def['title']} record #{$id} not found.");
        }
        self::write($e, $id, $e->toDbRow($input, false, $id), $effective, $changeId, $input);
    }

    /**
     * Write DB columns as of $effective. Every real change creates a new version (row 138): the
     * values it replaces are kept as version N with the dates they were in force. A change made the
     * same day its predecessor took effect keeps that predecessor as a version too, marked as never
     * in force for a full day (valid_from > valid_to), so the modification history is complete while
     * asOf() still only returns values that actually applied on a date.
     */
    private static function write(ModuleEngine $e, int $id, array $row, string $effective, ?int $changeId, array $input, ?string $summaryPrefix = null): void
    {
        $table = $e->table();
        $before = (array) DB::table($table)->find($id);
        $summary = self::summary($e, $before, $row);
        if ($summary !== '') {
            $versions = DB::table('config_versions')->where('record_table', $table)->where('record_id', $id);
            $last = (clone $versions)->max('valid_to');
            $validTo = date('Y-m-d', strtotime($effective . ' -1 day'));
            if ($last !== null && $validTo < substr((string) $last, 0, 10)) {
                throw ValidationException::withMessages(['effectiveFrom' => 'The effective date cannot be before the last change, which took effect on '
                    . date('d M Y', strtotime(substr((string) $last, 0, 10) . ' +1 day')) . '.']);
            }
            DB::table('config_versions')->insert([
                'company_id' => $e->ctx->companyId, 'module' => $e->key, 'record_table' => $table, 'record_id' => $id,
                'version_no' => (int) (clone $versions)->max('version_no') + 1,
                'data' => json_encode($before),
                'valid_from' => $last !== null ? date('Y-m-d', strtotime(substr((string) $last, 0, 10) . ' +1 day')) : null,
                'valid_to' => $validTo, 'summary' => Str::limit(($summaryPrefix ? $summaryPrefix . ' ' : '') . $summary, 495),
                'config_change_id' => $changeId, 'changed_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        if ($row) {
            if (SchemaCache::hasColumn($table, 'updated_at')) {
                $row['updated_at'] = now();
            }
            if (SchemaCache::hasColumn($table, 'updated_by')) {
                $row['updated_by'] = $e->ctx->user->id;
            }
            DB::table($table)->where('id', $id)->update($row);
        }
        if (isset($e->def['afterSave'])) {
            ($e->def['afterSave'])($id, $input, false, $e);
        }
    }

    /** "Grace period: 10 → 15; Status: Active → Inactive" for the columns a write changes. */
    private static function summary(ModuleEngine $e, array $before, array $row): string
    {
        $labels = [];
        foreach ($e->def['fields'] as $key => $spec) {
            $col = $spec['col'] ?? $spec['fk'] ?? null;
            if ($col && ! str_contains($col, '.')) {
                $labels[$col] ??= Str::headline($key);
            }
        }
        $status = $e->def['status']['col'] ?? null;
        if ($status) {
            $labels[$status] ??= 'Status';
        }
        $parts = [];
        foreach ($row as $col => $new) {
            if (in_array($col, ['updated_at', 'updated_by', 'created_at', 'created_by'], true) || ! array_key_exists($col, $before)) {
                continue;
            }
            $old = $before[$col];
            if (self::norm($old) === self::norm($new)) {
                continue;
            }
            $parts[] = ($labels[$col] ?? Str::headline($col)) . ': ' . self::show($old) . ' → ' . self::show($new);
        }

        return implode('; ', $parts);
    }

    private static function norm(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if ($v === null) {
            return '';
        }
        $s = trim((string) $v);
        if (in_array($s, ['t', 'true'], true)) {
            return '1';
        }
        if (in_array($s, ['f', 'false'], true)) {
            return '0';
        }

        return is_numeric($s) ? (string) ($s + 0) : $s;
    }

    private static function show(mixed $v): string
    {
        $n = self::norm($v);

        return $n === '' ? '—' : Str::limit($n, 40);
    }

    // ------------------------------------------------------------------ history

    /** A record as it was on $date (a past version, else the current row). */
    public static function asOf(string $table, int $id, ?string $date): ?object
    {
        if ($date && self::ready() && $date < now()->toDateString()) {
            $v = DB::table('config_versions')->where('record_table', $table)->where('record_id', $id)
                ->where('valid_to', '>=', $date)
                ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $date))
                ->orderBy('valid_to')->first();
            if ($v) {
                $data = json_decode((string) $v->data, true);
                if (is_array($data)) {
                    return (object) $data;
                }
            }
        }

        return DB::table($table)->find($id);
    }

    /** Scheduled changes and past versions of one record (newest first). */
    public static function timeline(ModuleEngine $e, int $id): array
    {
        $name = fn ($uid) => $uid ? DB::table('users')->where('id', $uid)->value('name') : null;
        $changes = DB::table('config_changes')->where('module', $e->key)->where('record_id', $id)
            ->orderByRaw("case status when 'scheduled' then 0 else 1 end")->orderByDesc('effective_from')->orderByDesc('id')->limit(50)->get()
            ->map(fn ($c) => [
                'id' => (int) $c->id, 'effectiveFrom' => substr((string) $c->effective_from, 0, 10), 'status' => $c->status,
                'summary' => $c->summary, 'error' => $c->error, 'by' => $name($c->created_by),
                'createdAt' => substr((string) $c->created_at, 0, 16), 'appliedAt' => $c->applied_at ? substr((string) $c->applied_at, 0, 16) : null,
            ])->values()->all();
        $rows = DB::table('config_versions')->where('record_table', $e->table())->where('record_id', $id)
            ->orderByDesc('version_no')->orderByDesc('id')->limit(100)->get();
        $record = (array) DB::table($e->table())->find($id);
        $created = isset($record['created_at']) ? substr((string) $record['created_at'], 0, 10) : null;
        $versions = $rows->map(function ($v) use ($e, $name, $created) {
            // version 1 runs from the record's creation
            $from = $v->valid_from ? substr((string) $v->valid_from, 0, 10) : $created;
            $to = substr((string) $v->valid_to, 0, 10);

            return [
                'id' => (int) $v->id, 'version' => (int) $v->version_no,
                'validFrom' => $from, 'validTo' => $to,
                // replaced on the same day it took effect: never in force for a full day
                'sameDay' => $from !== null && $from > $to,
                'replacedBy' => $v->summary, 'by' => $name($v->changed_by), 'replacedAt' => substr((string) $v->created_at, 0, 16),
                'values' => self::values($e, json_decode((string) $v->data, true) ?: []),
            ];
        })->values()->all();
        $lastTo = $rows->max('valid_to');
        $current = [
            'version' => (int) $rows->max('version_no') + 1,
            'since' => $lastTo ? date('Y-m-d', strtotime(substr((string) $lastTo, 0, 10) . ' +1 day'))
                : (isset($record['created_at']) ? substr((string) $record['created_at'], 0, 10) : null),
            'createdBy' => $name($record['created_by'] ?? null),
            'values' => self::values($e, $record),
        ];

        return ['scheduled' => array_values(array_filter($changes, fn ($c) => $c['status'] === 'scheduled')),
            'changes' => array_values(array_filter($changes, fn ($c) => $c['status'] !== 'scheduled')),
            'current' => $current, 'versions' => $versions];
    }

    /** A stored row as label → readable value, in form order (refs and people by name, booleans as labels). */
    public static function values(ModuleEngine $e, array $raw): array
    {
        $out = [];
        foreach ($e->def['fields'] as $key => $spec) {
            $col = $spec['col'] ?? $spec['fk'] ?? null;
            if (! $col || str_contains($col, '.') || ! array_key_exists($col, $raw) || in_array($spec['kind'], ['expr', 'none'], true)) {
                continue;
            }
            $v = $raw[$col];
            $out[] = ['key' => $key, 'label' => Str::headline($key), 'value' => match ($spec['kind']) {
                'bool' => $e->boolRead($spec, $v) ? $spec['labels'][0] : $spec['labels'][1],
                'ref' => $v === null ? null : (string) DB::selectOne("select ({$spec['label']})::text as l from {$spec['table']} r where r.id = ?", [$v])?->l,
                'user' => $v === null ? null : (string) DB::table('users')->where('id', $v)->value('name'),
                // numbers as people type them: 4.00 → 4, 10.50 → 10.5
                default => $v === null ? null : (is_bool($v) ? ($v ? 'Yes' : 'No') : (is_numeric($v) && ! preg_match('/^0\d/', (string) $v) ? (string) ($v + 0) : (string) $v)),
            }];
        }
        $status = $e->def['status']['col'] ?? null;
        if ($status && ! str_contains($status, '.') && array_key_exists($status, $raw)) {
            $out[] = ['key' => 'status', 'label' => 'Status', 'value' => F::humanize($raw[$status] === null ? null : (string) $raw[$status])];
        }

        return $out;
    }

    /**
     * Restore an earlier version: its values become the NEXT version (nothing is deleted, the
     * history keeps every version), effective today. Audited.
     */
    public static function restore(ModuleEngine $e, int $id, int $versionId): void
    {
        $v = DB::table('config_versions')->where('id', $versionId)->where('record_table', $e->table())->where('record_id', $id)->first();
        if (! $v) {
            throw new HttpException(404, 'Version not found.');
        }
        $data = json_decode((string) $v->data, true) ?: [];
        $writable = [];
        foreach ($e->def['fields'] as $spec) {
            $col = in_array($spec['kind'], ['col', 'bool', 'ref', 'user'], true) ? ($spec['col'] ?? $spec['fk'] ?? null) : null;
            if ($col && ! str_contains($col, '.')) {
                $writable[$col] = true;
            }
        }
        if ($s = $e->def['status']['col'] ?? null) {
            $writable[$s] = true;
        }
        $row = [];
        foreach ($data as $col => $val) {
            if (isset($writable[$col]) && ! in_array($col, self::SYSTEM_COLUMNS, true) && SchemaCache::hasColumn($e->table(), $col)) {
                $row[$col] = $val;
            }
        }
        $before = (array) DB::table($e->table())->find($id);
        if (self::summary($e, $before, $row) === '') {
            throw ValidationException::withMessages(['_' => "The current values are already the same as version {$v->version_no}."]);
        }
        self::write($e, $id, $row, now()->toDateString(), null, [], "Restored version {$v->version_no}:");
        AuditLog::record('version_restored', $e->key, $id, "Restored {$e->def['title']} #{$id} to the values of version {$v->version_no}",
            [], $e->ctx->user, $e->ctx->companyId);
    }

    /** Cancel a scheduled change (only before it is applied). */
    public static function cancel(int $changeId, ApiContext $ctx): void
    {
        $c = DB::table('config_changes')->where('id', $changeId)->first();
        if (! $c || ($ctx->companyId !== null && (int) $c->company_id !== (int) $ctx->companyId)) {
            throw new HttpException(404, 'Scheduled change not found.');
        }
        ModuleEngine::make($ctx, $c->module)->authorize('update');
        if ($c->status !== 'scheduled') {
            throw ValidationException::withMessages(['_' => "This change is already {$c->status}."]);
        }
        DB::table('config_changes')->where('id', $changeId)->update(['status' => 'cancelled', 'cancelled_by' => $ctx->user->id, 'updated_at' => now()]);
        AuditLog::record('change_cancelled', $c->module, $c->record_id, 'Cancelled the change scheduled for ' . date('d M Y', strtotime((string) $c->effective_from)) . ": {$c->summary}",
            [], $ctx->user, $ctx->companyId);
    }

    // ------------------------------------------------------------------ applying due changes

    /** Apply every scheduled change whose date has come (one company, or all). Returns [applied, failed]. */
    public static function applyDue(?int $companyId = null): array
    {
        if (! self::ready()) {
            return [0, 0];
        }
        $due = DB::table('config_changes')->where('status', 'scheduled')->where('effective_from', '<=', now()->toDateString())
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->orderBy('effective_from')->orderBy('id')->get();
        $applied = $failed = 0;
        foreach ($due as $c) {
            try {
                DB::transaction(function () use ($c) {
                    $actor = User::find($c->created_by) ?? User::find($c->company_id);
                    if (! $actor) {
                        throw new \RuntimeException('The user who scheduled this change no longer exists.');
                    }
                    $engine = ModuleEngine::make(new ApiContext($actor), $c->module);
                    self::applyNow($engine, (int) $c->record_id, json_decode((string) $c->input, true) ?: [], substr((string) $c->effective_from, 0, 10), (int) $c->id);
                    DB::table('config_changes')->where('id', $c->id)->update(['status' => 'applied', 'applied_at' => now(), 'error' => null, 'updated_at' => now()]);
                });
                $applied++;
            } catch (\Throwable $ex) {
                $msg = $ex instanceof ValidationException ? implode(' ', array_merge(...array_values($ex->errors()))) : $ex->getMessage();
                DB::table('config_changes')->where('id', $c->id)->update(['status' => 'failed', 'error' => Str::limit($msg, 1000), 'updated_at' => now()]);
                $failed++;
            }
        }

        return [$applied, $failed];
    }

    /** Lazy safety net when the scheduler isn't running: at most every 10 minutes per company. */
    public static function applyDueThrottled(?int $companyId): void
    {
        if ($companyId === null || ! self::ready()) {
            return;
        }
        if (Cache::add("config_due_{$companyId}", 1, 600)) {
            self::applyDue($companyId);
        }
    }
}
