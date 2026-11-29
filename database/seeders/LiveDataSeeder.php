<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Loads the data exported by `php artisan seeder:export-live` (database/seeders/LiveData).
 *
 *     php artisan migrate --force
 *     php artisan db:seed --class=LiveDataSeeder --force
 *
 * Safe to run more than once: rows with an `id` are inserted or updated by id; tables without
 * an id (role_has_permissions, model_has_roles, …) skip rows that already exist. Nothing is deleted.
 * Columns the live schema doesn't have are dropped, so a slightly older live schema still loads.
 */
class LiveDataSeeder extends Seeder
{
    public function run(): void
    {
        $dir = database_path('seeders/LiveData');
        $manifestFile = "{$dir}/manifest.json";
        if (! File::exists($manifestFile)) {
            $this->command?->error('database/seeders/LiveData/manifest.json not found. Run `php artisan seeder:export-live` on the source first.');

            return;
        }
        $manifest = json_decode(File::get($manifestFile), true);
        $driver = DB::connection()->getDriverName();

        Schema::disableForeignKeyConstraints();
        try {
            foreach ($manifest['tables'] as $entry) {
                $table = $entry['table'];
                if (! Schema::hasTable($table)) {
                    $this->command?->warn("skip {$table}: table missing on this server (run migrations first)");
                    continue;
                }
                $rows = json_decode(File::get("{$dir}/{$table}.json"), true) ?: [];
                $columns = array_flip(Schema::getColumnListing($table));
                $rows = array_map(fn ($r) => array_intersect_key($r, $columns), $rows);
                $types = $this->columnTypes($table);

                foreach (array_chunk($rows, 200) as $chunk) {
                    $chunk = array_map(fn ($r) => $this->normalise($r, $types, $driver), $chunk);
                    if ($entry['key'] === 'id' && isset($columns['id'])) {
                        $update = array_values(array_diff(array_keys($chunk[0]), ['id']));
                        DB::table($table)->upsert($chunk, ['id'], $update ?: ['id']);
                    } else {
                        DB::table($table)->insertOrIgnore($chunk);
                    }
                }
                if ($driver === 'pgsql' && isset($columns['id'])) {
                    // keep new ids after the imported ones
                    DB::statement("select setval(pg_get_serial_sequence(?, 'id'), coalesce((select max(id) from \"{$table}\"), 0) + 1, false)
                        where pg_get_serial_sequence(?, 'id') is not null", [$table, $table]);
                }
                $this->command?->line(str_pad($table, 42) . count($rows));
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        foreach (['cache:clear', 'permission:cache-reset'] as $cmd) {
            try {
                \Artisan::call($cmd);
            } catch (\Throwable) {
                // command not available on this install
            }
        }
        $this->command?->info('Live data loaded.');
    }

    /** column => type name, to convert booleans/JSON between Postgres and MySQL. */
    private function columnTypes(string $table): array
    {
        $out = [];
        foreach (Schema::getColumns($table) as $c) {
            $out[$c['name']] = strtolower((string) ($c['type_name'] ?? $c['type'] ?? ''));
        }

        return $out;
    }

    private function normalise(array $row, array $types, string $driver): array
    {
        foreach ($row as $col => $value) {
            $type = $types[$col] ?? '';
            if (is_bool($value) && $driver !== 'pgsql') {
                $row[$col] = $value ? 1 : 0;
            } elseif (is_array($value)) {
                $row[$col] = json_encode($value);
            } elseif (is_string($value) && $driver !== 'pgsql' && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d+)?([+-]\d{2}(:?\d{2})?|Z)?$/', $value) && str_contains($type, 'time')) {
                // Postgres timestamps ("2026-11-23 10:00:00+05:30") → MySQL DATETIME
                $row[$col] = date('Y-m-d H:i:s', strtotime($value));
            } elseif ($driver === 'pgsql' && in_array($type, ['bool', 'boolean'], true) && ($value === 0 || $value === 1 || $value === '0' || $value === '1')) {
                $row[$col] = (bool) $value;
            }
        }

        return $row;
    }
}
