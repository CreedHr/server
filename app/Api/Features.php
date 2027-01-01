<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Feature enable / disable (Phase 2, client sheet "G. System Configuration › Feature Enable/Disable").
 *
 * Three layers decide whether a feature is on for a company, strongest first:
 *   1. plan          plans.modules (SaaS) — which module groups the company pays for
 *   2. platform      the super admin's Companies → Module switches (users.feature_overrides,
 *                    Tenants): give groups beyond the plan, or switch groups off
 *   3. company       the company's own Settings → Features (users.feature_switches, this class):
 *                    switch whole groups or single modules OFF, at any time, within what 1 + 2 allow
 * A company can only narrow what it has; it can never switch on what the plan / platform closed.
 *
 * Enforcement: ModuleEngine::allows() (via Billing::planAllows → switchedOff), the `feature:<group>`
 * route middleware on the dedicated endpoints (FeatureEnabled), calendar events, the clock card
 * (pages.clock) and the `features` map in GET /modules that the SPA uses for dashboard widgets.
 */
class Features
{
    /** People & organization modules a company may switch off one by one (the rest of "core" stays on). */
    public const OPTIONAL_CORE = [
        'announcements', 'awards', 'promotions', 'warnings', 'complaints', 'transfers', 'resignations', 'terminations',
        'employeeContracts', 'contractRenewals', 'employeeSkills', 'jobChanges', 'confirmationReviews', 'separations',
        'employeeDocuments', 'letters', 'documentAcknowledgments', 'onboarding',
    ];

    private static ?bool $ready = null;

    /** @var array<int, array{groups_off:string[], modules_off:string[]}> */
    private static array $cache = [];

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasColumn('users', 'feature_switches');
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** The company's own switches. */
    public static function switches(int $companyId): array
    {
        if (! self::ready()) {
            return ['groups_off' => [], 'modules_off' => []];
        }
        if (! isset(self::$cache[$companyId])) {
            $raw = DB::table('users')->where('id', $companyId)->value('feature_switches');
            $data = $raw ? json_decode((string) $raw, true) : [];
            self::$cache[$companyId] = [
                'groups_off' => array_values(array_intersect((array) ($data['groups_off'] ?? []), array_keys(Billing::MODULE_GROUPS))),
                'modules_off' => array_values(array_filter((array) ($data['modules_off'] ?? []), 'is_string')),
            ];
        }

        return self::$cache[$companyId];
    }

    /** Has the company itself switched this module (or its whole group) off? */
    public static function switchedOff(int $companyId, string $moduleKey): bool
    {
        $s = self::switches($companyId);
        if (in_array($moduleKey, $s['modules_off'], true)) {
            return true;
        }
        $group = Billing::MODULE_GROUP_OF[$moduleKey] ?? null;

        return $group !== null && in_array($group, $s['groups_off'], true);
    }

    /** Does the plan + platform layer give the company this group? (SaaS only; otherwise yes.) */
    public static function available(int $companyId, string $group): bool
    {
        if ($group === 'core' || ! isSaas()) {
            return true;
        }
        $modules = Billing::planModules($companyId);

        return $modules === null || in_array($group, $modules, true);
    }

    /** Is a whole group on for the company (all three layers)? Used by the `feature:` middleware. */
    public static function groupEnabled(?int $companyId, string $group): bool
    {
        if ($companyId === null) {
            return true;
        }

        return self::available($companyId, $group) && ! in_array($group, self::switches($companyId)['groups_off'], true);
    }

    /** group => on/off for the caller's company (GET /modules → features; drives dashboard widgets). */
    public static function map(?int $companyId): array
    {
        $out = [];
        foreach (array_keys(Billing::MODULE_GROUPS) as $group) {
            $out[$group] = self::groupEnabled($companyId, $group);
        }

        return $out;
    }

