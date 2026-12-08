<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;

/**
 * Indian statutory rules, stored per company in `statutory_rules` and editable there. The defaults
 * below only seed a company's rules the first time payroll needs them (rates as notified for
 * FY 2025-26 / 2026-27; companies must keep them current when the government revises them).
 *
 *   payroll   period basis, LOP for unmarked days, maker-checker, variance threshold, overtime
 *   pf        EPF / EPS / EDLI / admin rates, wage ceiling
 *   esic      contribution rates, wage limit (contribution periods Apr–Sep, Oct–Mar)
 *   pt        professional tax slabs per state (February amount, half-yearly states, women exemption)
 *   lwf       labour welfare fund per state (deduction months, employee / employer amounts)
 *   tax_new   new regime (section 115BAC): slabs, standard deduction, 87A rebate with marginal relief, surcharge, cess
 *   tax_old   old regime: slabs (senior / very senior), deductions with caps, HRA exemption
 */
class Statutory
{
    public const DEFAULTS = [
        'payroll' => ['label' => 'Payroll settings', 'config' => [
            'period_basis' => 'calendar',          // calendar | fixed30 | working
            'unmarked_as_lop' => true,
            'maker_checker' => true,
            'variance_threshold' => 20,
            'ot_enabled' => false, 'ot_multiplier' => 2, 'ot_base_codes' => 'BASIC,DA', 'ot_divisor_days' => 26, 'ot_hours_per_day' => 8,
        ]],
        'pf' => ['label' => 'Provident Fund (EPF & MP Act)', 'config' => [
            'enabled' => true, 'employee_rate' => 12, 'employer_rate' => 12, 'eps_rate' => 8.33, 'wage_ceiling' => 15000,
            'restrict_to_ceiling' => true, 'edli_rate' => 0.5, 'admin_rate' => 0.5, 'eps_age_limit' => 58,
        ]],
        'esic' => ['label' => 'Employees\' State Insurance', 'config' => [
            'enabled' => true, 'employee_rate' => 0.75, 'employer_rate' => 3.25, 'wage_limit' => 21000, 'disabled_wage_limit' => 25000,
        ]],
        'tax_new' => ['label' => 'Income tax — new regime', 'config' => [
            'standard_deduction' => 75000, 'rebate_limit' => 1200000, 'rebate_max' => 60000, 'marginal_relief' => true, 'cess' => 4,
            'surcharge' => '5000000:10, 10000000:15, 20000000:25',
            'slabs' => [['upto' => 400000, 'rate' => 0], ['upto' => 800000, 'rate' => 5], ['upto' => 1200000, 'rate' => 10], ['upto' => 1600000, 'rate' => 15],
                ['upto' => 2000000, 'rate' => 20], ['upto' => 2400000, 'rate' => 25], ['upto' => null, 'rate' => 30]],
        ]],
        'tax_old' => ['label' => 'Income tax — old regime', 'config' => [
            'standard_deduction' => 50000, 'rebate_limit' => 500000, 'rebate_max' => 12500, 'marginal_relief' => false, 'cess' => 4,
            'surcharge' => '5000000:10, 10000000:15, 20000000:25, 50000000:37',
            'senior_exemption' => 300000, 'very_senior_exemption' => 500000,
            'cap_80C' => 150000, 'cap_80CCD1B' => 50000, 'cap_80D' => 25000, 'cap_80D_parents' => 50000, 'cap_24B' => 200000,
            'cap_80TTA' => 10000, 'cap_80E' => 0, 'cap_80G' => 0, 'cap_other' => 0,
            'slabs' => [['upto' => 250000, 'rate' => 0], ['upto' => 500000, 'rate' => 5], ['upto' => 1000000, 'rate' => 20], ['upto' => null, 'rate' => 30]],
        ]],
    ];

