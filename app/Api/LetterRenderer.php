<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;

/**
 * Letter templates: HTML sanitising, merge fields and rendering.
 *
 * Merge fields are written as {{employee.name}}. Values are always HTML-escaped. `custom.<name>`
 * fields take values typed when a letter is generated (e.g. {{custom.new_ctc}}).
 */
class LetterRenderer
{
    /** Built-in merge fields: key => description. */
    public const FIELDS = [
        'employee.name' => 'Full name', 'employee.first_name' => 'First name', 'employee.code' => 'Employee ID',
        'employee.email' => 'Email', 'employee.designation' => 'Designation', 'employee.department' => 'Department',
        'employee.branch' => 'Branch', 'employee.grade' => 'Grade', 'employee.manager' => 'Reporting manager',
        'employee.employment_type' => 'Employment type', 'employee.joining_date' => 'Date of joining',
        'employee.probation_end_date' => 'Probation end date', 'employee.confirmation_date' => 'Confirmation date',
        'employee.notice_period_days' => 'Notice period (days)', 'employee.address' => 'Current address',
        'employee.basic_salary' => 'Current basic salary (₹)',
        'company.name' => 'Company name', 'company.legal_name' => 'Registered legal name', 'company.address' => 'Registered address',
        'company.city' => 'City', 'company.state' => 'State', 'company.cin' => 'CIN', 'company.gstin' => 'GSTIN',
        'letter.date' => 'Letter date', 'letter.number' => 'Letter number', 'letter.subject' => 'Subject',
        'signatory.name' => 'Signatory name', 'signatory.designation' => 'Signatory designation',
        'change.effective_date' => 'Effective date of the latest job change',
        'change.old_designation' => 'Previous designation', 'change.new_designation' => 'New designation',
        'change.old_department' => 'Previous department', 'change.new_department' => 'New department',
        'change.old_branch' => 'Previous branch', 'change.new_branch' => 'New branch',
        'change.old_grade' => 'Previous grade', 'change.new_grade' => 'New grade',
        'exit.resignation_date' => 'Resignation date', 'exit.last_working_day' => 'Last working day',
    ];

    private const TAGS = '<p><br><b><strong><i><em><u><h1><h2><h3><h4><ul><ol><li><table><thead><tbody><tr><td><th><span><div><hr><blockquote>';

    /** type => [subject, body] */
    public const DEFAULTS = [
        'offer' => ['Offer of employment', '<p>Dear {{employee.name}},</p><p>We are pleased to offer you the position of <b>{{employee.designation}}</b> in the {{employee.department}} department at {{company.name}}, based at {{employee.branch}}.</p><p>Your date of joining will be {{employee.joining_date}}. Your compensation is {{custom.annual_ctc}} per annum, as detailed in the annexure.</p><p>Please confirm your acceptance by acknowledging this letter.</p>'],
        'appointment' => ['Letter of appointment', '<p>Dear {{employee.name}},</p><p>With reference to your application and subsequent interviews, we are pleased to appoint you as <b>{{employee.designation}}</b> ({{employee.employment_type}}) with effect from {{employee.joining_date}}.</p><p>You will be on probation until {{employee.probation_end_date}}. The notice period during probation is {{employee.notice_period_days}} days.</p><p>You will report to {{employee.manager}}. Your employee ID is {{employee.code}}.</p>'],
        'confirmation' => ['Confirmation of employment', '<p>Dear {{employee.name}},</p><p>We are pleased to inform you that, having completed your probation, your services as {{employee.designation}} are confirmed with effect from {{employee.confirmation_date}}.</p><p>Your notice period is now {{employee.notice_period_days}} days. All other terms of your appointment remain unchanged.</p>'],
        'promotion' => ['Promotion', '<p>Dear {{employee.name}},</p><p>In recognition of your performance, we are pleased to promote you from {{change.old_designation}} to <b>{{change.new_designation}}</b> with effect from {{change.effective_date}}.</p><p>Congratulations, and we wish you continued success.</p>'],
        'transfer' => ['Transfer', '<p>Dear {{employee.name}},</p><p>You are transferred from {{change.old_branch}} to <b>{{change.new_branch}}</b> with effect from {{change.effective_date}}. Please report to {{employee.manager}} at the new location.</p>'],
        'increment' => ['Annual increment', '<p>Dear {{employee.name}},</p><p>We are pleased to inform you that your annual compensation has been revised to {{custom.new_ctc}} with effect from {{custom.effective_date}}.</p><p>Thank you for your contribution to {{company.name}}.</p>'],
        'salary_revision' => ['Salary revision', '<p>Dear {{employee.name}},</p><p>Your salary has been revised from {{custom.old_ctc}} to {{custom.new_ctc}} per annum with effect from {{custom.effective_date}}. The revised salary structure is enclosed.</p>'],
        'warning' => ['Warning', '<p>Dear {{employee.name}},</p><p>This letter is a formal warning regarding {{custom.reason}}.</p><p>You are advised to correct this immediately. Any recurrence may lead to further disciplinary action as per company policy.</p>'],
        'experience' => ['Experience certificate', '<p>To whom it may concern,</p><p>This is to certify that {{employee.name}} (Employee ID {{employee.code}}) worked with {{company.name}} from {{employee.joining_date}} to {{exit.last_working_day}}. At the time of leaving, the designation was {{employee.designation}} in the {{employee.department}} department.</p><p>We wish them the very best in their future endeavours.</p>'],
        'relieving' => ['Relieving letter', '<p>Dear {{employee.name}},</p><p>With reference to your resignation dated {{exit.resignation_date}}, you are relieved from your duties as {{employee.designation}} at the close of business on {{exit.last_working_day}}.</p><p>Your full and final settlement will be processed as per company policy.</p>'],
    ];