    /** Modules of a group that a company can switch individually. */
    public static function modulesOf(string $group): array
    {
        $keys = $group === 'core'
            ? self::OPTIONAL_CORE
            : array_keys(array_filter(Billing::MODULE_GROUP_OF, fn ($g) => $g === $group));
        $out = [];
        foreach ($keys as $key) {
            $def = ModuleRegistry::get($key);
            if ($def && empty($def['platform'])) {
                $out[$key] = (string) $def['title'];
            }
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /** Settings → Features: every group with its state and modules. */
    public static function catalogue(int $companyId): array
    {
        $switches = self::switches($companyId);
        $platformOff = Tenants::ready()
            ? Tenants::overrides(DB::table('users')->where('id', $companyId)->first(['id', 'feature_overrides']))['off']
            : [];
        $groups = [];
        foreach (Billing::MODULE_GROUPS as $key => $label) {
            $available = self::available($companyId, $key);
            $groupOn = $available && ! in_array($key, $switches['groups_off'], true);
            $modules = [];
            foreach (self::modulesOf($key) as $mKey => $title) {
                $modules[] = ['key' => $mKey, 'title' => $title, 'enabled' => $groupOn && ! in_array($mKey, $switches['modules_off'], true)];
            }
            $groups[] = [
                'key' => $key,
                'label' => $label,
                'core' => $key === 'core',
                'available' => $available,
                // why a group can't be switched on here
                'reason' => $available ? null : (in_array($key, $platformOff, true) ? 'platform' : 'plan'),
                'enabled' => $groupOn,
                'modules' => $modules,
            ];
        }

        return $groups;
    }

    /**
     * Save the company's switches. $groupsOff / $modulesOff are keys (or group labels / module titles).
     *
     * @return array{groups_off:string[], modules_off:string[]}
     */
    public static function save(int $companyId, array $groupsOff, array $modulesOff, ?User $actor = null): array
    {
        $groupKeys = [];
        foreach ($groupsOff as $g) {
            $g = trim((string) $g);
            $key = array_key_exists($g, Billing::MODULE_GROUPS) ? $g : array_search($g, Billing::MODULE_GROUPS, true);
            if ($key === false || $key === null) {
                throw ValidationException::withMessages(['groupsOff' => "Unknown feature '{$g}'."]);
            }
            if ($key === 'core') {
                throw ValidationException::withMessages(['groupsOff' => 'People & organization is the base of the HRMS and cannot be switched off. Switch off its optional modules instead.']);
            }
            $groupKeys[] = $key;
        }
        $switchable = [];
        foreach (array_keys(Billing::MODULE_GROUPS) as $g) {
            $switchable += self::modulesOf($g);
        }
        $moduleKeys = [];
        foreach ($modulesOff as $m) {
            $m = trim((string) $m);
            $key = isset($switchable[$m]) ? $m : array_search(mb_strtolower($m), array_map('mb_strtolower', $switchable), true);
            if ($key === false || $key === null) {
                throw ValidationException::withMessages(['modulesOff' => "'{$m}' cannot be switched on or off."]);
            }
            $moduleKeys[] = $key;
        }
        $groupKeys = array_values(array_unique($groupKeys));
        sort($groupKeys);
        $moduleKeys = array_values(array_unique($moduleKeys));
        sort($moduleKeys);

        $before = self::switches($companyId);
        $value = ($groupKeys || $moduleKeys) ? json_encode(['groups_off' => $groupKeys, 'modules_off' => $moduleKeys]) : null;
        DB::table('users')->where('id', $companyId)->update(['feature_switches' => $value, 'updated_at' => now()]);
        self::flush();
        Billing::flush();

        $label = function (array $groups, array $modules) use ($switchable): string {
            $names = array_merge(array_map(fn ($k) => Billing::MODULE_GROUPS[$k], $groups), array_map(fn ($k) => $switchable[$k] ?? $k, $modules));

            return $names ? implode(', ', $names) : 'nothing';
        };
        AuditLog::record('features_changed', 'features', $companyId,
            'Feature switches changed. Off now: ' . $label($groupKeys, $moduleKeys),
            ['off' => [$label($before['groups_off'], $before['modules_off']), $label($groupKeys, $moduleKeys)]],
            $actor, $companyId);

        return ['groups_off' => $groupKeys, 'modules_off' => $moduleKeys];
    }
}