    /** Professional tax (monthly unless deduct_months is set). */
    public const PT = [
        'Maharashtra' => ['female_exempt_upto' => 25000, 'february_amount' => 300,
            'slabs' => [['upto' => 7500, 'amount' => 0], ['upto' => 10000, 'amount' => 175], ['upto' => null, 'amount' => 200]]],
        'Karnataka' => ['february_amount' => 300, 'slabs' => [['upto' => 24999, 'amount' => 0], ['upto' => null, 'amount' => 200]]],
        'West Bengal' => ['slabs' => [['upto' => 10000, 'amount' => 0], ['upto' => 15000, 'amount' => 110], ['upto' => 25000, 'amount' => 130],
            ['upto' => 40000, 'amount' => 150], ['upto' => null, 'amount' => 200]]],
        'Gujarat' => ['slabs' => [['upto' => 11999, 'amount' => 0], ['upto' => null, 'amount' => 200]]],
        'Telangana' => ['slabs' => [['upto' => 15000, 'amount' => 0], ['upto' => 20000, 'amount' => 150], ['upto' => null, 'amount' => 200]]],
        'Andhra Pradesh' => ['slabs' => [['upto' => 15000, 'amount' => 0], ['upto' => 20000, 'amount' => 150], ['upto' => null, 'amount' => 200]]],
        'Madhya Pradesh' => ['february_amount' => 212, 'slabs' => [['upto' => 18750, 'amount' => 0], ['upto' => 25000, 'amount' => 125],
            ['upto' => 33333, 'amount' => 167], ['upto' => null, 'amount' => 208]]],
        'Tamil Nadu' => ['deduct_months' => [9, 3], 'basis_months' => 6, 'slabs' => [['upto' => 21000, 'amount' => 0], ['upto' => 30000, 'amount' => 180],
            ['upto' => 45000, 'amount' => 425], ['upto' => 60000, 'amount' => 930], ['upto' => 75000, 'amount' => 1025], ['upto' => null, 'amount' => 1250]]],
    ];

    /** Labour welfare fund. */
    public const LWF = [
        'Maharashtra' => ['months' => [6, 12], 'employee' => 25, 'employer' => 75],
        'Karnataka' => ['months' => [1], 'employee' => 50, 'employer' => 100],
        'Tamil Nadu' => ['months' => [1], 'employee' => 20, 'employer' => 40],
        'Gujarat' => ['months' => [6, 12], 'employee' => 6, 'employer' => 12],
        'West Bengal' => ['months' => [6, 12], 'employee' => 3, 'employer' => 15],
        'Telangana' => ['months' => [1], 'employee' => 2, 'employer' => 5],
        'Andhra Pradesh' => ['months' => [1], 'employee' => 30, 'employer' => 70],
        'Madhya Pradesh' => ['months' => [6, 12], 'employee' => 10, 'employer' => 30],
    ];

    /** Old-regime deduction sections an employee can declare. */
    public const SECTIONS = [
        '80C' => 'Section 80C (PPF, ELSS, LIC, tuition fees, home loan principal…)',
        '80CCD1B' => 'Section 80CCD(1B) — additional NPS',
        '80D' => 'Section 80D — health insurance (self & family)',
        '80D_parents' => 'Section 80D — health insurance (parents)',
        '24B' => 'Section 24(b) — home loan interest',
        '80E' => 'Section 80E — education loan interest',
        '80G' => 'Section 80G — donations (eligible amount)',
        '80TTA' => 'Section 80TTA — savings interest',
        'other' => 'Other eligible deductions',
    ];

    private static array $cache = [];

    // ================================================================== rule storage

