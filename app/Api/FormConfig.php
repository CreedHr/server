<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Per-company form configuration of a module (form_fields + custom_field_values).
 *
 * A module opts in with a `formConfig` entry in its ModuleRegistry definition:
 *   'formConfig' => ['labels' => [key => label], 'locked' => [keys that must stay required + enabled]]
 *
 * Built-in fields: a company may rename them, make them required/optional and disable them
 *   (except `locked` ones). Disabled fields are removed from the form and ignored on write.
 * Custom fields: added, edited, disabled or removed (soft delete) per company. Their values live in
 *   custom_field_values and are returned on every row under their key (always prefixed `cf_`).
 */
class FormConfig
{
    public const TYPES = ['text', 'textarea', 'number', 'date', 'email', 'tel', 'select', 'multiselect', 'switch'];

    private static ?bool $ready = null;

    /** @var array<string, array> */
    private static array $cache = [];

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('form_fields') && Schema::hasTable('custom_field_values');
    }

    public static function enabled(?array $def): bool
    {
        return $def !== null && isset($def['formConfig']) && self::ready();
    }

    /** Modules a company can configure: key => title. */
    public static function modules(): array
    {
        $out = [];
        foreach (ModuleRegistry::all() as $key => $def) {
            if (isset($def['formConfig'])) {
                $out[$key] = $def['title'];
            }
        }

        return $out;
    }

    /** Built-in configurable fields of a module: key => [label, locked]. */
    public static function builtIns(array $def): array
    {
        $cfg = $def['formConfig'] ?? [];
        $out = [];
        foreach ($def['fields'] as $key => $spec) {
            $writable = in_array($spec['kind'], ['col', 'ref', 'user', 'bool'], true)
                || ($spec['kind'] === 'expr' && ! empty($spec['writable']));
            if (! $writable || in_array($key, $cfg['exclude'] ?? [], true)) {
                continue;
            }
            $out[$key] = [
                'label' => $cfg['labels'][$key] ?? Str::headline($key),
                'locked' => in_array($key, $cfg['locked'] ?? [], true),
            ];
        }
        foreach ($cfg['extra'] ?? [] as $key => $label) { // fields written by custom handlers only
            $out[$key] ??= ['label' => $label, 'locked' => in_array($key, $cfg['locked'] ?? [], true)];
        }
        // same order as the module's form (the `labels` list), unlisted fields after
        $order = array_flip(array_keys($cfg['labels'] ?? []));
        uksort($out, fn ($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        return $out;
    }

    /** Stored rows (not removed) for a company + module, keyed by field_key. */
    public static function rows(?int $companyId, string $module): array
    {
        if (! $companyId || ! self::ready()) {
            return [];
        }
        $cacheKey = "{$companyId}|{$module}";

        return self::$cache[$cacheKey] ??= DB::table('form_fields')
            ->where('company_id', $companyId)->where('module', $module)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('id')->get()
            ->keyBy('field_key')->all();
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    private static function json(?string $value): array
    {
        $decoded = $value ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** One custom field row in the SPA's ServerField shape (+ config extras). */
    public static function customJson(object $row): array
    {
        return [
            'key' => $row->field_key,
            'label' => $row->label ?: Str::headline(substr($row->field_key, 3)),
            'type' => $row->type,
            'options' => self::json($row->options),
            'required' => (bool) $row->is_required,
            'active' => (bool) $row->is_active,
            'showInTable' => (bool) $row->show_in_table,
            'help' => $row->help,
            'placeholder' => $row->placeholder,
            'validation' => (object) self::json($row->validation),
            'sortOrder' => (int) $row->sort_order,
            'custom' => true,
        ];
    }

    /** Active custom fields for a company + module (form/table order). */
    public static function customFields(?int $companyId, string $module, bool $activeOnly = true): array
    {
        $out = [];
        foreach (self::rows($companyId, $module) as $row) {
            if ($row->is_custom && (! $activeOnly || $row->is_active)) {
                $out[] = self::customJson($row);
            }
        }

        return $out;
    }

    /** Built-in overrides: key => {label, required, active}. */
    public static function overrides(?int $companyId, string $module, array $def): array
    {
        $out = [];
        $builtIns = self::builtIns($def);
        foreach (self::rows($companyId, $module) as $key => $row) {
            if ($row->is_custom || ! isset($builtIns[$key])) {
                continue;
            }
            $locked = $builtIns[$key]['locked'];
            $out[$key] = [
                'label' => $row->label ?: null,
                'required' => $locked ? true : (bool) $row->is_required,
                'active' => $locked ? true : (bool) $row->is_active,
            ];
        }

        return $out;
    }

    /** Everything the configuration page shows: built-ins (with overrides) then custom fields. */
    public static function describe(int $companyId, string $module, array $def): array
    {
        $rows = self::rows($companyId, $module);
        $fields = [];
        foreach (self::builtIns($def) as $key => $info) {
            $row = $rows[$key] ?? null;
            $fields[] = [
                'key' => $key,
                'label' => ($row && ! $row->is_custom && $row->label) ? $row->label : $info['label'],
                'defaultLabel' => $info['label'],
                'type' => 'built-in',
                'required' => $info['locked'] || ($row ? (bool) $row->is_required : in_array($key, $def['formConfig']['required'] ?? [], true)),
                'active' => $info['locked'] || ! $row || (bool) $row->is_active,
                'locked' => $info['locked'],
                'custom' => false,
            ];
        }
        foreach (self::customFields($companyId, $module, false) as $field) {
            $fields[] = $field;
        }

        return $fields;
    }

    // ------------------------------------------------------------------ admin writes

    /** Validate a custom-field definition payload; returns DB columns. */
    public static function validateDefinition(array $input, bool $creating): array
    {
        $row = [];
        if ($creating || array_key_exists('label', $input)) {
            $label = trim((string) ($input['label'] ?? ''));
            if ($label === '' || mb_strlen($label) > 120) {
                throw ValidationException::withMessages(['label' => 'Label is required (max 120 characters).']);
            }
            $row['label'] = $label;
        }
        if ($creating || array_key_exists('type', $input)) {
            $type = (string) ($input['type'] ?? 'text');
            if (! in_array($type, self::TYPES, true)) {
                throw ValidationException::withMessages(['type' => 'Type must be one of: ' . implode(', ', self::TYPES) . '.']);
            }
            $row['type'] = $type;
        }
        if (array_key_exists('options', $input)) {
            $options = is_array($input['options']) ? $input['options'] : preg_split('/[\r\n,]+/', (string) $input['options']);
            $options = array_values(array_unique(array_filter(array_map(fn ($o) => mb_substr(trim((string) $o), 0, 100), $options), 'strlen')));
            if (count($options) > 100) {
                throw ValidationException::withMessages(['options' => 'At most 100 options.']);
            }
            $row['options'] = json_encode($options, JSON_UNESCAPED_UNICODE);
        }
        $type = $row['type'] ?? ($input['_currentType'] ?? 'text');
        if (in_array($type, ['select', 'multiselect'], true)) {
            $opts = isset($row['options']) ? json_decode($row['options'], true) : ($input['_currentOptions'] ?? []);
            if (! $opts) {
                throw ValidationException::withMessages(['options' => 'Add at least one option for a list field.']);
            }
        }
        foreach (['required' => 'is_required', 'active' => 'is_active', 'showInTable' => 'show_in_table'] as $key => $col) {
            if (array_key_exists($key, $input)) {
                $row[$col] = filter_var($input[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }
        foreach (['help' => 255, 'placeholder' => 120] as $key => $max) {
            if (array_key_exists($key, $input)) {
                $value = trim((string) ($input[$key] ?? ''));
                if (mb_strlen($value) > $max) {
                    throw ValidationException::withMessages([$key => "At most {$max} characters."]);
                }
                $row[$key] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('sortOrder', $input) && is_numeric($input['sortOrder'])) {
            $row['sort_order'] = (int) $input['sortOrder'];
        }
        if (array_key_exists('validation', $input)) {
            $v = is_array($input['validation']) ? $input['validation'] : [];
            $clean = [];
            foreach (['min', 'max'] as $k) {
                if (isset($v[$k]) && $v[$k] !== '' && $v[$k] !== null) {
                    if (! is_numeric($v[$k])) {
                        throw ValidationException::withMessages(["validation.{$k}" => 'Must be a number.']);
                    }
                    $clean[$k] = $v[$k] + 0;
                }
            }
            if (! empty($v['pattern'])) {
                $pattern = (string) $v['pattern'];
                if (mb_strlen($pattern) > 200 || @preg_match('/' . str_replace('/', '\/', $pattern) . '/u', '') === false) {
                    throw ValidationException::withMessages(['validation.pattern' => 'The pattern is not a valid regular expression.']);
                }
                $clean['pattern'] = $pattern;
                if (! empty($v['message'])) {
                    $clean['message'] = mb_substr((string) $v['message'], 0, 150);
                }
            }
            $row['validation'] = $clean ? json_encode($clean) : null;
        }

        return $row;
    }

    /** Unique `cf_` key for a new custom field. */
    public static function newKey(int $companyId, string $module, string $label): string
    {
        $base = 'cf_' . (Str::of($label)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->limit(60, '')->value() ?: 'field');
        $key = $base;
        $n = 2;
        while (DB::table('form_fields')->where('company_id', $companyId)->where('module', $module)->where('field_key', $key)->exists()) {
            $key = $base . '_' . $n++;
        }

        return $key;
    }

    // ------------------------------------------------------------------ record writes

    /**
     * Apply the company's configuration to a write payload:
     *  - disabled built-in fields are dropped
     *  - required built-in overrides are enforced
     *  - custom field values are validated and split off
     *
     * @return array{0: array, 1: array<string, ?string>} [built-in input, custom values]
     */
    public static function apply(?int $companyId, string $module, array $def, array $input, bool $creating, array $readOnly = []): array
    {
        $errors = [];
        foreach (self::overrides($companyId, $module, $def) as $key => $o) {
            if (! $o['active']) {
                unset($input[$key]);
                continue;
            }
            if ($o['required'] && ! in_array($key, $readOnly, true)) {
                $missing = $creating ? self::isBlank($input[$key] ?? null) : (array_key_exists($key, $input) && self::isBlank($input[$key]));
                if ($missing) {
                    $errors[$key] = ($o['label'] ?: Str::headline($key)) . ' is required.';
                }
            }
        }

        $values = [];
        foreach (self::customFields($companyId, $module, false) as $field) {
            $key = $field['key'];
            $present = array_key_exists($key, $input);
            $raw = $input[$key] ?? null;
            unset($input[$key]);
            if (! $field['active'] || in_array($key, $readOnly, true)) {
                continue;
            }
            if (self::isBlank($raw)) {
                if ($field['required'] && ($creating || $present)) {
                    $errors[$key] = "{$field['label']} is required.";
                } elseif ($present) {
                    $values[$key] = null;
                }
                continue;
            }
            try {
                $values[$key] = self::normalizeValue($field, $raw);
            } catch (ValidationException $e) {
                $errors[$key] = $e->getMessage();
            }
        }
        // unknown cf_ keys (removed fields) are ignored, never written to the base table
        foreach (array_keys($input) as $key) {
            if (str_starts_with((string) $key, 'cf_')) {
                unset($input[$key]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [$input, $values];
    }

    private static function isBlank(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }

    /** Validate one custom value by type; returns the stored string. */
    public static function normalizeValue(array $field, mixed $raw): string
    {
        $value = is_scalar($raw) ? trim((string) $raw) : '';
        $label = $field['label'];
        $v = (array) $field['validation'];
        $fail = fn (string $msg) => throw ValidationException::withMessages([$field['key'] => $msg]);

        switch ($field['type']) {
            case 'number':
                $clean = str_replace([',', ' '], '', $value);
                if (! is_numeric($clean)) {
                    $fail("{$label} must be a number.");
                }
                if (isset($v['min']) && (float) $clean < (float) $v['min']) {
                    $fail("{$label} must be at least {$v['min']}.");
                }
                if (isset($v['max']) && (float) $clean > (float) $v['max']) {
                    $fail("{$label} must be at most {$v['max']}.");
                }

                return (string) ($clean + 0);
            case 'date':
                $ts = strtotime($value);
                if ($ts === false) {
                    $fail("{$label} must be a valid date.");
                }

                return date('Y-m-d', $ts);
            case 'email':
                if (! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $fail("{$label} must be a valid email address.");
                }
                break;
            case 'tel':
                if (! preg_match('/^\+?[0-9][0-9\s\-]{6,18}$/', $value)) {
                    $fail("{$label} must be a valid phone number.");
                }
                break;
            case 'select':
                $match = collect($field['options'])->first(fn ($o) => strcasecmp((string) $o, $value) === 0);
                if ($match === null) {
                    $fail("{$label}: choose one of " . implode(', ', $field['options']) . '.');
                }

                return (string) $match;
            case 'multiselect':
                $picked = [];
                foreach (array_filter(array_map('trim', explode(',', $value)), 'strlen') as $item) {
                    $match = collect($field['options'])->first(fn ($o) => strcasecmp((string) $o, $item) === 0);
                    if ($match === null) {
                        $fail("{$label}: '{$item}' is not an allowed option.");
                    }
                    $picked[] = $match;
                }

                return implode(', ', array_unique($picked));
            case 'switch':
                return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true) ? 'Yes' : 'No';
        }

        $max = isset($v['max']) ? (int) $v['max'] : ($field['type'] === 'textarea' ? 5000 : 255);
        if (mb_strlen($value) > $max) {
            $fail("{$label} must be at most {$max} characters.");
        }
        if (isset($v['min']) && mb_strlen($value) < (int) $v['min']) {
            $fail("{$label} must be at least {$v['min']} characters.");
        }
        if (! empty($v['pattern']) && ! preg_match('/' . str_replace('/', '\/', $v['pattern']) . '/u', $value)) {
            $fail($v['message'] ?? "{$label} has an invalid format.");
        }

        return $value;
    }

    public static function saveValues(int $companyId, string $module, int $recordId, array $values): void
    {
        foreach ($values as $key => $value) {
            $where = ['company_id' => $companyId, 'module' => $module, 'record_id' => $recordId, 'field_key' => $key];
            if ($value === null) {
                DB::table('custom_field_values')->where($where)->delete();
            } else {
                DB::table('custom_field_values')->updateOrInsert($where, ['value' => $value, 'updated_at' => now(), 'created_at' => now()]);
            }
        }
    }

    /** @return array<int, array<string, string>> record id => key => value */
    public static function loadValues(?int $companyId, string $module, array $ids): array
    {
        if (! $ids || ! self::ready()) {
            return [];
        }
        $q = DB::table('custom_field_values')->where('module', $module)->whereIn('record_id', $ids);
        if ($companyId) {
            $q->where('company_id', $companyId);
        }
        $out = [];
        foreach ($q->get(['record_id', 'field_key', 'value']) as $row) {
            $out[(int) $row->record_id][$row->field_key] = $row->value;
        }

        return $out;
    }

    public static function deleteValues(string $module, int $recordId): void
    {
        if (self::ready()) {
            DB::table('custom_field_values')->where('module', $module)->where('record_id', $recordId)->delete();
        }
    }
}
