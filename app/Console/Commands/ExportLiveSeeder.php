<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Exports the rows of the current database into a portable seeder
 * (database/seeders/LiveData/*.json + manifest.json), loaded on another server with
 *
 *     php artisan migrate --force
 *     php artisan db:seed --class=LiveDataSeeder --force
 *
 * Works from PostgreSQL (local) into PostgreSQL or MySQL (live): data is plain JSON and the
 * seeder uses the query builder only. Runtime tables (sessions, tokens, cache, jobs, migrations)
 * are never exported.
 *
 *   php artisan seeder:export-live                     everything
 *   php artisan seeder:export-live --only=setup        plans, roles, permissions, settings, currencies, templates
 *   php artisan seeder:export-live --exclude=media,webhooks
 */
class ExportLiveSeeder extends Command
{
    protected $signature = 'seeder:export-live
        {--only= : "setup" for reference data only, or a comma list of tables}
        {--exclude= : comma list of tables to leave out}
        {--path=database/seeders/LiveData : output folder}';

    protected $description = 'Export the current database rows into a portable seeder (LiveDataSeeder) for the live server';

    /** Never exported: runtime/state tables that the live server builds itself. */
    private const SKIP = [
        'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'personal_access_tokens', 'password_reset_tokens', 'password_resets',
    ];

    /** --only=setup: what a fresh live install needs to look like the local one, without tenant HR data. */
    private const SETUP = [
        'permissions', 'roles', 'role_has_permissions', 'plans', 'currencies', 'settings', 'email_templates',
        'email_template_langs', 'user_email_templates', 'landing_page_custom_pages', 'landing_page_settings',
        'coupons', 'referral_settings', 'payment_settings',
    ];

    public function handle(): int
    {
        $tables = $this->tables();
        $only = trim((string) $this->option('only'));
        if ($only === 'setup') {
            $tables = array_values(array_intersect($tables, self::SETUP));
        } elseif ($only !== '') {
            $tables = array_values(array_intersect($tables, array_map('trim', explode(',', $only))));
        }
        $exclude = array_filter(array_map('trim', explode(',', (string) $this->option('exclude'))));
        $tables = array_values(array_diff($tables, self::SKIP, $exclude));
        $tables = $this->orderByForeignKeys($tables);

        $dir = base_path($this->option('path'));
        File::ensureDirectoryExists($dir);
        foreach (File::glob($dir . '/*.json') as $old) {
            File::delete($old);
        }

        $manifest = ['exported_at' => now()->toIso8601String(), 'source' => DB::connection()->getDriverName(), 'tables' => []];
        $total = 0;
        foreach ($tables as $table) {
            $count = DB::table($table)->count();
            if ($count === 0) {
                continue;
            }
            $hasId = $this->hasColumn($table, 'id');
            $query = DB::table($table);
            $hasId ? $query->orderBy('id') : $query->orderByRaw('1');
            $rows = $query->get()->map(fn ($r) => (array) $r)->all();
            File::put("{$dir}/{$table}.json", json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            $manifest['tables'][] = ['table' => $table, 'rows' => $count, 'key' => $hasId ? 'id' : null];
            $total += $count;
            $this->line(str_pad($table, 42) . $count);
        }
        File::put("{$dir}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->info(count($manifest['tables']) . " tables, {$total} rows → {$this->option('path')}");
        $this->line('On the live server: php artisan migrate --force && php artisan db:seed --class=LiveDataSeeder --force');

        return self::SUCCESS;
    }

    /** @return string[] */
    private function tables(): array
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => collect(DB::select("select tablename from pg_tables where schemaname = current_schema() order by tablename"))->pluck('tablename')->all(),
            'mysql', 'mariadb' => collect(DB::select('select table_name as t from information_schema.tables where table_schema = database() and table_type = ? order by table_name', ['BASE TABLE']))->pluck('t')->all(),
            default => collect(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name"))->pluck('name')->all(),
        };
    }

    private function hasColumn(string $table, string $column): bool
    {
        return \Illuminate\Support\Facades\Schema::hasColumn($table, $column);
    }

    /** Parents before children, so the import also works where foreign keys can't be switched off. */
    private function orderByForeignKeys(array $tables): array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return $tables;
        }
        $edges = DB::select("
            select tc.table_name as child, ccu.table_name as parent
            from information_schema.table_constraints tc
            join information_schema.constraint_column_usage ccu on ccu.constraint_name = tc.constraint_name and ccu.table_schema = tc.table_schema
            where tc.constraint_type = 'FOREIGN KEY' and tc.table_schema = current_schema()");
        $parents = array_fill_keys($tables, []);
        foreach ($edges as $e) {
            if (isset($parents[$e->child]) && isset($parents[$e->parent]) && $e->child !== $e->parent) {
                $parents[$e->child][$e->parent] = true;
            }
        }
        $ordered = [];
        $visiting = [];
        $visit = function (string $t) use (&$visit, &$ordered, &$visiting, $parents) {
            if (isset($ordered[$t]) || isset($visiting[$t])) {
                return; // done, or a cycle (FK checks are off during import anyway)
            }
            $visiting[$t] = true;
            foreach (array_keys($parents[$t]) as $p) {
                $visit($p);
            }
            $ordered[$t] = true;
        };
        foreach ($tables as $t) {
            $visit($t);
        }

        return array_keys($ordered);
    }
}