    /** Seed a company's rules from the defaults (once). */
    public static function seed(int $companyId): void
    {
        if (DB::table('statutory_rules')->where('company_id', $companyId)->exists()) {
            return;
        }
        $now = now();
        $rows = [];
        foreach (self::DEFAULTS as $kind => $d) {
            $rows[] = ['kind' => $kind, 'state' => null, 'label' => $d['label'], 'config' => json_encode($d['config'])];
        }
        foreach (self::PT as $state => $c) {
            $rows[] = ['kind' => 'pt', 'state' => $state, 'label' => "Professional tax — {$state}", 'config' => json_encode($c)];
        }
        foreach (self::LWF as $state => $c) {
            $rows[] = ['kind' => 'lwf', 'state' => $state, 'label' => "Labour welfare fund — {$state}", 'config' => json_encode($c)];
        }
        foreach ($rows as $r) {
            DB::table('statutory_rules')->insertOrIgnore($r + ['company_id' => $companyId, 'status' => 'active', 'created_by' => $companyId,
                'created_at' => $now, 'updated_at' => $now]);
        }
        unset(self::$cache[$companyId]);
    }

    /** Active config of a kind (state for pt / lwf), defaults merged in. Null when the state has none. */
    public static function rule(int $companyId, string $kind, ?string $state = null): ?array
    {
        if (! isset(self::$cache[$companyId])) {
            self::seed($companyId);
            self::$cache[$companyId] = [];
            foreach (DB::table('statutory_rules')->where('company_id', $companyId)->where('status', 'active')->get() as $r) {
                self::$cache[$companyId][$r->kind . '|' . strtolower((string) $r->state)] = json_decode($r->config, true) ?: [];
            }
        }
        $found = self::$cache[$companyId][$kind . '|' . strtolower((string) $state)] ?? null;
        if (in_array($kind, ['pt', 'lwf'], true)) {
            return $found;
        }

        return array_merge(self::DEFAULTS[$kind]['config'] ?? [], $found ?? []);
    }

    public static function flush(?int $companyId = null): void
    {
        if ($companyId === null) {
            self::$cache = [];
        } else {
            unset(self::$cache[$companyId]);
        }
    }

    // ================================================================== contributions

    /** PF on the month's PF wage. $applicable false → nothing. */
    public static function pf(array $c, float $pfWage, bool $applicable, ?int $age): array
    {
        $zero = ['wage' => 0.0, 'employee' => 0.0, 'epf' => 0.0, 'eps' => 0.0, 'edli' => 0.0, 'admin' => 0.0];
        if (empty($c['enabled']) || ! $applicable || $pfWage <= 0) {
            return $zero;
        }
        $ceiling = (float) $c['wage_ceiling'];
        $wage = ! empty($c['restrict_to_ceiling']) ? min($pfWage, $ceiling) : $pfWage;
        $capped = min($pfWage, $ceiling);
        $ee = round($wage * (float) $c['employee_rate'] / 100);
        $er = round($wage * (float) $c['employer_rate'] / 100);
        $eps = ($age !== null && $age >= (int) $c['eps_age_limit']) ? 0.0 : round($capped * (float) $c['eps_rate'] / 100);
        $eps = min($eps, $er);

        return ['wage' => round($wage, 2), 'employee' => $ee, 'epf' => $er - $eps, 'eps' => $eps,
            'edli' => round($capped * (float) $c['edli_rate'] / 100), 'admin' => round($wage * (float) $c['admin_rate'] / 100)];
    }

    /** ESIC: $fullWage decides coverage (unless already covered this contribution period); contributions on the earned wage. */
    public static function esic(array $c, float $fullWage, float $earnedWage, bool $applicable, bool $covered, bool $disabled = false): array
    {
        $limit = (float) ($disabled ? $c['disabled_wage_limit'] : $c['wage_limit']);
        if (empty($c['enabled']) || ! $applicable || $earnedWage <= 0 || (! $covered && $fullWage > $limit)) {
            return ['wage' => 0.0, 'employee' => 0.0, 'employer' => 0.0];
        }

        return ['wage' => round($earnedWage, 2), 'employee' => ceil($earnedWage * (float) $c['employee_rate'] / 100),
            'employer' => ceil($earnedWage * (float) $c['employer_rate'] / 100)];
    }

