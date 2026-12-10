<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Bulk data migration (requirements Section J): CSV → validate (a full dry run of the real create
 * rules inside a transaction that is rolled back) → fix & re-upload → commit (all-or-nothing, or
 * valid rows only) → reconcile → sign off, or roll back the whole batch.
 *
 * Every dataset is an existing module, so the rules are exactly the ones of the normal forms:
 * required fields, custom fields, uniqueness, plan limits, access scope and field security.
 */
class DataMigration
{
    /** dataset => [module key, label, help], in the order a migration is usually done */
    public const DATASETS = [
        'branches' => ['branches', 'Branches / locations', 'Offices and sites.'],
        'departments' => ['departments', 'Departments', 'Load before employees.'],
        'designations' => ['designations', 'Designations', 'Job titles. Load before employees.'],
        'employees' => ['employees', 'Employees', 'Employee master with statutory IDs (PAN, UAN, ESIC) and bank details.'],
        'employeeSalaries' => ['employeeSalaries', 'Salaries', 'Basic salary and salary components per employee.'],
        'leaveTypes' => ['leaveTypes', 'Leave types', 'Casual, sick, earned leave… Load before opening balances.'],
        'leaveBalances' => ['leaveBalances', 'Leave opening balances', 'Allocated / used / remaining days per employee and leave type.'],
        'holidays' => ['holidays', 'Holiday list', 'Holidays for the year.'],
        'attendance' => ['attendance', 'Attendance history', 'Past attendance: employee, date, check-in, check-out.'],
    ];

    /** Fields never taken from a file. */
    private const SKIP_FIELDS = ['account', 'password'];

    public const MAX_ROWS = 5000;

    public function __construct(private ApiContext $ctx)
    {
        if (! $ctx->companyId || $ctx->isSuperAdmin() || $ctx->isEmployee()) {
            throw new HttpException(403, 'Data migration is for company admins and HR.');
        }
        SupportAccess::deny($ctx, 'import data');
    }

    public static function canManage(ApiContext $ctx): bool
    {
        if (! $ctx->companyId || $ctx->isSuperAdmin() || $ctx->isEmployee()) {
            return false;
        }

        return $ctx->tier === 'company' || Bi::canRead($ctx, 'employees') && (new ModuleEngine($ctx, 'employees', ModuleRegistry::get('employees')))->allows('create');
    }

    private function engine(string $dataset): ModuleEngine
    {
        if (! isset(self::DATASETS[$dataset])) {
            throw new HttpException(404, 'Unknown dataset.');
        }

        return ModuleEngine::make($this->ctx, self::DATASETS[$dataset][0]);
    }

    /** Datasets the caller may import (create rights on the module, module in the plan). */
    public function datasets(): array
    {
        $out = [];
        foreach (self::DATASETS as $key => [$module, $label, $help]) {
            try {
                $engine = ModuleEngine::make($this->ctx, $module);
            } catch (\Throwable) {
                continue;
            }
            if (! $engine->allows('create')) {
                continue;
            }
            $count = DB::table('migration_batches')->where('company_id', $this->ctx->companyId)->where('dataset', $key)->whereIn('status', ['committed', 'signed_off'])->sum('created_count');
            $out[] = ['key' => $key, 'label' => $label, 'help' => $help, 'imported' => (int) $count, 'columns' => $this->columns($key)];
        }

        return $out;
    }