    /** Keep only formatting HTML: no scripts, event handlers, links or external resources. */
    public static function sanitize(string $html): string
    {
        $html = preg_replace('#<(script|style|iframe|object|embed)[^>]*>.*?</\1>#is', '', $html);
        $html = strip_tags($html, self::TAGS);
        // allow only style / align / colspan / rowspan attributes, and no url() / expression() in styles
        $html = preg_replace_callback('/<([a-z0-9]+)(\s[^>]*)?>/i', function ($m) {
            $attrs = $m[2] ?? '';
            $keep = [];
            if (preg_match_all('/\s(style|align|colspan|rowspan)\s*=\s*("[^"]*"|\'[^\']*\')/i', $attrs, $found, PREG_SET_ORDER)) {
                foreach ($found as $a) {
                    if (strtolower($a[1]) === 'style' && preg_match('/url\s*\(|expression|javascript:|@import/i', $a[2])) {
                        continue;
                    }
                    $keep[] = strtolower($a[1]) . '=' . $a[2];
                }
            }

            return '<' . $m[1] . ($keep ? ' ' . implode(' ', $keep) : '') . '>';
        }, $html);

        return trim($html);
    }

    /** Placeholders in a template that are neither built-in nor custom.* fields. */
    public static function unknownPlaceholders(string $text): array
    {
        preg_match_all('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/', $text, $m);
        $unknown = [];
        foreach (array_unique($m[1]) as $key) {
            if (! isset(self::FIELDS[$key]) && ! preg_match('/^custom\.[a-z0-9_]+$/', $key)) {
                $unknown[] = $key;
            }
        }

        return $unknown;
    }

    private static function date(?string $value): string
    {
        return $value ? date('d F Y', strtotime($value)) : '';
    }

