<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase 2, #0005 — holiday mapping.
 *
 * A holiday can be limited to legal entities, business units, branches and locations (branch
 * cities). Nothing selected in a dimension means "everyone" for that dimension; several
 * dimensions combine (an employee must match each one that has a selection). The Day column is
 * derived from the date(s).
 *
 * `forUser()` is the single answer to "which holidays apply to this employee on these dates",
 * used by attendance processing, leave day counting, payroll's absent-day count and the calendar.
 * Optional holidays are not days off unless asked for.
 */
class Holidays
{
    public const TYPES = ['Public', 'Optional', 'Company'];

    /** form key => [pivot table, pivot column, master table, label] */
    private const DIMENSIONS = [
        'legalEntities' => ['holiday_legal_entity', 'legal_entity_id', 'legal_entities', 'legal entity'],
        'businessUnits' => ['holiday_business_unit', 'business_unit_id', 'business_units', 'business unit'],
        'branch' => ['holiday_branch', 'branch_id', 'branches', 'branch'],
    ];

    public static function ready(): bool
    {
        return SchemaCache::hasTable('holiday_legal_entity') && SchemaCache::hasTable('holiday_location');
    }

    // ------------------------------------------------------------------ module overlay

    public static function apply(array $defs): array
    {
        if (! isset($defs['holidays']) || ! SchemaCache::hasTable('holiday_branch')) {
            return $defs;
        }
        $ready = self::ready();
        $names = fn (string $pivot, string $col, string $master, string $all) => F::expr(
            "coalesce((select string_agg(m.name, ', ' order by m.name) from {$pivot} p join {$master} m on m.id = p.{$col} where p.holiday_id = t.id), '{$all}')",
            null, true
        );
        $fields = [
            'name' => F::col('name'),
            'date' => F::date('start_date'),
            'endDate' => F::date('end_date'),
            'day' => F::expr(self::daySql()),
            'type' => F::col('category') + ['options' => self::TYPES],
        ];
        if ($ready) {
            $fields['legalEntities'] = $names('holiday_legal_entity', 'legal_entity_id', 'legal_entities', 'All legal entities') + ['options' => self::labels('legal_entities')];
            $fields['businessUnits'] = $names('holiday_business_unit', 'business_unit_id', 'business_units', 'All business units') + ['options' => self::labels('business_units')];
        }
        $fields['branch'] = $names('holiday_branch', 'branch_id', 'branches', 'All branches') + ['options' => self::labels('branches')];
        if ($ready) {
            $fields['locations'] = F::expr("coalesce((select string_agg(p.location, ', ' order by p.location) from holiday_location p where p.holiday_id = t.id), 'All locations')", null, true)
                + ['options' => self::locationOptions()];
            $fields['appliesTo'] = F::expr(self::appliesToSql());
        }
        $fields['description'] = F::col('description');
        $defs['holidays']['fields'] = $fields + array_diff_key($defs['holidays']['fields'], $fields);

        $base = $defs['holidays']['derive'] ?? null;
        $defs['holidays']['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($base) {
            $row = $base ? $base($row, $input, $creating, $e, $id) : $row;
            $cur = $id ? DB::table('holidays')->find($id) : null;
            $start = $row['start_date'] ?? ($cur ? substr((string) $cur->start_date, 0, 10) : null);
            $end = $row['end_date'] ?? ($cur && $cur->end_date ? substr((string) $cur->end_date, 0, 10) : $start);
            if ($start && $end && $end < $start) {
                throw ValidationException::withMessages(['endDate' => 'The end date must be on or after the start date.']);
            }
            if ($start && $end && (strtotime($end) - strtotime($start)) / 86400 > 30) {
                throw ValidationException::withMessages(['endDate' => 'A holiday can span at most 31 days.']);
            }
            if (isset($input['type']) && $input['type'] !== '') {
                $type = collect(self::TYPES)->first(fn ($t) => strcasecmp($t, trim((string) $input['type'])) === 0);
                if (! $type) {
                    throw ValidationException::withMessages(['type' => 'Pick Public, Optional or Company.']);
                }
                $row['category'] = $type;
            }
            self::selection($input, $e, $id); // unknown names / contradictions → 422 before anything is written

            return $row;
        };
        $defs['holidays']['afterSave'] = function (int $id, array $input, bool $creating, ModuleEngine $e) {
            foreach (self::selection($input, $e, $id) as $key => $values) {
                if ($values === null) {
                    continue; // not sent: keep the mapping
                }
                if ($key === 'locations') {
                    DB::table('holiday_location')->where('holiday_id', $id)->delete();
                    foreach ($values as $loc) {
                        DB::table('holiday_location')->insert(['holiday_id' => $id, 'location' => $loc, 'created_at' => now(), 'updated_at' => now()]);
                    }
                    continue;
                }
                [$pivot, $col] = self::DIMENSIONS[$key];
                DB::table($pivot)->where('holiday_id', $id)->delete();
                foreach ($values as $ref) {
                    DB::table($pivot)->insert(['holiday_id' => $id, $col => $ref, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        };
        $defs['holidays']['formConfig']['labels'] = ($defs['holidays']['formConfig']['labels'] ?? []) + [
            'legalEntities' => 'Legal entities', 'businessUnits' => 'Business units', 'branch' => 'Branches', 'locations' => 'Locations',
        ];

        return $defs;
    }

    /**
     * The mapping sent in the form, resolved to ids (locations to canonical city names).
     * null = field not sent. Throws 422 for unknown names and for branches outside the chosen
     * legal entities / locations (such a holiday would apply to nobody in that branch).
     *
     * @return array<string, array<int, int|string>|null>
     */
    private static function selection(array $input, ModuleEngine $e, ?int $id): array
    {
        $out = [];
        foreach (self::DIMENSIONS as $key => [, , $master, $label]) {
            if ($key !== 'branch' && ! self::ready()) {
                continue;
            }
            $out[$key] = self::resolve($input, $key, $master, $label, $e);
        }
        if (self::ready()) {
            $out['locations'] = null;
            if (array_key_exists('locations', $input)) {
                $wanted = self::split($input['locations'], 'all locations');
                $known = self::locationOptions()($e);
                $map = [];
                foreach ($known as $k) {
                    $map[mb_strtolower($k)] = $k;
                }
                $missing = array_filter($wanted, fn ($w) => ! isset($map[mb_strtolower($w)]));
                if ($missing) {
                    throw ValidationException::withMessages(['locations' => 'Unknown location: ' . implode(', ', $missing) . '. Locations are the cities of your branches.']);
                }
                $out['locations'] = array_values(array_unique(array_map(fn ($w) => $map[mb_strtolower($w)], $wanted)));
            }
        }

        // contradictions: a picked branch outside the picked legal entities / locations
        $branches = $out['branch'] ?? ($id ? DB::table('holiday_branch')->where('holiday_id', $id)->pluck('branch_id')->map(fn ($v) => (int) $v)->all() : []);
        if ($branches && self::ready()) {
            $entities = $out['legalEntities'] ?? ($id ? DB::table('holiday_legal_entity')->where('holiday_id', $id)->pluck('legal_entity_id')->map(fn ($v) => (int) $v)->all() : []);
            $locations = $out['locations'] ?? ($id ? DB::table('holiday_location')->where('holiday_id', $id)->pluck('location')->all() : []);
            $rows = DB::table('branches')->whereIn('id', $branches)->get(['id', 'name', 'legal_entity_id', 'city']);
            foreach ($rows as $b) {
                if ($entities && $b->legal_entity_id && ! in_array((int) $b->legal_entity_id, $entities, true)) {
                    throw ValidationException::withMessages(['branch' => "Branch {$b->name} belongs to another legal entity than the ones selected."]);
                }
                if ($locations && ! in_array(mb_strtolower(trim((string) $b->city)), array_map('mb_strtolower', $locations), true)) {
                    throw ValidationException::withMessages(['branch' => "Branch {$b->name} is not in the selected locations."]);
                }
            }
        }

        return $out;
    }

    /** @return int[]|null */
    private static function resolve(array $input, string $key, string $table, string $label, ModuleEngine $e): ?array
    {
        if (! array_key_exists($key, $input)) {
            return null;
        }
        $names = self::split($input[$key], 'all ' . ($key === 'branch' ? 'branches' : $label . 's'));
        if (! $names) {
            return [];
        }
        $q = DB::table("{$table} as r");
        $e->applyTenantScope($q, $table, 'r');
        $found = $q->whereIn(DB::raw('lower(r.name)'), array_map('mb_strtolower', $names))->get(['r.id', 'r.name']);
        $known = $found->map(fn ($r) => mb_strtolower($r->name))->all();
        $missing = array_filter($names, fn ($n) => ! in_array(mb_strtolower($n), $known, true));
        if ($missing) {
            throw ValidationException::withMessages([$key => "Unknown {$label}: " . implode(', ', $missing) . '.']);
        }

        return $found->pluck('id')->map(fn ($v) => (int) $v)->unique()->values()->all();
    }

    /** "A, B" → ['A','B']; '' or the "All …" label → [] */
    private static function split(mixed $value, string $allLabel): array
    {
        $value = is_array($value) ? implode(',', $value) : (string) $value;
        if (F::normalize($value) === $allLabel) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), 'strlen')));
    }