    /**
     * Template columns: the module's create form (or writable fields) plus custom fields.
     * People are referenced by Employee ID (or email).
     *
     * @return array<int, array{key: string, label: string, required: bool, type: string, hint: ?string}>
     */
    public function columns(string $dataset): array
    {
        $engine = $this->engine($dataset);
        $meta = $engine->meta();
        $specs = $engine->def['fields'];
        $fields = $meta['form'] ?? $meta['fields'];
        $hidden = array_merge($meta['hidden'] ?? [], $meta['readonly'] ?? []);
        $cols = [];
        foreach ($fields as $f) {
            $key = $f['key'];
            if (in_array($key, self::SKIP_FIELDS, true) || in_array($key, $hidden, true) || ($f['mode'] ?? null) === 'edit' || ($f['type'] ?? '') === 'password') {
                continue;
            }
            $isUser = ($specs[$key]['kind'] ?? null) === 'user';
            $label = $f['label'] ?? ucfirst(strtolower(trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $key))));
            $opts = $meta['options'][$key] ?? ($f['options'] ?? null);
            $hint = match (true) {
                $isUser => 'Employee ID or email',
                ($f['type'] ?? '') === 'date' => 'YYYY-MM-DD',
                ($f['type'] ?? '') === 'multiselect' => 'comma separated',
                is_array($opts) && $opts && count($opts) <= 12 => 'One of: ' . implode(', ', array_map(fn ($o) => is_array($o) ? ($o['label'] ?? $o['value'] ?? '') : (string) $o, $opts)),
                default => null,
            };
            $cols[] = ['key' => $key, 'label' => $isUser ? "{$label} (Employee ID)" : $label, 'required' => ($f['required'] ?? false) === true, 'type' => $isUser ? 'person' : ($f['type'] ?? 'text'), 'hint' => $hint,
                // free text with suggestions (e.g. Department): a new value creates a new master record
                'suggest' => ! $isUser && ($f['type'] ?? 'text') === 'text' && is_array($opts) && $opts ? array_map(fn ($o) => mb_strtolower(is_array($o) ? (string) ($o['label'] ?? '') : (string) $o), $opts) : null];
        }
        foreach ($meta['customFields'] ?? [] as $c) {
            if (! empty($c['enabled']) || ! isset($c['enabled'])) {
                $cols[] = ['key' => $c['key'], 'label' => $c['label'], 'required' => ! empty($c['required']), 'type' => $c['type'] ?? 'text', 'hint' => 'Custom field'];
            }
        }

        return $cols;
    }

    /** CSV template: header row, a hint row (deleted on upload when left as is). */
    public function template(string $dataset): string
    {
        $cols = $this->columns($dataset);
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map(fn ($c) => $c['label'] . ($c['required'] ? ' *' : ''), $cols), ',', '"', '');
        fputcsv($out, array_map(fn ($c) => '# ' . ($c['hint'] ?? ($c['required'] ? 'required' : 'optional')), $cols), ',', '"', '');
        rewind($out);

        return stream_get_contents($out);
    }

    // ------------------------------------------------------------------ upload & validate

    /** Parses the CSV, matches the header to fields and validates every row (dry run). */
    public function upload(string $dataset, string $fileName, string $content): object
    {
        $cols = $this->columns($dataset);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', $content), fn ($l) => trim($l) !== ''));
        if (count($lines) < 2) {
            throw ValidationException::withMessages(['file' => 'The file needs a header row and at least one data row.']);
        }
        $header = str_getcsv(array_shift($lines), ',', '"', '');
        $norm = fn (string $s) => preg_replace('/[^a-z0-9]/', '', strtolower(preg_replace('/\(employee id\)|\*$/i', '', trim($s))));
        $byName = [];
        foreach ($cols as $c) {
            $byName[$norm($c['label'])] = $c;
            $byName[$norm($c['key'])] = $c;
        }
        $map = [];
        $ignored = [];
        foreach ($header as $i => $h) {
            $c = $byName[$norm((string) $h)] ?? null;
            $c ? $map[$i] = $c : ($h !== '' ? $ignored[] = (string) $h : null);
        }
        if (! $map) {
            throw ValidationException::withMessages(['file' => 'None of the columns match this dataset. Start from the template.']);
        }
        $missing = array_values(array_map(fn ($c) => $c['label'], array_filter($cols, fn ($c) => $c['required'] && ! in_array($c['key'], array_column($map, 'key'), true))));
        if ($missing) {
            throw ValidationException::withMessages(['file' => 'Required columns are missing: ' . implode(', ', $missing) . '.']);
        }

        $rows = [];
        foreach ($lines as $i => $line) {
            $cells = str_getcsv($line, ',', '"', '');
            if (isset($cells[0]) && str_starts_with(trim((string) $cells[0]), '#')) {
                continue; // the template's hint row
            }
            $r = [];
            foreach ($map as $idx => $c) {
                $v = trim((string) ($cells[$idx] ?? ''));
                if ($v !== '') {
                    $r[$c['key']] = $v;
                }
            }
            if ($r) {
                $rows[] = ['line' => $i + 2, 'data' => $r];
            }
        }
        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'The file has no data rows.']);
        }
        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'Up to ' . self::MAX_ROWS . ' rows per file. Split the file and upload the parts one after another.']);
        }

        $results = $this->run($dataset, $rows, false);
        $invalid = count(array_filter($results, fn ($r) => ! $r['ok']));
        $id = DB::table('migration_batches')->insertGetId([
            'company_id' => $this->ctx->companyId, 'dataset' => $dataset, 'file_name' => mb_substr($fileName, 0, 255), 'status' => 'validated',
            'total' => count($rows), 'valid' => count($rows) - $invalid, 'invalid' => $invalid,
            'columns' => json_encode(array_values(array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label']], $map))),
            'ignored' => json_encode($ignored), 'rows' => json_encode($rows), 'results' => json_encode($results),
            'created_by' => $this->ctx->user->id, 'created_by_name' => $this->ctx->user->name, 'created_at' => now(), 'updated_at' => now(),
        ]);
        AuditLog::record('migration_validated', 'migration', $id, self::DATASETS[$dataset][1] . ": {$fileName} — " . count($rows) . " rows, {$invalid} with errors", [], $this->ctx->user, $this->ctx->companyId);

        return $this->batch($id);
    }

    /**
     * Creates every row inside one transaction (each row in its own savepoint, so later rows see
     * earlier ones and duplicates within the file are caught). $commit false = always rolled back.
     *
     * @param array<int, array{line: int, data: array}> $rows
     * @return array<int, array{row: int, ok: bool, errors: string[], id?: int}>
     */
    private function run(string $dataset, array $rows, bool $commit, ?array $only = null, bool $sendEmails = false): array
    {
        $engine = $this->engine($dataset);
        $labels = array_column($this->columns($dataset), 'label', 'key');
        $columns = $this->columns($dataset);
        $people = array_column(array_filter($columns, fn ($c) => $c['type'] === 'person'), 'key');
        $suggest = array_filter(array_column($columns, 'suggest', 'key'));
        $seen = [];
        $mailer = config('mail.default');
        if (! $commit || ! $sendEmails) {
            config(['mail.default' => 'array']);   // no welcome emails during a dry run or a silent import
        }
        $results = [];
        DB::beginTransaction();
        try {
            foreach ($rows as $r) {
                if ($only !== null && ! in_array($r['line'], $only, true)) {
                    continue;
                }
                $input = $r['data'];
                try {
                    foreach ($people as $k) {
                        if (isset($input[$k])) {
                            $input[$k] = $this->personRef($input[$k], $labels[$k] ?? $k);
                        }
                    }
                    $warnings = [];
                    foreach ($suggest as $k => $known) {
                        $v = mb_strtolower((string) ($input[$k] ?? ''));
                        if ($v !== '' && ! in_array($v, $known, true) && ! isset($seen[$k][$v])) {
                            $warnings[] = 'New ' . strtolower($labels[$k]) . " '{$input[$k]}' will be created.";
                            $seen[$k][$v] = true;
                        }
                    }
                    $created = DB::transaction(fn () => $engine->create($input));
                    $results[] = ['row' => $r['line'], 'ok' => true, 'errors' => [], 'warnings' => $warnings, 'id' => (int) $created['id']];
                } catch (ValidationException $e) {
                    $msgs = [];
                    foreach ($e->errors() as $field => $list) {
                        foreach ($list as $m) {
                            $msgs[] = ($field !== '_' && isset($labels[$field]) && ! str_contains(strtolower($m), strtolower($labels[$field])) ? $labels[$field] . ': ' : '') . $m;
                        }
                    }
                    $results[] = ['row' => $r['line'], 'ok' => false, 'errors' => array_values(array_unique($msgs))];
                } catch (HttpException $e) {
                    $results[] = ['row' => $r['line'], 'ok' => false, 'errors' => [$e->getMessage() ?: 'Not allowed.']];
                } catch (\Throwable $e) {
                    report($e);
                    $results[] = ['row' => $r['line'], 'ok' => false, 'errors' => ['Could not be saved: ' . mb_substr($e->getMessage(), 0, 200)]];
                }
            }
            if ($commit && ! array_filter($results, fn ($x) => ! $x['ok'])) {
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            config(['mail.default' => $mailer]);
            AccessScope::flush();
        }

        return $results;
    }

    /** Employee ID → email (the engine resolves people by name or email). */
    private function personRef(string $value, string $label): string
    {
        $email = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.created_by', $this->ctx->companyUserIds)
            ->whereRaw('lower(e.employee_id) = lower(?)', [trim($value)])->value('u.email');
        if ($email) {
            return $email;
        }
        if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return $value;
        }
        throw ValidationException::withMessages(['_' => "{$label}: no employee with ID '{$value}'."]);
    }

    // ------------------------------------------------------------------ commit / rollback / reconcile

    private function row(int $id): object
    {
        $b = DB::table('migration_batches')->where('id', $id)->where('company_id', $this->ctx->companyId)->first();
        if (! $b) {
            throw new HttpException(404, 'Batch not found.');
        }

        return $b;
    }

    public function commit(int $id, bool $validOnly, bool $sendEmails): object
    {
        $b = $this->row($id);
        if ($b->status !== 'validated') {
            throw ValidationException::withMessages(['_' => 'Only a validated batch can be committed.']);
        }
        $rows = json_decode((string) $b->rows, true);
        $previous = json_decode((string) $b->results, true);
        $only = null;
        if ($validOnly) {
            $only = array_values(array_map(fn ($r) => $r['row'], array_filter($previous, fn ($r) => $r['ok'])));
            if (! $only) {
                throw ValidationException::withMessages(['_' => 'There are no valid rows to commit.']);
            }
        } elseif ((int) $b->invalid > 0) {
            throw ValidationException::withMessages(['_' => "{$b->invalid} rows have errors. Fix them and upload again, or commit the valid rows only."]);
        }
        // re-run for real: the data may have changed since validation
        $results = $this->run($b->dataset, $rows, true, $only, $sendEmails);
        $failed = array_filter($results, fn ($r) => ! $r['ok']);
        if ($failed) {
            DB::table('migration_batches')->where('id', $id)->update(['results' => json_encode($this->mergeResults($previous, $results)), 'updated_at' => now()]);
            throw ValidationException::withMessages(['_' => count($failed) . ' rows failed when committing (the data changed since validation). Nothing was saved. Check the errors and try again.']);
        }
        DB::transaction(function () use ($id, $results, $previous) {
            foreach ($results as $r) {
                DB::table('migration_records')->insert(['batch_id' => $id, 'row_no' => $r['row'], 'record_id' => $r['id']]);
            }
            DB::table('migration_batches')->where('id', $id)->update([
                'status' => 'committed', 'created_count' => count($results), 'results' => json_encode($this->mergeResults($previous, $results)),
                'committed_at' => now(), 'committed_by_name' => $this->ctx->user->name, 'updated_at' => now(),
            ]);
        });
        $b = $this->row($id);
        DB::table('migration_batches')->where('id', $id)->update(['reconciliation' => json_encode($this->reconcile($b))]);
        AuditLog::record('migration_committed', 'migration', $id, self::DATASETS[$b->dataset][1] . ': ' . count($results) . " records created from {$b->file_name}", [], $this->ctx->user, $this->ctx->companyId);

        return $this->batch($id);
    }

    private function mergeResults(array $previous, array $now): array
    {
        $byRow = [];
        foreach ($previous as $r) {
            $byRow[$r['row']] = $r;
        }
        foreach ($now as $r) {
            $byRow[$r['row']] = $r;
        }
        ksort($byRow);

        return array_values($byRow);
    }

    /** Deletes every record the batch created, newest first; all or nothing. */
    public function rollback(int $id): object
    {
        $b = $this->row($id);
        if (! in_array($b->status, ['committed', 'signed_off'], true)) {
            throw ValidationException::withMessages(['_' => 'Only a committed batch can be rolled back.']);
        }
        if ($b->status === 'signed_off') {
            throw ValidationException::withMessages(['_' => 'This batch was signed off. Remove the sign-off first if it really has to be rolled back.']);
        }
        $engine = $this->engine($b->dataset);
        $ids = DB::table('migration_records')->where('batch_id', $id)->orderByDesc('id')->pluck('record_id');
        $removed = 0;
        try {
            DB::transaction(function () use ($engine, $ids, &$removed) {
                foreach ($ids as $rid) {
                    try {
                        $engine->find((int) $rid);
                    } catch (HttpException) {
                        continue; // already deleted by hand
                    }
                    $engine->delete((int) $rid);
                    $removed++;
                }
            });
        } catch (ValidationException|HttpException $e) {
            $msg = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage();
            throw ValidationException::withMessages(['_' => "Rollback stopped, nothing was removed: {$msg} Records created by this batch are already in use (for example in payroll or leave)."]);
        }
        AccessScope::flush();
        DB::table('migration_batches')->where('id', $id)->update(['status' => 'rolled_back', 'rolled_back_at' => now(), 'rolled_back_by_name' => $this->ctx->user->name, 'updated_at' => now()]);
        AuditLog::record('migration_rolled_back', 'migration', $id, self::DATASETS[$b->dataset][1] . ": {$removed} records removed ({$b->file_name})", [], $this->ctx->user, $this->ctx->companyId);

        return $this->batch($id);
    }

    /**
     * File vs system after commit: record counts, totals of numeric columns and counts per
     * group (e.g. employees per department), read back through the module.
     */
    public function reconcile(object $b): array
    {
        $engine = $this->engine($b->dataset);
        $cols = json_decode((string) $b->columns, true);
        $rows = json_decode((string) $b->rows, true);
        $results = collect(json_decode((string) $b->results, true))->keyBy('row');
        $types = array_column($this->columns($b->dataset), 'type', 'key');
        $created = DB::table('migration_records')->where('batch_id', $b->id)->get();
        $system = [];
        foreach ($created as $rec) {
            try {
                $system[$rec->row_no] = $engine->find((int) $rec->record_id);
            } catch (\Throwable) {
                // deleted since
            }
        }
        $imported = array_filter($rows, fn ($r) => ($results[$r['line']]['ok'] ?? false));
        $checks = [['label' => 'Records', 'file' => count($imported), 'system' => count($system)]];
        foreach ($cols as $c) {
            if (in_array($types[$c['key']] ?? '', ['number', 'money'], true)) {
                $f = array_sum(array_map(fn ($r) => (float) str_replace(',', '', (string) ($r['data'][$c['key']] ?? 0)), $imported));
                $s = array_sum(array_map(fn ($x) => (float) ($x[$c['key']] ?? 0), $system));
                $checks[] = ['label' => "Total {$c['label']}", 'file' => round($f, 2), 'system' => round($s, 2)];
            }
        }
        $groupKey = collect($cols)->first(fn ($c) => in_array($c['key'], ['department', 'type', 'employee', 'branch'], true))['key'] ?? null;
        $groups = [];
        if ($groupKey) {
            $label = collect($cols)->firstWhere('key', $groupKey)['label'];
            $fileCounts = collect($imported)->countBy(fn ($r) => (string) ($r['data'][$groupKey] ?? '—'));
            $sysCounts = collect($system)->countBy(fn ($x) => (string) ($x[$groupKey] ?? '—'));
            if ($types[$groupKey] === 'person') {   // the file holds codes, the system names: compare totals only
                $fileCounts = collect(['All people' => $fileCounts->sum()]);
                $sysCounts = collect(['All people' => $sysCounts->sum()]);
            }
            foreach ($fileCounts->keys()->merge($sysCounts->keys())->unique()->sort() as $k) {
                $groups[] = ['group' => $k, 'file' => (int) ($fileCounts[$k] ?? 0), 'system' => (int) ($sysCounts[$k] ?? 0)];
            }
            $groups = ['by' => $label, 'rows' => $groups];
        }
        $ok = collect($checks)->every(fn ($c) => abs((float) $c['file'] - (float) $c['system']) < 0.01)
            && collect($groups['rows'] ?? [])->every(fn ($g) => $g['file'] === $g['system']);

        return ['checks' => $checks, 'groups' => $groups ?: null, 'matched' => $ok, 'at' => now()->toIso8601String()];
    }

    public function refreshReconciliation(int $id): object
    {
        $b = $this->row($id);
        if (! in_array($b->status, ['committed', 'signed_off'], true)) {
            throw ValidationException::withMessages(['_' => 'Reconciliation needs a committed batch.']);
        }
        DB::table('migration_batches')->where('id', $id)->update(['reconciliation' => json_encode($this->reconcile($b)), 'updated_at' => now()]);

        return $this->batch($id);
    }

    public function signOff(int $id, ?string $note, bool $remove = false): object
    {
        $b = $this->row($id);
        if ($remove) {
            if ($b->status !== 'signed_off') {
                throw ValidationException::withMessages(['_' => 'This batch is not signed off.']);
            }
            DB::table('migration_batches')->where('id', $id)->update(['status' => 'committed', 'signed_off_at' => null, 'signed_off_by_name' => null, 'sign_off_note' => null, 'updated_at' => now()]);
            AuditLog::record('migration_signoff_removed', 'migration', $id, self::DATASETS[$b->dataset][1] . ': sign-off removed', [], $this->ctx->user, $this->ctx->companyId);

            return $this->batch($id);
        }
        if ($b->status !== 'committed') {
            throw ValidationException::withMessages(['_' => 'Only a committed batch can be signed off.']);
        }
        $rec = json_decode((string) $b->reconciliation, true);
        if (! ($rec['matched'] ?? false) && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'The reconciliation has differences. Explain them in the sign-off note.']);
        }
        DB::table('migration_batches')->where('id', $id)->update(['status' => 'signed_off', 'signed_off_at' => now(), 'signed_off_by_name' => $this->ctx->user->name,
            'sign_off_note' => $note ? mb_substr($note, 0, 1000) : null, 'updated_at' => now()]);
        AuditLog::record('migration_signed_off', 'migration', $id, self::DATASETS[$b->dataset][1] . ': data migration signed off', [], $this->ctx->user, $this->ctx->companyId);

        return $this->batch($id);
    }

    // ------------------------------------------------------------------ read

    public function batches(): array
    {
        return DB::table('migration_batches')->where('company_id', $this->ctx->companyId)->orderByDesc('id')->limit(100)
            ->get(['id', 'dataset', 'file_name', 'status', 'total', 'valid', 'invalid', 'created_count', 'created_by_name', 'created_at', 'committed_at', 'signed_off_at', 'rolled_back_at'])
            ->map(fn ($b) => (array) $b + ['datasetLabel' => self::DATASETS[$b->dataset][1] ?? $b->dataset])->all();
    }

    public function batch(int $id): object
    {
        $b = $this->row($id);
        $rows = collect(json_decode((string) $b->rows, true))->keyBy('line');
        $results = collect(json_decode((string) $b->results, true))->map(fn ($r) => $r + ['data' => $rows[$r['row']]['data'] ?? []])->values();

        return (object) [
            'id' => (int) $b->id, 'dataset' => $b->dataset, 'datasetLabel' => self::DATASETS[$b->dataset][1] ?? $b->dataset, 'fileName' => $b->file_name, 'status' => $b->status,
            'total' => (int) $b->total, 'valid' => (int) $b->valid, 'invalid' => (int) $b->invalid, 'created' => (int) $b->created_count,
            'columns' => json_decode((string) $b->columns, true), 'ignored' => json_decode((string) $b->ignored, true) ?: [],
            'results' => $results, 'reconciliation' => $b->reconciliation ? json_decode((string) $b->reconciliation, true) : null,
            'createdBy' => $b->created_by_name, 'createdAt' => $b->created_at, 'committedAt' => $b->committed_at, 'committedBy' => $b->committed_by_name,
            'rolledBackAt' => $b->rolled_back_at, 'rolledBackBy' => $b->rolled_back_by_name,
            'signedOffAt' => $b->signed_off_at, 'signedOffBy' => $b->signed_off_by_name, 'signOffNote' => $b->sign_off_note,
        ];
    }

    /** The uploaded rows that failed, with an Errors column, ready to fix and upload again. */
    public function errorFile(int $id): string
    {
        $b = $this->batch($id);
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_merge(array_column($b->columns, 'label'), ['Errors (ignored when you upload the file again)']), ',', '"', '');
        foreach ($b->results as $r) {
            if (! $r['ok']) {
                fputcsv($out, array_merge(array_map(fn ($c) => $r['data'][$c['key']] ?? '', $b->columns), [implode(' | ', $r['errors'])]), ',', '"', '');
            }
        }
        rewind($out);

        return stream_get_contents($out);
    }
}