    /** Values of every built-in merge field for one employee. */
    public static function values(ApiContext $ctx, int $userId, array $letter): array
    {
        $e = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('designations as d', 'd.id', '=', 'e.designation_id')
            ->leftJoin('departments as dp', 'dp.id', '=', 'e.department_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->leftJoin('users as m', 'm.id', '=', 'e.reporting_manager_id')
            ->where('e.user_id', $userId)
            ->first(['u.name', 'u.email', 'e.employee_id', 'd.name as designation', 'dp.name as department', 'b.name as branch', 'b.legal_entity_id',
                'm.name as manager', 'e.employment_type', 'e.date_of_joining', 'e.probation_end_date', 'e.confirmation_date', 'e.notice_period_days',
                'e.address_line_1', 'e.address_line_2', 'e.city', 'e.state', 'e.postal_code', 'e.grade_id']);
        $entity = null;
        if (SchemaCache::hasTable('legal_entities')) {
            $entity = DB::table('legal_entities')->where('company_id', $ctx->companyId)
                ->when($e?->legal_entity_id, fn ($q) => $q->where('id', $e->legal_entity_id))->orderBy('id')->first();
        }
        $grade = $e && $e->grade_id ? DB::table('grades')->where('id', $e->grade_id)->value('name') : null;
        $basic = SchemaCache::hasTable('employee_salaries')
            ? DB::table('employee_salaries')->where('employee_id', $userId)->orderByDesc('id')->value('basic_salary') : null;

        $values = [
            'employee.name' => $e->name ?? (string) DB::table('users')->where('id', $userId)->value('name'),
            'employee.first_name' => explode(' ', trim((string) ($e->name ?? '')))[0] ?? '',
            'employee.code' => $e->employee_id ?? '', 'employee.email' => $e->email ?? '',
            'employee.designation' => $e->designation ?? '', 'employee.department' => $e->department ?? '', 'employee.branch' => $e->branch ?? '',
            'employee.grade' => (string) $grade, 'employee.manager' => $e->manager ?? '', 'employee.employment_type' => $e->employment_type ?? '',
            'employee.joining_date' => self::date($e->date_of_joining ?? null), 'employee.probation_end_date' => self::date($e->probation_end_date ?? null),
            'employee.confirmation_date' => self::date($e->confirmation_date ?? null),
            'employee.notice_period_days' => $e && $e->notice_period_days !== null ? (string) $e->notice_period_days : '',
            'employee.address' => $e ? implode(', ', array_filter([$e->address_line_1, $e->address_line_2, $e->city, $e->state, $e->postal_code])) : '',
            'employee.basic_salary' => $basic !== null ? '₹' . number_format((float) $basic, 2) : '',
            'company.name' => (string) DB::table('users')->where('id', $ctx->companyId)->value('name'),
            'company.legal_name' => $entity->legal_name ?? ($entity->name ?? ''), 'company.address' => $entity->address ?? '',
            'company.city' => $entity->city ?? '', 'company.state' => $entity->state ?? '', 'company.cin' => $entity->cin ?? '', 'company.gstin' => $entity->gstin ?? '',
            'letter.date' => self::date($letter['date'] ?? now()->toDateString()), 'letter.number' => $letter['number'] ?? '',
            'letter.subject' => $letter['subject'] ?? '', 'signatory.name' => $letter['signatory_name'] ?? '',
            'signatory.designation' => $letter['signatory_designation'] ?? '',
        ];

        // latest applied job change (promotion / transfer letters)
        $change = SchemaCache::hasTable('employee_job_changes')
            ? DB::table('employee_job_changes')->where('employee_id', $userId)->where('status', 'applied')->orderByDesc('effective_date')->orderByDesc('id')->first()
            : null;
        $new = $change ? (json_decode($change->changes, true) ?: []) : [];
        $old = $change ? (json_decode((string) $change->previous, true) ?: []) : [];
        $values['change.effective_date'] = self::date($change->effective_date ?? null);
        foreach (['designation' => 'Designation', 'department' => 'Department', 'branch' => 'Branch', 'grade' => 'Grade'] as $key => $label) {
            $values["change.old_{$key}"] = (string) ($old[$label] ?? '');
            $values["change.new_{$key}"] = (string) ($new[$label] ?? '');
        }
        $exit = SchemaCache::hasTable('resignations')
            ? DB::table('resignations')->where('employee_id', $userId)->orderByDesc('id')->first(['resignation_date', 'last_working_day']) : null;
        $values['exit.resignation_date'] = self::date($exit->resignation_date ?? null);
        $values['exit.last_working_day'] = self::date($exit->last_working_day ?? null);

        return $values;
    }

    /**
     * Render a template text. Returns [html, missing placeholders].
     *
     * @return array{0: string, 1: string[]}
     */
    public static function render(string $template, array $values, bool $html = true): array
    {
        $missing = [];
        $out = preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/', function ($m) use ($values, &$missing, $html) {
            $value = trim((string) ($values[$m[1]] ?? ''));
            if ($value === '') {
                $missing[] = $m[1];

                return $html ? '<span style="background:#fde68a">[' . e($m[1]) . ']</span>' : '[' . $m[1] . ']';
            }

            return $html ? e($value) : $value;
        }, $template);

        return [$out, array_values(array_unique($missing))];
    }

    /** Parse "key = value" lines (the generate form) into custom.* values. */
    public static function parseExtra(?string $text): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', (string) $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (! str_contains($line, '=')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['extra' => "Write each value as name = value (\"{$line}\")."]);
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            $key = strtolower(preg_replace('/^custom\./i', '', $key));
            if (! preg_match('/^[a-z0-9_]{1,40}$/', $key)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['extra' => "\"{$key}\" is not a valid name (letters, digits and _)."]);
            }
            $out[$key] = mb_substr($value, 0, 500);
        }

        return $out;
    }
}
