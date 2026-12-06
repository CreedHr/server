<?php

namespace App\Api;

use Illuminate\Validation\ValidationException;

/**
 * Indian states / union territories with their GST state codes, plus the statutory identifier
 * formats used by organisation setup (PAN, TAN, GSTIN, CIN, EPFO, ESIC, PIN code).
 */
class IndiaStates
{
    /** name => [GST state code, short code] */
    public const STATES = [
        'Andaman and Nicobar Islands' => ['35', 'AN'], 'Andhra Pradesh' => ['37', 'AP'], 'Arunachal Pradesh' => ['12', 'AR'],
        'Assam' => ['18', 'AS'], 'Bihar' => ['10', 'BR'], 'Chandigarh' => ['04', 'CH'], 'Chhattisgarh' => ['22', 'CG'],
        'Dadra and Nagar Haveli and Daman and Diu' => ['26', 'DD'], 'Delhi' => ['07', 'DL'], 'Goa' => ['30', 'GA'],
        'Gujarat' => ['24', 'GJ'], 'Haryana' => ['06', 'HR'], 'Himachal Pradesh' => ['02', 'HP'], 'Jammu and Kashmir' => ['01', 'JK'],
        'Jharkhand' => ['20', 'JH'], 'Karnataka' => ['29', 'KA'], 'Kerala' => ['32', 'KL'], 'Ladakh' => ['38', 'LA'],
        'Lakshadweep' => ['31', 'LD'], 'Madhya Pradesh' => ['23', 'MP'], 'Maharashtra' => ['27', 'MH'], 'Manipur' => ['14', 'MN'],
        'Meghalaya' => ['17', 'ML'], 'Mizoram' => ['15', 'MZ'], 'Nagaland' => ['13', 'NL'], 'Odisha' => ['21', 'OD'],
        'Puducherry' => ['34', 'PY'], 'Punjab' => ['03', 'PB'], 'Rajasthan' => ['08', 'RJ'], 'Sikkim' => ['11', 'SK'],
        'Tamil Nadu' => ['33', 'TN'], 'Telangana' => ['36', 'TS'], 'Tripura' => ['16', 'TR'], 'Uttar Pradesh' => ['09', 'UP'],
        'Uttarakhand' => ['05', 'UK'], 'West Bengal' => ['19', 'WB'],
    ];

    /** Statutory identifier => [regex, message] */
    public const FORMATS = [
        'pan' => ['/^[A-Z]{5}[0-9]{4}[A-Z]$/', 'PAN must look like ABCDE1234F.'],
        'tan' => ['/^[A-Z]{4}[0-9]{5}[A-Z]$/', 'TAN must look like MUMA12345B.'],
        'gstin' => ['/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', 'GSTIN must be 15 characters, like 27ABCDE1234F1Z5.'],
        'cin' => ['/^[LU][0-9]{5}[A-Z]{2}[0-9]{4}[A-Z]{3}[0-9]{6}$/', 'CIN must be 21 characters, like U72900MH2015PTC123456.'],
        'pf' => ['/^[A-Z]{5}[0-9]{7}([0-9]{3})?$/', 'EPFO establishment code must look like MHBAN0012345 (optionally with a 3-digit extension).'],
        'esic' => ['/^[0-9]{17}$/', 'ESIC code must be 17 digits.'],
        'pincode' => ['/^[1-9][0-9]{5}$/', 'PIN code must be 6 digits.'],
        'aadhaar' => ['/^[2-9][0-9]{11}$/', 'Aadhaar must be 12 digits and cannot start with 0 or 1.'],
        'uan' => ['/^[0-9]{12}$/', 'UAN must be 12 digits.'],
        'esic_ip' => ['/^[0-9]{10}$/', 'ESIC IP number must be 10 digits.'],
        'pf_member' => ['/^[A-Z]{5}[0-9]{10,17}$/', 'PF member ID must look like MHBAN00123450000012345 (slashes allowed).'],
        'ifsc' => ['/^[A-Z]{4}0[A-Z0-9]{6}$/', 'IFSC must be 11 characters, like HDFC0001234.'],
        'passport' => ['/^[A-Z][0-9]{7}$/', 'Indian passport numbers look like A1234567.'],
    ];

    /** Verhoeff checksum used by Aadhaar numbers. */
    public static function verhoeff(string $number): bool
    {
        $d = [[0, 1, 2, 3, 4, 5, 6, 7, 8, 9], [1, 2, 3, 4, 0, 6, 7, 8, 9, 5], [2, 3, 4, 0, 1, 7, 8, 9, 5, 6], [3, 4, 0, 1, 2, 8, 9, 5, 6, 7],
            [4, 0, 1, 2, 3, 9, 5, 6, 7, 8], [5, 9, 8, 7, 6, 0, 4, 3, 2, 1], [6, 5, 9, 8, 7, 1, 0, 4, 3, 2], [7, 6, 5, 9, 8, 2, 1, 0, 4, 3],
            [8, 7, 6, 5, 9, 3, 2, 1, 0, 4], [9, 8, 7, 6, 5, 4, 3, 2, 1, 0]];
        $p = [[0, 1, 2, 3, 4, 5, 6, 7, 8, 9], [1, 5, 7, 6, 2, 8, 3, 0, 9, 4], [5, 8, 0, 3, 7, 9, 6, 1, 4, 2], [8, 9, 1, 6, 0, 4, 3, 5, 2, 7],
            [9, 4, 5, 3, 1, 2, 6, 8, 7, 0], [4, 2, 8, 6, 5, 7, 3, 9, 0, 1], [2, 7, 9, 3, 8, 0, 6, 4, 1, 5], [7, 0, 4, 6, 9, 1, 3, 2, 5, 8]];
        $c = 0;
        foreach (array_reverse(str_split($number)) as $i => $digit) {
            $c = $d[$c][$p[$i % 8][(int) $digit]];
        }

        return $c === 0;
    }

    public static function names(): array
    {
        return array_keys(self::STATES);
    }

    /** "maharashtra" / "MH" / "27" → "Maharashtra"; null when unknown. */
    public static function match(string $value): ?string
    {
        $needle = strtolower(trim($value));
        foreach (self::STATES as $name => [$gst, $short]) {
            if ($needle === strtolower($name) || $needle === strtolower($short) || $needle === $gst) {
                return $name;
            }
        }

        return null;
    }

    public static function gstCode(string $state): ?string
    {
        return self::STATES[$state][0] ?? null;
    }

    /** Normalise (upper-case, no spaces) and validate a statutory identifier; null when blank. */
    public static function identifier(string $type, mixed $value, string $key): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $clean = strtoupper(preg_replace('/\s+/', '', (string) $value));
        [$regex, $message] = self::FORMATS[$type];
        if (! preg_match($regex, $clean)) {
            throw ValidationException::withMessages([$key => $message]);
        }

        return $clean;
    }

    /** State label from the form → canonical name; legacy free-text values are rejected with the list. */
    public static function state(mixed $value, string $key): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $name = self::match((string) $value);
        if ($name === null) {
            throw ValidationException::withMessages([$key => "'{$value}' is not an Indian state or union territory."]);
        }

        return $name;
    }
}