    /** Contribution period (Apr–Sep / Oct–Mar) months of a YYYY-MM period. */
    public static function esicPeriodMonths(string $period): array
    {
        [$y, $m] = array_map('intval', explode('-', $period));
        $startY = $m >= 4 ? $y : $y - 1;
        $startM = ($m >= 4 && $m <= 9) ? 4 : 10;
        if ($m <= 3) {
            $startM = 10;
        }
        $out = [];
        for ($i = 0; $i < 6; $i++) {
            $mm = $startM + $i;
            $yy = $startY + ($mm > 12 ? 1 : 0);
            $out[] = sprintf('%04d-%02d', $yy, (($mm - 1) % 12) + 1);
        }

        return $out;
    }

    public static function pt(?array $c, float $gross, int $month, ?string $gender): float
    {
        if (! $c || empty($c['slabs'])) {
            return 0.0;
        }
        if (! empty($c['deduct_months']) && ! in_array($month, array_map('intval', (array) $c['deduct_months']), true)) {
            return 0.0;
        }
        if (! empty($c['female_exempt_upto']) && strtolower((string) $gender) === 'female' && $gross <= (float) $c['female_exempt_upto']) {
            return 0.0;
        }
        $basis = $gross * max(1, (int) ($c['basis_months'] ?? 1));
        $slabs = $c['slabs'];
        foreach ($slabs as $i => $s) {
            if ($s['upto'] === null || $basis <= (float) $s['upto']) {
                $amount = (float) $s['amount'];
                if ($month === 2 && ! empty($c['february_amount']) && $i === count($slabs) - 1) {
                    $amount = (float) $c['february_amount'];
                }

                return $amount;
            }
        }

        return 0.0;
    }

    public static function lwf(?array $c, int $month): array
    {
        if (! $c || ! in_array($month, array_map('intval', (array) ($c['months'] ?? [])), true)) {
            return ['employee' => 0.0, 'employer' => 0.0];
        }

        return ['employee' => (float) ($c['employee'] ?? 0), 'employer' => (float) ($c['employer'] ?? 0)];
    }

    // ================================================================== income tax

    /** Financial year of a date / period: "2026-27". */
    public static function fy(string $date): string
    {
        $y = (int) substr($date, 0, 4);
        $m = (int) substr($date, 5, 2);
        $start = $m >= 4 ? $y : $y - 1;

        return $start . '-' . substr((string) ($start + 1), 2);
    }

    /** YYYY-MM months of a financial year, April first. */
    public static function fyMonths(string $fy): array
    {
        $start = (int) substr($fy, 0, 4);
        $out = [];
        for ($i = 0; $i < 12; $i++) {
            $m = 4 + $i;
            $out[] = sprintf('%04d-%02d', $start + ($m > 12 ? 1 : 0), (($m - 1) % 12) + 1);
        }

        return $out;
    }