    private static function labels(string $table): \Closure
    {
        return function (ModuleEngine $e) use ($table) {
            $q = DB::table("{$table} as r");
            $e->applyTenantScope($q, $table, 'r');

            return $q->orderBy('r.name')->limit(500)->pluck('r.name')->filter()->unique()->values()->all();
        };
    }

    /** Locations = the distinct cities of the company's branches. */
    private static function locationOptions(): \Closure
    {
        return function (ModuleEngine $e) {
            $q = DB::table('branches as r');
            $e->applyTenantScope($q, 'branches', 'r');
            $seen = [];
            foreach ($q->whereNotNull('r.city')->orderBy('r.city')->pluck('r.city') as $city) {
                $city = trim((string) $city);
                $key = mb_strtolower($city);
                // the same city typed differently ("Mumbai", " mumbai "): prefer a capitalised spelling
                if ($city !== '' && (! isset($seen[$key]) || ($seen[$key] === $key && $city !== $key))) {
                    $seen[$key] = $city;
                }
            }

            return array_values($seen);
        };
    }

    private static function daySql(): string
    {
        return DB::getDriverName() === 'mysql'
            ? "concat(dayname(t.start_date), case when t.end_date is not null and t.end_date <> t.start_date then concat(' – ', dayname(t.end_date)) else '' end)"
            : "trim(to_char(t.start_date, 'FMDay')) || case when t.end_date is not null and t.end_date <> t.start_date then ' – ' || trim(to_char(t.end_date, 'FMDay')) else '' end";
    }

