<?php

namespace App\Api;

/**
 * Tiny builders for module field specs (see ModuleRegistry / ModuleEngine).
 *
 * A field maps one flat client key (what the React table/form shows) to the database:
 *   col   – a column on the base table (alias `t`); casts: date|time|datetime|number|int
 *   ref   – a belongs-to FK shown/written by its label (e.g. department name)
 *   user  – a belongs-to FK to users shown/written by user name (employees, owners…)
 *   bool  – boolean column shown as two labels
 *   expr  – read-only SQL expression (aggregates, joins)
 *   none  – the client has the key but the backend has no column (always null, ignored on write)
 *
 * Status specs follow the same idea (statusCol / statusBool / statusConst / statusExpr).
 */
class F
{
    public static function col(string $column, ?string $cast = null, array $extra = []): array
    {
        return ['kind' => 'col', 'col' => $column, 'cast' => $cast] + $extra;
    }

    public static function date(string $column): array
    {
        return self::col($column, 'date');
    }

    public static function time(string $column): array
    {
        return self::col($column, 'time');
    }

    public static function num(string $column): array
    {
        return self::col($column, 'number');
    }

    /** Enum column with explicit raw values (when the table has no CHECK constraint). */
    public static function enum(string $column, array $values): array
    {
        return self::col($column, null, ['values' => $values]);
    }

    /**
     * @param string      $table  referenced table
     * @param string      $fk     FK column on the base table
     * @param string      $label  SQL expression on alias `r` used as the label (default r.name)
     * @param bool        $create create the referenced row when the label is unknown
     */
    public static function ref(string $table, string $fk, string $label = 'r.name', bool $create = true): array
    {
        return ['kind' => 'ref', 'table' => $table, 'fk' => $fk, 'label' => $label, 'create' => $create];
    }

    public static function user(string $fk): array
    {
        return ['kind' => 'user', 'fk' => $fk];
    }

    /**
     * Boolean shown as two labels. `$raw` = the stored [true, false] values when the column
     * isn't a real boolean (e.g. plans use varchar 'on' / 'off').
     */
    public static function bool(string $column, array $labels = ['Yes', 'No'], ?array $raw = null): array
    {
        return ['kind' => 'bool', 'col' => $column, 'labels' => $labels, 'raw' => $raw];
    }

    /**
     * A form field for the SPA (server-driven forms). Types: text, email, password, number,
     * money, date, select, textarea, switch, color. Extra keys: required (bool|'create'),
     * options, mode ('create'|'edit'), showIf ([key => value]), help, placeholder, default.
     */
    public static function field(string $key, string $label, string $type = 'text', array $extra = []): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type] + $extra;
    }

    public static function expr(string $sql, ?string $cast = null, bool $writable = false): array
    {
        return ['kind' => 'expr', 'sql' => $sql, 'cast' => $cast, 'writable' => $writable];
    }

    /** Numeric column with an inclusive range (validated server-side). */
    public static function ranged(string $column, float $min, float $max, bool $integer = false): array
    {
        return self::col($column, $integer ? 'int' : 'number', ['min' => $min, 'max' => $max]);
    }

    public static function none(): array
    {
        return ['kind' => 'none'];
    }

    /** Status stored in a column. Allowed values come from `$values` or the table's CHECK constraint. */
    public static function statusCol(string $column = 'status', ?array $values = null): array
    {
        return ['kind' => 'col', 'col' => $column, 'values' => $values];
    }

    public static function statusBool(string $column, array $labels = ['Active', 'Inactive'], ?array $raw = null): array
    {
        return ['kind' => 'bool', 'col' => $column, 'labels' => $labels, 'raw' => $raw];
    }

    public static function statusConst(string $value = 'Active'): array
    {
        return ['kind' => 'const', 'value' => $value];
    }

    /** Read-only computed status; `$labels` lists the possible values for filters. */
    public static function statusExpr(string $sql, array $labels): array
    {
        return ['kind' => 'expr', 'sql' => $sql, 'labels' => $labels];
    }

    /** Raw DB value → label shown in the UI ("in_progress" → "In Progress"). */
    public static function humanize(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return $raw;
        }

        return $raw === strtolower($raw) ? ucwords(str_replace('_', ' ', $raw)) : $raw;
    }

    public static function normalize(string $value): string
    {
        return trim(strtolower(str_replace(['_', '-'], ' ', $value)));
    }

    /** Label → raw value from an allowed list (case/underscore-insensitive); null when no match. */
    public static function matchValue(string $label, array $values): ?string
    {
        $needle = self::normalize($label);
        foreach ($values as $value) {
            if (self::normalize((string) $value) === $needle) {
                return (string) $value;
            }
        }

        return null;
    }
}
