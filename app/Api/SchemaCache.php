<?php

namespace App\Api;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Reads the Postgres catalog once (cached) so the generic module engine knows,
 * per table: its columns and types, which columns are NOT NULL without a default,
 * the allowed values of CHECK (col = ANY(ARRAY[...])) enum constraints, and FK targets.
 *
 * Clear with `php artisan cache:forget api_schema_v3` after a migration.
 */
class SchemaCache
{
    private static ?array $schema = null;

    public static function get(): array
    {
        if (self::$schema !== null) {
            return self::$schema;
        }

        return self::$schema = Cache::remember('api_schema_v3', 600, fn () => self::load());
    }

    public static function flush(): void
    {
        self::$schema = null;
        Cache::forget('api_schema_v3');
    }

    private static function load(): array
    {
        $tables = [];

        $columns = DB::select("
            select table_name, column_name, udt_name, is_nullable, column_default,
                   character_maximum_length, numeric_precision, numeric_scale
            from information_schema.columns
            where table_schema = current_schema()
            order by table_name, ordinal_position
        ");
        foreach ($columns as $c) {
            $tables[$c->table_name]['columns'][$c->column_name] = [
                'type' => $c->udt_name,
                'required' => $c->is_nullable === 'NO' && $c->column_default === null,
                'max' => $c->character_maximum_length !== null ? (int) $c->character_maximum_length : null,
                'precision' => $c->udt_name === 'numeric' && $c->numeric_precision !== null ? (int) $c->numeric_precision : null,
                'scale' => $c->udt_name === 'numeric' && $c->numeric_scale !== null ? (int) $c->numeric_scale : null,
            ];
        }

        $checks = DB::select("
            select conrelid::regclass::text as table_name, pg_get_constraintdef(oid) as def
            from pg_constraint
            where contype = 'c' and connamespace = current_schema()::regnamespace
        ");
        foreach ($checks as $c) {
            if (preg_match('/\(\(?\(?(\w+)\)?::text = ANY \(\(?ARRAY\[(.+)\]/', $c->def, $m)) {
                preg_match_all("/'([^']*)'/", $m[2], $values);
                $tables[$c->table_name]['enums'][$m[1]] = $values[1];
            }
        }

        $fks = DB::select("
            select c.conrelid::regclass::text as table_name, a.attname as column_name,
                   c.confrelid::regclass::text as target
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
            where c.contype = 'f' and c.connamespace = current_schema()::regnamespace
        ");
        foreach ($fks as $f) {
            $tables[$f->table_name]['fks'][$f->column_name] = $f->target;
        }

        // who points at each table (for delete protection): child table, column, ON DELETE rule
        $refs = DB::select("
            select c.confrelid::regclass::text as parent, c.conrelid::regclass::text as child,
                   a.attname as column_name, c.confdeltype as rule
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
            where c.contype = 'f' and c.connamespace = current_schema()::regnamespace
        ");
        foreach ($refs as $r) {
            $tables[$r->parent]['referencedBy'][] = ['table' => $r->child, 'column' => $r->column_name, 'rule' => $r->rule];
        }

        return $tables;
    }

    public static function hasTable(string $table): bool
    {
        return isset(self::get()[$table]);
    }

    public static function columns(string $table): array
    {
        return self::get()[$table]['columns'] ?? [];
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return isset(self::get()[$table]['columns'][$column]);
    }

    public static function columnType(string $table, string $column): ?string
    {
        return self::get()[$table]['columns'][$column]['type'] ?? null;
    }

    /** @return array{type:string,required:bool,max:?int,precision:?int,scale:?int}|null */
    public static function column(string $table, string $column): ?array
    {
        return self::get()[$table]['columns'][$column] ?? null;
    }

    /** @return string[]|null allowed raw values of a CHECK enum column */
    public static function enum(string $table, string $column): ?array
    {
        return self::get()[$table]['enums'][$column] ?? null;
    }

    public static function fkTarget(string $table, string $column): ?string
    {
        return self::get()[$table]['fks'][$column] ?? null;
    }

    /** @return array<int, array{table:string,column:string,rule:string}> FKs pointing at this table */
    public static function referencedBy(string $table): array
    {
        return self::get()[$table]['referencedBy'] ?? [];
    }

    /** @return string[] NOT NULL columns without a DB default (excluding id/timestamps) */
    public static function requiredColumns(string $table): array
    {
        $out = [];
        foreach (self::columns($table) as $name => $meta) {
            if ($meta['required'] && ! in_array($name, ['id', 'created_at', 'updated_at'], true)) {
                $out[] = $name;
            }
        }

        return $out;
    }
}