    /** one-line summary for the table: "All employees" or "Branches: A, B · Locations: Pune" */
    private static function appliesToSql(): string
    {
        $part = fn (string $label, string $sql) => "(select '{$label}: ' || string_agg(x, ', ' order by x) from ({$sql}) s(x) having count(*) > 0)";
        $parts = [
            $part('Legal entities', 'select m.name from holiday_legal_entity p join legal_entities m on m.id = p.legal_entity_id where p.holiday_id = t.id'),
            $part('Business units', 'select m.name from holiday_business_unit p join business_units m on m.id = p.business_unit_id where p.holiday_id = t.id'),
            $part('Branches', 'select m.name from holiday_branch p join branches m on m.id = p.branch_id where p.holiday_id = t.id'),
            $part('Locations', 'select p.location from holiday_location p where p.holiday_id = t.id'),
        ];

        return "coalesce(nullif(concat_ws(' · ', " . implode(', ', $parts) . "), ''), 'All employees')";
    }

    // ------------------------------------------------------------------ who gets which holiday

    /**
     * Holidays that apply to this employee between two dates (inclusive).
     *
     * @return array<string, string> Y-m-d => holiday name
     */
    public static function forUser(int $userId, string $start, string $end, bool $includeOptional = false): array
    {
        $out = [];
        foreach (self::applicable($userId, $start, $end, $includeOptional) as $h) {
            $from = max(substr((string) $h->start_date, 0, 10), $start);
            $to = min(substr((string) ($h->end_date ?? $h->start_date), 0, 10), $end);
            for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) {
                $out[date('Y-m-d', $d)] ??= $h->name;
            }
        }

        return $out;
    }

    /**
     * The holiday rows (id, name, start_date, end_date, category) that apply to this employee and
     * overlap the dates.
     *
     * @return array<int, object>
     */
    public static function applicable(int $userId, string $start, string $end, bool $includeOptional = false): array
    {
        $company = Attendance::companyOf($userId);
        $owners = DB::table('users')->where('id', $company)->orWhere('created_by', $company)->pluck('id');
        $rows = DB::table('holidays')->whereIn('created_by', $owners)
            ->where('start_date', '<=', $end)
            ->whereRaw('coalesce(end_date, start_date) >= ?', [$start])
            ->orderBy('start_date')->get(['id', 'name', 'start_date', 'end_date', 'category']);
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('id')->all();
        $me = DB::table('employees as e')->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')->where('e.user_id', $userId)
            ->first(['e.branch_id', 'e.business_unit_id', 'b.legal_entity_id', 'b.city']);
        $maps = ['branch' => self::pivot('holiday_branch', 'branch_id', $ids)];
        if (self::ready()) {
            $maps['legalEntities'] = self::pivot('holiday_legal_entity', 'legal_entity_id', $ids);
            $maps['businessUnits'] = self::pivot('holiday_business_unit', 'business_unit_id', $ids);
            $maps['locations'] = [];
            foreach (DB::table('holiday_location')->whereIn('holiday_id', $ids)->get(['holiday_id', 'location']) as $p) {
                $maps['locations'][(int) $p->holiday_id][] = mb_strtolower(trim($p->location));
            }
        }
        $mine = [
            'branch' => $me->branch_id ?? null, 'legalEntities' => $me->legal_entity_id ?? null,
            'businessUnits' => $me->business_unit_id ?? null, 'locations' => isset($me->city) ? mb_strtolower(trim((string) $me->city)) : null,
        ];

        $out = [];
        foreach ($rows as $h) {
            if (! $includeOptional && strcasecmp((string) $h->category, 'optional') === 0) {
                continue;
            }
            foreach ($maps as $key => $map) {
                $limit = $map[(int) $h->id] ?? [];
                if ($limit && ! in_array(is_numeric($mine[$key]) ? (int) $mine[$key] : $mine[$key], $limit, true)) {
                    continue 2;
                }
            }
            $out[] = $h;
        }

        return $out;
    }

    /** @return array<int, int[]> holiday id => referenced ids */
    private static function pivot(string $table, string $col, array $ids): array
    {
        $map = [];
        foreach (DB::table($table)->whereIn('holiday_id', $ids)->get(['holiday_id', $col]) as $p) {
            $map[(int) $p->holiday_id][] = (int) $p->{$col};
        }

        return $map;
    }
}
