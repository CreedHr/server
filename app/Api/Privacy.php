<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Privacy (DPDP Act 2023) and data governance — requirements Sections L and N.
 *
 *  - privacy notice (versioned, per company) + each person's acknowledgement and optional consents
 *  - retention schedule: opt-in rules with legal minimums, preview, daily run, run log
 *  - "download my data" for every employee
 *  - data-quality score of the employee master (completeness, formats, duplicates)
 *  - data inventory / record of processing, generated from the company's own setup
 *
 * Data-principal requests (access, correction, erasure, grievance) are the `privacyRequests` module.
 */
class Privacy
{
    /** rule => [label, what happens, action, default months, legal minimum months, help] */
    public const RULES = [
        'auditLogs' => ['Activity (audit) logs', 'Delete audit-log entries older than the period.', 'deleted', 36, 12,
            'Keep at least a year for investigations. Logins, changes and approvals are in here.'],
        'devicePunches' => ['Raw machine punches', 'Delete raw biometric / app punch records older than the period. Daily attendance stays.', 'deleted', 24, 12,
            'The daily attendance records built from the punches are kept.'],
        'rejectedCandidates' => ['Rejected candidates', 'Anonymise rejected candidates (name, email, phone, CV, salary) after the period.', 'anonymised', 12, 6,
            'Their purpose (this hiring) is over. Counts for recruitment reports stay.'],
        'exEmployees' => ['Ex-employees\' personal details', 'Clear contact, address, emergency, medical, passport and family details of people who left before the period.', 'anonymised', 24, 12,
            'Name, employee ID, PAN, UAN / ESIC, bank details and pay records are kept: payroll, PF and tax law require them for years.'],
    ];

    public const REQUEST_TYPES = ['access' => 'Access to my data', 'correction' => 'Correct my data', 'erasure' => 'Erase my data',
        'grievance' => 'Grievance', 'nomination' => 'Nominate a person'];

    public const DEFAULT_CONSENTS = [
        ['key' => 'directory', 'label' => 'Show my photo, birthday and work anniversary to colleagues'],
        ['key' => 'whatsapp', 'label' => 'Send me HR updates on WhatsApp / SMS'],
    ];

    // ------------------------------------------------------------------ settings

    private static function setting(int $companyId, string $key, $default = null)
    {
        $v = DB::table('settings')->where('user_id', $companyId)->where('key', $key)->value('value');

        return $v === null ? $default : (json_decode((string) $v, true) ?? $default);
    }

    private static function put(int $companyId, string $key, $value): void
    {
        DB::table('settings')->updateOrInsert(['user_id' => $companyId, 'key' => $key], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);
    }

    public static function defaultNotice(string $company): string
    {
        return "Privacy notice — {$company}\n\n"
            . "1. What we collect: your identity and contact details, employment details, attendance and leave, salary and bank details, statutory numbers (PAN, Aadhaar, UAN, ESIC), documents you upload, and device location when you clock in from the app.\n"
            . "2. Why: to employ you and pay you, to meet our obligations under Indian labour, PF, ESI, tax and other laws, and to run HR processes such as leave, attendance, appraisals and travel.\n"
            . "3. Who sees it: HR and your managers, each only as far as their role needs, and service providers who run payroll, banking and statutory filings for us.\n"
            . "4. How long: while you work with us and afterwards for as long as the law requires. Personal details that are no longer needed are erased on schedule.\n"
            . "5. Your rights under the Digital Personal Data Protection Act, 2023: to access a summary of your data, to correct or update it, to ask for erasure of data we no longer need, to nominate a person, and to raise a grievance. Use 'My privacy' in the app.\n"
            . "6. Contact: HR / the Grievance Officer of {$company}.";
    }

    /** @return array{version: int, text: string, publishedAt: ?string, consents: array} */
    public static function notice(int $companyId): array
    {
        $n = self::setting($companyId, 'privacy_notice');
        $company = (string) DB::table('users')->where('id', $companyId)->value('name');

        return [
            'version' => (int) ($n['version'] ?? 0),
            'text' => (string) ($n['text'] ?? self::defaultNotice($company)),
            'publishedAt' => $n['publishedAt'] ?? null,
            'consents' => $n['consents'] ?? self::DEFAULT_CONSENTS,
            'requestDays' => (int) ($n['requestDays'] ?? 30),
        ];
    }