    private static function surchargeTable(string $spec): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $spec))) as $pair) {
            [$above, $rate] = array_pad(array_map('trim', explode(':', $pair)), 2, 0);
            if (is_numeric($above) && is_numeric($rate)) {
                $out[] = [(float) $above, (float) $rate];
            }
        }
        usort($out, fn ($a, $b) => $a[0] <=> $b[0]);

        return $out;
    }

    /**
     * Annual tax on taxable income (after deductions).
     *
     * @return array{taxable:float,slab:float,rebate:float,surcharge:float,cess:float,total:float}
     */
    public static function annualTax(array $c, float $taxable, ?int $age = null): array
    {
        $taxable = max(0.0, round($taxable));
        $slabs = $c['slabs'] ?? [];
        $exempt = null;
        if ($age !== null && $age >= 80 && ! empty($c['very_senior_exemption'])) {
            $exempt = (float) $c['very_senior_exemption'];
        } elseif ($age !== null && $age >= 60 && ! empty($c['senior_exemption'])) {
            $exempt = (float) $c['senior_exemption'];
        }
        if ($exempt !== null && $slabs) {
            $slabs = array_values(array_filter($slabs, fn ($s) => $s['upto'] === null || (float) $s['upto'] > $exempt));
            array_unshift($slabs, ['upto' => $exempt, 'rate' => 0]);
        }
        $tax = 0.0;
        $prev = 0.0;
        foreach ($slabs as $s) {
            $top = $s['upto'] === null ? $taxable : min($taxable, (float) $s['upto']);
            if ($top > $prev) {
                $tax += ($top - $prev) * (float) $s['rate'] / 100;
            }
            if ($s['upto'] !== null && $taxable <= (float) $s['upto']) {
                break;
            }
            $prev = (float) $s['upto'];
        }
        $slab = round($tax, 2);
        $rebate = 0.0;
        $limit = (float) ($c['rebate_limit'] ?? 0);
        if ($limit > 0 && $taxable <= $limit) {
            $rebate = min($tax, (float) ($c['rebate_max'] ?? 0));
        } elseif ($limit > 0 && ! empty($c['marginal_relief']) && $tax > $taxable - $limit) {
            $rebate = $tax - ($taxable - $limit);   // tax may not exceed the income above the rebate limit
        }
        $tax -= $rebate;
        $surcharge = 0.0;
        foreach (self::surchargeTable((string) ($c['surcharge'] ?? '')) as [$above, $rate]) {
            if ($taxable > $above) {
                $surcharge = $tax * $rate / 100;
            }
        }
        $cess = ($tax + $surcharge) * (float) ($c['cess'] ?? 4) / 100;

        return ['taxable' => $taxable, 'slab' => $slab, 'rebate' => round($rebate, 2), 'surcharge' => round($surcharge, 2),
            'cess' => round($cess, 2), 'total' => round($tax + $surcharge + $cess)];
    }

    /**
     * Taxable income for a regime from annual gross (taxable earnings) and the declaration.
     *
     * @param  array{basic:float,hra:float,pt:float}  $annual  basic (+DA), HRA received and PT paid for the year
     * @return array{gross:float,standard:float,hra:float,pt:float,deductions:array,taxable:float}
     */
    public static function taxableIncome(string $regime, array $c, float $gross, array $annual, ?object $declaration): array
    {
        $standard = min($gross, (float) $c['standard_deduction']);
        $out = ['gross' => round($gross, 2), 'standard' => $standard, 'hra' => 0.0, 'pt' => 0.0, 'deductions' => [], 'taxable' => 0.0];
        if ($regime === 'old') {
            $out['pt'] = min(2500.0, (float) ($annual['pt'] ?? 0));
            $items = [];
            if ($declaration) {
                $items = json_decode((string) ($declaration->status === 'approved' && $declaration->approved_items ? $declaration->approved_items : $declaration->items), true) ?: [];
                $rent = (float) $declaration->rent_monthly * 12;
                if ($rent > 0 && ($annual['hra'] ?? 0) > 0) {
                    $basic = (float) ($annual['basic'] ?? 0);
                    $out['hra'] = max(0.0, round(min((float) $annual['hra'], $rent - 0.1 * $basic, ($declaration->metro ? 0.5 : 0.4) * $basic), 2));
                }
            }
            foreach (self::SECTIONS as $section => $label) {
                $amount = (float) ($items[$section] ?? 0);
                if ($amount <= 0) {
                    continue;
                }
                $cap = (float) ($c['cap_' . $section] ?? 0);
                $out['deductions'][$section] = $cap > 0 ? min($amount, $cap) : $amount;
            }
        }
        $out['taxable'] = max(0.0, round($gross - $standard - $out['hra'] - $out['pt'] - array_sum($out['deductions'])));

        return $out;
    }

    public static function ageAt(?string $dob, string $date): ?int
    {
        if (! $dob) {
            return null;
        }

        return (int) floor((strtotime($date) - strtotime($dob)) / (365.25 * 86400));
    }
}