    /** Publishing a changed text raises the version: everyone is asked to acknowledge it again. */
    public static function publishNotice(int $companyId, string $text, array $consents, int $requestDays, User $by): array
    {
        $text = trim($text);
        if (mb_strlen($text) < 50) {
            throw ValidationException::withMessages(['text' => 'Write the full notice (at least a few sentences).']);
        }
        if ($requestDays < 1 || $requestDays > 90) {
            throw ValidationException::withMessages(['requestDays' => 'Choose between 1 and 90 days.']);
        }
        $clean = [];
        foreach ($consents as $c) {
            $label = trim((string) ($c['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $key = preg_replace('/[^a-z0-9]+/', '_', strtolower((string) ($c['key'] ?? '') ?: $label));
            $clean[] = ['key' => trim(substr($key, 0, 40), '_'), 'label' => mb_substr($label, 0, 200)];
        }
        $old = self::notice($companyId);
        $changed = $old['version'] === 0 || $old['text'] !== $text || $old['consents'] !== $clean;
        $version = $changed ? $old['version'] + 1 : $old['version'];
        self::put($companyId, 'privacy_notice', ['version' => $version, 'text' => $text, 'consents' => $clean, 'requestDays' => $requestDays,
            'publishedAt' => $changed ? now()->toIso8601String() : $old['publishedAt']]);
        AuditLog::record('privacy_notice', 'privacy', $version, $changed ? "Privacy notice version {$version} published" : 'Privacy settings saved', [], $by, $companyId);

        return self::notice($companyId);
    }

    /** The person's latest acknowledgement and choices. */
    public static function consentOf(int $companyId, int $userId): ?object
    {
        return DB::table('privacy_consents')->where('company_id', $companyId)->where('user_id', $userId)->orderByDesc('id')->first();
    }

    public static function accept(int $companyId, User $user, array $choices, ?string $ip): void
    {
        $n = self::notice($companyId);
        if ($n['version'] === 0) {
            throw ValidationException::withMessages(['_' => 'Your company has not published a privacy notice yet.']);
        }
        $allowed = array_column($n['consents'], 'key');
        $clean = [];
        foreach ($allowed as $k) {
            $clean[$k] = filter_var($choices[$k] ?? false, FILTER_VALIDATE_BOOLEAN);
        }
        DB::table('privacy_consents')->insert(['company_id' => $companyId, 'user_id' => $user->id, 'notice_version' => $n['version'],
            'choices' => json_encode($clean), 'ip' => $ip ? mb_substr($ip, 0, 64) : null, 'accepted_at' => now()]);
        AuditLog::record('privacy_consent', 'privacy', $user->id, "Privacy notice v{$n['version']} acknowledged", array_map(fn ($v) => [null, $v ? 'Yes' : 'No'], $clean), $user, $companyId);
    }

    /** Everyone in scope with their acknowledgement status. */
    public static function consentReport(ApiContext $ctx): array
    {
        $n = self::notice($ctx->companyId);
        $ids = Attendance::scopeUsers($ctx);
        $latest = DB::table('privacy_consents')->whereIn('user_id', $ids ?: [0])->where('company_id', $ctx->companyId)
            ->orderBy('id')->get()->keyBy('user_id');
        $people = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('u.id', $ids ?: [0])
            ->leftJoin('departments as d', 'd.id', '=', 'e.department_id')->orderBy('u.name')->get(['u.id', 'u.name', 'e.employee_id', 'd.name as department']);
        $rows = $people->map(function ($p) use ($latest, $n) {
            $c = $latest[$p->id] ?? null;
            $state = ! $c ? 'pending' : ((int) $c->notice_version === $n['version'] ? 'current' : 'outdated');

            return ['code' => $p->employee_id, 'name' => $p->name, 'department' => $p->department, 'status' => $state,
                'version' => $c ? (int) $c->notice_version : null, 'acceptedAt' => $c->accepted_at ?? null, 'choices' => $c ? json_decode((string) $c->choices, true) : null];
        })->all();

        return ['notice' => $n, 'total' => count($rows), 'current' => count(array_filter($rows, fn ($r) => $r['status'] === 'current')), 'rows' => $rows];
    }

    // ------------------------------------------------------------------ retention

    public static function rules(int $companyId): array
    {
        $saved = self::setting($companyId, 'privacy_retention', []);
        $out = [];
        foreach (self::RULES as $key => [$label, $what, $action, $default, $min, $help]) {
            $s = $saved[$key] ?? [];
            $out[] = ['key' => $key, 'label' => $label, 'what' => $what, 'action' => $action, 'help' => $help, 'minimum' => $min,
                'enabled' => (bool) ($s['enabled'] ?? false), 'months' => (int) ($s['months'] ?? $default),
                'lastRun' => DB::table('retention_runs')->where('company_id', $companyId)->where('rule', $key)->orderByDesc('id')->first(['affected', 'created_at', 'triggered_by'])];
        }

        return $out;
    }

    public static function saveRules(int $companyId, array $input, User $by): array
    {
        $out = [];
        foreach (self::RULES as $key => [$label, , , $default, $min]) {
            $r = $input[$key] ?? [];
            $months = (int) ($r['months'] ?? $default);
            if ($months < $min || $months > 240) {
                throw ValidationException::withMessages([$key => "{$label}: keep at least {$min} months (and at most 240)."]);
            }
            $out[$key] = ['enabled' => filter_var($r['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN), 'months' => $months];
        }
        self::put($companyId, 'privacy_retention', $out);
        AuditLog::record('retention_schedule', 'privacy', null, 'Retention schedule saved: ' . implode(', ', array_map(fn ($k, $v) => self::RULES[$k][0] . ($v['enabled'] ? " {$v['months']} months" : ' off'), array_keys($out), $out)), [], $by, $companyId);

        return self::rules($companyId);
    }

    /** Query for the rows a rule affects in one company (before $cutoff). */
    private static function target(string $rule, int $companyId, string $cutoff)
    {
        $ids = Tenants::userIds($companyId);

        return match ($rule) {
            'auditLogs' => DB::table('audit_logs')->where('company_id', $companyId)->where('created_at', '<', $cutoff)
                ->whereNotIn('event', ['privacy_consent', 'retention_run', 'privacy_notice']),   // proof of consent / of the runs themselves is kept
            'devicePunches' => Schema::hasTable('attendance_punches')
                ? DB::table('attendance_punches')->where(fn ($q) => $q->where('company_id', $companyId)->orWhereIn('employee_id', $ids))->where('punched_at', '<', $cutoff)
                : null,
            'rejectedCandidates' => DB::table('candidates')->where(fn ($q) => $q->where('company_id', $companyId)->orWhereIn('created_by', $ids))
                ->whereIn('status', ['Rejected', 'rejected', 'Withdrawn', 'withdrawn'])->where('updated_at', '<', $cutoff)
                ->where(fn ($q) => $q->where('first_name', '!=', 'Removed')->orWhereNull('first_name')),
            'exEmployees' => Schema::hasTable('separation_cases')
                ? DB::table('employees')->whereIn('user_id', DB::table('separation_cases')->where('status', 'completed')->where('last_working_day', '<', $cutoff)->whereIn('employee_id', $ids)->pluck('employee_id'))
                    ->where(fn ($q) => $q->whereNotNull('phone')->orWhereNotNull('personal_email')->orWhereNotNull('address_line_1')->orWhereNotNull('emergency_contact_number')->orWhereNotNull('passport_number'))
                : null,
        };
    }

    private static function cutoff(int $months): string
    {
        return now()->subMonthsNoOverflow($months)->toDateTimeString();
    }

    /** How many records each enabled (or every) rule would touch now. */
    public static function preview(int $companyId): array
    {
        $out = [];
        foreach (self::rules($companyId) as $r) {
            $q = self::target($r['key'], $companyId, self::cutoff($r['months']));
            $out[$r['key']] = $q ? (clone $q)->count() : 0;
        }

        return $out;
    }

    /** Runs the enabled rules (or one rule) for a company. */
    public static function runRetention(int $companyId, ?string $only = null, string $by = 'Daily schedule'): array
    {
        $done = [];
        foreach (self::rules($companyId) as $r) {
            if (($only && $r['key'] !== $only) || (! $only && ! $r['enabled']) || ($only && ! $r['enabled'])) {
                continue;
            }
            $q = self::target($r['key'], $companyId, self::cutoff($r['months']));
            if (! $q) {
                continue;
            }
            $n = DB::transaction(fn () => match ($r['key']) {
                'auditLogs' => $q->delete() + (SchemaCache::hasTable('record_changes')   // field-level change history follows the same period
                    ? DB::table('record_changes')->where('company_id', $companyId)->where('created_at', '<', self::cutoff($r['months']))->delete() : 0),
                'devicePunches' => $q->delete(),
                'rejectedCandidates' => ChangeHistory::erase(fn () => self::anonymiseCandidates($q), 'candidates', (clone $q)->pluck('id')->all()),
                'exEmployees' => ChangeHistory::erase(fn () => self::anonymiseEmployees($q), 'employees', (clone $q)->pluck('id')->all()),
            });
            DB::table('retention_runs')->insert(['company_id' => $companyId, 'rule' => $r['key'], 'affected' => $n, 'action' => $r['action'], 'triggered_by' => $by, 'created_at' => now()]);
            if ($n) {
                AuditLog::record('retention_run', 'privacy', null, "Retention — {$r['label']}: {$n} records {$r['action']} (older than {$r['months']} months)", [], null, $companyId);
            }
            $done[$r['key']] = $n;
        }

        return $done;
    }

    private static function anonymiseCandidates($q): int
    {
        $rows = (clone $q)->get(['id', 'resume_path', 'cover_letter_path']);
        foreach ($rows as $c) {
            foreach ([$c->resume_path, $c->cover_letter_path] as $path) {
                if ($path) {
                    foreach (['public', 'local'] as $disk) {
                        try {
                            Storage::disk($disk)->delete((string) $path);
                        } catch (\Throwable) {
                        }
                    }
                }
            }
            DB::table('candidates')->where('id', $c->id)->update(self::nullable('candidates', [
                'first_name' => 'Removed', 'last_name' => 'candidate', 'email' => "removed-{$c->id}@deleted.invalid", 'phone' => null,
                'current_company' => null, 'current_position' => null, 'current_salary' => null, 'expected_salary' => null,
                'resume_path' => null, 'cover_letter_path' => null, 'skills' => null, 'education' => null, 'portfolio_url' => null,
                'linkedin_url' => null, 'parsed_resume_data' => null, 'duplicate_hash' => null, 'verification_token' => null,
            ]));
        }

        return $rows->count();
    }

    private static function anonymiseEmployees($q): int
    {
        $ids = (clone $q)->pluck('id');
        DB::table('employees')->whereIn('id', $ids)->update(self::nullable('employees', [
            'phone' => null, 'alternate_phone' => null, 'personal_email' => null, 'address_line_1' => null, 'address_line_2' => null,
            'postal_code' => null, 'permanent_address' => null, 'emergency_contact_name' => null, 'emergency_contact_relationship' => null,
            'emergency_contact_number' => null, 'medical_notes' => null, 'disability_details' => null, 'passport_number' => null,
            'passport_expiry' => null, 'visa_details' => null, 'visa_expiry' => null, 'blood_group' => null, 'marital_status' => null,
            'languages' => null, 'preferred_locations' => null, 'updated_at' => now(),
        ]));

        return $ids->count();
    }

    /** Keeps only existing columns; NOT NULL columns get an empty string instead of null. */
    private static function nullable(string $table, array $values): array
    {
        $cols = collect(DB::select('select column_name, is_nullable from information_schema.columns where table_schema = current_schema() and table_name = ?', [$table]))
            ->pluck('is_nullable', 'column_name');
        $out = [];
        foreach ($values as $k => $v) {
            if (! isset($cols[$k])) {
                continue;
            }
            $out[$k] = $v === null && $cols[$k] === 'NO' ? '' : $v;
        }

        return $out;
    }

    /** Daily job over every active company. */
    public static function runAll(): array
    {
        $out = [];
        $companies = DB::table('settings')->where('key', 'privacy_retention')->pluck('user_id');
        foreach ($companies as $cid) {
            $c = DB::table('users')->where('id', $cid)->where('type', 'company')->first();
            if ($c && Tenants::state($c) === 'active') {
                $out[(int) $cid] = self::runRetention((int) $cid);
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ my data

    /** Everything held about one person, as CSV files in a zip. */
    public static function myData(User $user, int $companyId): string
    {
        $uid = (int) $user->id;
        $sets = [
            'profile' => DB::table('users')->where('id', $uid)->get(['id', 'name', 'email', 'type', 'lang', 'created_at', 'last_login_at']),
            'employee_record' => DB::table('employees')->where('user_id', $uid)->get(),
            'attendance' => DB::table('attendance_records')->where('employee_id', $uid)->orderBy('date')->get(['date', 'clock_in', 'clock_out', 'total_hours', 'status', 'is_late', 'clock_in_location', 'clock_out_location']),
            'leave_applications' => DB::table('leave_applications')->where('employee_id', $uid)->orderBy('start_date')->get(),
            'leave_balances' => DB::table('leave_balances')->where('employee_id', $uid)->get(),
            'payslips' => DB::table('payroll_entries as e')->join('payroll_runs as r', 'r.id', '=', 'e.payroll_run_id')->where('e.employee_id', $uid)
                ->whereNotIn('r.status', ['draft', 'cancelled'])->orderBy('r.pay_period_start')
                ->get(['r.pay_period_start', 'r.pay_period_end', 'e.gross_pay', 'e.total_deductions', 'e.net_pay', 'e.paid_days']),
            'documents' => Schema::hasTable('employee_documents') ? DB::table('employee_documents')->where('employee_id', $uid)->whereNull('deleted_at')->get(['title', 'document_number', 'issue_date', 'expiry_date', 'verification_status', 'created_at']) : collect(),
            'assets' => Schema::hasTable('asset_assignments') ? DB::table('asset_assignments')->where('employee_id', $uid)->get() : collect(),
            'expense_claims' => Schema::hasTable('expense_claims') ? DB::table('expense_claims')->where('employee_id', $uid)->get() : collect(),
            'privacy_consents' => DB::table('privacy_consents')->where('user_id', $uid)->get(['notice_version', 'choices', 'accepted_at']),
            'privacy_requests' => DB::table('privacy_requests')->where('user_id', $uid)->get(['request_type', 'details', 'status', 'response', 'created_at', 'closed_at']),
            'sign_ins' => DB::table('audit_logs')->where('user_id', $uid)->whereIn('event', ['login', 'login_failed', 'logout'])->orderByDesc('id')->limit(500)->get(['event', 'ip', 'user_agent', 'created_at']),
        ];
        $secret = ['password', 'remember_token', 'google2fa_secret', 'aadhaar_hash', 'created_by', 'updated_by'];
        $tmp = tempnam(sys_get_temp_dir(), 'mydata');
        $zip = new StoredZip($tmp);
        foreach ($sets as $name => $rows) {
            if (! count($rows)) {
                continue;
            }
            $csv = fopen('php://temp', 'w+');
            fwrite($csv, "\xEF\xBB\xBF");
            $first = array_diff_key((array) $rows[0], array_flip($secret));
            fputcsv($csv, array_keys($first), ',', '"', '');
            foreach ($rows as $r) {
                fputcsv($csv, array_values(array_diff_key((array) $r, array_flip($secret))), ',', '"', '');
            }
            rewind($csv);
            $zip->add("{$name}.csv", stream_get_contents($csv));
        }
        $zip->add('README.txt', "Your personal data held by " . DB::table('users')->where('id', $companyId)->value('name') . ', exported ' . now()->format('d M Y H:i') . ".\nOne CSV file per category. To correct or erase something, raise a request under My privacy.");
        $zip->close();
        $data = (string) file_get_contents($tmp);
        @unlink($tmp);
        AuditLog::record('privacy_export', 'privacy', $uid, 'Downloaded own personal data', [], $user, $companyId);

        return $data;
    }

    // ------------------------------------------------------------------ data quality

    public const QUALITY_CHECKS = [
        'pan' => 'PAN missing or invalid', 'bank' => 'Bank account / IFSC missing or invalid', 'uan' => 'UAN missing or invalid (PF applicable)',
        'dob' => 'Date of birth missing', 'joining' => 'Date of joining missing', 'department' => 'No department', 'designation' => 'No designation',
        'manager' => 'No reporting manager', 'phone' => 'Phone missing', 'emergency' => 'Emergency contact missing',
        'dupPan' => 'Same PAN as another employee', 'dupAccount' => 'Same bank account as another employee', 'dupPhone' => 'Same phone as another employee',
    ];

    /** Completeness, format and duplicate checks over the employee master in scope. */
    public static function quality(ApiContext $ctx, ?string $check = null): array
    {
        $ids = Attendance::scopeUsers($ctx);
        $rows = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('u.id', $ids ?: [0])
            ->leftJoin('departments as d', 'd.id', '=', 'e.department_id')
            ->get(['u.id', 'u.name', 'e.employee_id', 'd.name as dept', 'e.tax_payer_id', 'e.account_number', 'e.bank_identifier_code', 'e.uan', 'e.pf_applicable',
                'e.date_of_birth', 'e.date_of_joining', 'e.department_id', 'e.designation_id', 'e.reporting_manager_id', 'e.phone', 'e.emergency_contact_number']);
        $dup = fn (string $col, callable $norm) => $rows->filter(fn ($r) => trim((string) $r->$col) !== '')->groupBy(fn ($r) => $norm((string) $r->$col))->filter(fn ($g) => $g->count() > 1)->flatten(1)->pluck('id')->flip();
        $panDup = $dup('tax_payer_id', fn ($v) => strtoupper(trim($v)));
        $accDup = $dup('account_number', fn ($v) => preg_replace('/\D/', '', $v));
        $phoneDup = $dup('phone', fn ($v) => substr(preg_replace('/\D/', '', $v), -10));
        $issues = array_fill_keys(array_keys(self::QUALITY_CHECKS), []);
        foreach ($rows as $r) {
            $pf = in_array(strtolower((string) $r->pf_applicable), ['1', 'true', 'yes', 't'], true);
            $fail = [
                'pan' => ! preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', strtoupper(trim((string) $r->tax_payer_id))),
                'bank' => trim((string) $r->account_number) === '' || ! preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', strtoupper(trim((string) $r->bank_identifier_code))),
                'uan' => $pf && ! preg_match('/^\d{12}$/', preg_replace('/\s/', '', (string) $r->uan)),
                'dob' => ! $r->date_of_birth, 'joining' => ! $r->date_of_joining, 'department' => ! $r->department_id, 'designation' => ! $r->designation_id,
                'manager' => ! $r->reporting_manager_id, 'phone' => trim((string) $r->phone) === '', 'emergency' => trim((string) $r->emergency_contact_number) === '',
                'dupPan' => isset($panDup[$r->id]), 'dupAccount' => isset($accDup[$r->id]), 'dupPhone' => isset($phoneDup[$r->id]),
            ];
            foreach ($fail as $k => $bad) {
                if ($bad) {
                    $issues[$k][] = ['code' => $r->employee_id, 'name' => $r->name, 'department' => $r->dept];
                }
            }
        }
        $n = max($rows->count(), 1);
        $checks = [];
        $okCells = 0;
        foreach (self::QUALITY_CHECKS as $k => $label) {
            $bad = count($issues[$k]);
            $okCells += $rows->count() - $bad;
            $checks[] = ['key' => $k, 'label' => $label, 'issues' => $bad, 'score' => round(($rows->count() - $bad) / $n * 100, 1)];
        }
        $out = ['people' => $rows->count(), 'score' => $rows->count() ? round($okCells / ($rows->count() * count(self::QUALITY_CHECKS)) * 100, 1) : null, 'checks' => $checks];
        if ($check !== null) {
            if (! isset(self::QUALITY_CHECKS[$check])) {
                throw ValidationException::withMessages(['check' => 'Unknown check.']);
            }
            $out['list'] = ['check' => $check, 'label' => self::QUALITY_CHECKS[$check], 'rows' => $issues[$check]];
        }

        return $out;
    }

    // ------------------------------------------------------------------ data inventory (record of processing)

    public static function inventory(int $companyId): array
    {
        $rules = collect(self::rules($companyId))->keyBy('key');
        $ret = fn (string $k) => $rules[$k]['enabled'] ? "{$rules[$k]['months']} months, then {$rules[$k]['action']}" : 'Not scheduled yet';
        $enabled = fn (string $module) => Billing::planAllows($companyId, $module);
        $rows = [
            ['Identity & contact', 'Name, email, phone, address, date of birth, photo, emergency contact', 'Personal (PII)', 'Employment contract; HR administration', 'HR, managers (own team), the employee', 'Employment + ' . $ret('exEmployees')],
            ['Government IDs', 'PAN, Aadhaar (masked), UAN, PF number, ESIC IP number, passport', 'Sensitive personal', 'Legal obligation: income tax, EPF, ESI', 'HR / payroll; masked for others', 'Statutory periods (tax, PF, ESI records)'],
            ['Bank details', 'Account number, IFSC, bank and branch', 'Financial', 'Paying salary and reimbursements', 'Payroll, the employee', 'Employment + statutory periods'],
            ['Salary & payroll', 'CTC, components, payslips, deductions, TDS, loans', 'Financial', 'Paying salary; legal obligation (tax, PF, ESI, PT, LWF)', 'Payroll, finance, the employee', 'At least 8 years (wage and tax records)'],
            ['Attendance & location', 'Clock-in / out times, device punches, location at clock-in', 'Personal; location', 'Attendance, overtime and pay', 'HR, managers, the employee', 'Daily records kept; raw punches ' . $ret('devicePunches')],
            ['Leave', 'Applications, balances, medical notes on sick leave', 'Personal; health (notes)', 'Leave administration; Shops & Establishments / Factories Act', 'HR, approving manager, the employee', 'Employment + statutory periods'],
            ['Health & disability', 'Blood group, disability, medical notes', 'Sensitive personal', 'Workplace safety and accommodations (with consent)', 'HR only', 'Employment + ' . $ret('exEmployees')],
            ['Performance', 'Goals, reviews, ratings, feedback', 'Personal', 'Appraisal and development', 'Managers, HR, the employee (when published)', 'Employment'],
            ['Documents', 'Uploaded certificates, IDs, letters', 'Personal / sensitive', 'Verification and HR records', 'HR; restricted documents HR only', 'Per document type'],
            ['Activity logs', 'Sign-ins, changes, approvals, IP address', 'Personal (technical)', 'Security and accountability', 'Company admin, HR', $ret('auditLogs')],
        ];
        if ($enabled('recruitment')) {
            $rows[] = ['Candidates', 'CVs, contact details, interview feedback, offers', 'Personal', 'Hiring', 'Recruiters, interviewers', 'Rejected: ' . $ret('rejectedCandidates')];
        }
        if ($enabled('expenseClaims')) {
            $rows[] = ['Travel & expenses', 'Trips, bills, reimbursements', 'Financial', 'Reimbursement; tax records', 'Approvers, finance, the employee', 'Statutory periods'];
        }

        return array_map(fn ($r) => array_combine(['category', 'data', 'classification', 'purpose', 'access', 'retention'], $r), $rows);
    }

    // ------------------------------------------------------------------ data-principal requests module

    public static function apply(array $defs): array
    {
        $defs['privacyRequests'] = [
            'title' => 'Privacy requests', 'table' => 'privacy_requests', 'selfService' => true, 'self' => 'user_id',
            'scope' => fn ($q, ModuleEngine $e) => $e->ctx->isSuperAdmin() ? $q : $q->where('t.company_id', $e->ctx->companyId),
            'dateFilter' => ['column' => 'created_at', 'label' => 'Raised'],
            'fields' => [
                'employee' => F::user('user_id'),
                'type' => F::enum('request_type', array_keys(self::REQUEST_TYPES)),
                'details' => F::col('details'),
                'raised' => F::expr('t.created_at::date', 'date'),
                'due' => F::date('due_date'),
                'overdue' => F::expr("case when t.status in ('open','in_progress') and t.due_date < current_date then 'Yes' else 'No' end"),
                'response' => F::expr('t.response'),
                'closed' => F::expr('t.closed_at::date', 'date'),
            ],
            'status' => F::statusCol('status', ['open', 'in_progress', 'completed', 'rejected']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                if ($creating) {
                    if (! in_array($row['request_type'] ?? '', array_keys(self::REQUEST_TYPES), true)) {
                        throw ValidationException::withMessages(['type' => 'Choose the type of request.']);
                    }
                    if (trim((string) ($row['details'] ?? '')) === '') {
                        throw ValidationException::withMessages(['details' => 'Describe what you need.']);
                    }
                    // HR may raise a request on someone's behalf; an employee always for themself
                    $row['user_id'] = $e->ctx->isEmployee() || empty($row['user_id']) ? $e->ctx->user->id : $row['user_id'];
                    $row['company_id'] = $e->ctx->companyId;
                    $row['status'] = 'open';
                    $row['due_date'] = now('Asia/Kolkata')->addDays(self::notice((int) $e->ctx->companyId)['requestDays'])->toDateString();
                } elseif (DB::table('privacy_requests')->where('id', $id)->whereIn('status', ['completed', 'rejected'])->exists()) {
                    throw ValidationException::withMessages(['_' => 'A closed request cannot be changed.']);
                }

                return $row;
            },
            'rowActions' => [
                'start' => [
                    'label' => 'Start working on it', 'icon' => 'play', 'ability' => 'update',
                    'visible' => fn (array $r, ModuleEngine $e) => ! $e->ctx->isEmployee() && $r['status'] === 'Open',
                    'handle' => function (int $id, array $in, ModuleEngine $e) {
                        DB::table('privacy_requests')->where('id', $id)->update(['status' => 'in_progress', 'handled_by' => $e->ctx->user->id, 'updated_at' => now()]);

                        return 'Marked in progress';
                    },
                ],
                'complete' => [
                    'label' => 'Complete', 'icon' => 'check', 'ability' => 'update',
                    'fields' => [F::field('response', 'What was done', 'textarea', ['required' => true, 'help' => 'The employee sees this reply.'])],
                    'visible' => fn (array $r, ModuleEngine $e) => ! $e->ctx->isEmployee() && in_array($r['status'], ['Open', 'In Progress'], true),
                    'handle' => fn (int $id, array $in, ModuleEngine $e) => self::close($id, 'completed', (string) $in['response'], $e),
                ],
                'reject' => [
                    'label' => 'Reject', 'icon' => 'x', 'ability' => 'update',
                    'fields' => [F::field('response', 'Reason', 'textarea', ['required' => true, 'help' => 'For example: the data must be kept by law (name the law).'])],
                    'visible' => fn (array $r, ModuleEngine $e) => ! $e->ctx->isEmployee() && in_array($r['status'], ['Open', 'In Progress'], true),
                    'handle' => fn (int $id, array $in, ModuleEngine $e) => self::close($id, 'rejected', (string) $in['response'], $e),
                ],
            ],
        ];

        return $defs;
    }

    private static function close(int $id, string $status, string $response, ModuleEngine $e): string
    {
        if ($e->ctx->isEmployee()) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'Only HR can close privacy requests.');
        }
        $r = DB::table('privacy_requests')->find($id);
        if ((int) $r->user_id === (int) $e->ctx->user->id && $e->ctx->tier !== 'company') {
            throw ValidationException::withMessages(['_' => 'Someone else has to handle your own request.']);
        }
        DB::table('privacy_requests')->where('id', $id)->update(['status' => $status, 'response' => mb_substr(trim($response), 0, 5000),
            'handled_by' => $e->ctx->user->id, 'closed_at' => now(), 'updated_at' => now()]);

        return $status === 'completed' ? 'Request completed' : 'Request rejected';
    }
}
