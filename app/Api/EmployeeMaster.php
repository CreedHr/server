<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Core Employee Master (applied after OrgSetup; skipped until its migration has run).
 *
 *   employees           official / personal / statutory / medical / passport / mobility fields,
 *                       sensitive-data masking, probation & confirmation from the company's
 *                       employment rules, job history on every job-field edit, manual employee IDs
 *   profile sections    employeeFamily, employeeEducation, employeeExperience, employeeCertifications,
 *                       employeeSkills (skill matrix), emergencyContacts — employees maintain their own
 *   jobChanges          effective-dated job changes: future dates are scheduled and applied on the day
 *                       (php artisan employees:apply-job-changes, daily), past/today apply at once
 *   numberingSeries     employee code series by company / branch / department
 */
class EmployeeMaster
{
    public const WORKER_TYPES = ['Employee', 'Contractor', 'Consultant', 'Intern', 'Apprentice', 'Trainee'];

    public const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    public const RELATIONS = ['Spouse', 'Father', 'Mother', 'Son', 'Daughter', 'Brother', 'Sister', 'Father-in-law', 'Mother-in-law', 'Guardian', 'Friend', 'Other'];

    /** Job fields of the employee master: input key => label (job history / job changes). */
    public const JOB_FIELDS = [
        'department' => 'Department', 'designation' => 'Designation', 'location' => 'Branch', 'position' => 'Position',
        'manager' => 'Reporting manager', 'functionalManager' => 'Functional manager', 'grade' => 'Grade',
        'businessUnit' => 'Business unit', 'costCentre' => 'Cost centre', 'employmentType' => 'Employment type', 'workerType' => 'Worker type',
    ];

    /** New employee fields written by this class (not by the base employee handlers). */
    private const EXTRA_KEYS = ['workerType', 'grade', 'businessUnit', 'costCentre', 'workEmail', 'personalEmail', 'alternatePhone',
        'maritalStatus', 'fatherOrSpouseName', 'nationality', 'permanentAddress', 'languages', 'aadhaar', 'uan', 'pfNumber',
        'esicIpNumber', 'pfApplicable', 'esicApplicable', 'bloodGroup', 'disability', 'disabilityDetails', 'medicalNotes',
        'passportNumber', 'passportExpiry', 'visaDetails', 'visaExpiry', 'workAuthorization', 'willingToRelocate', 'preferredLocations'];

    /** Set while a scheduled job change is applied, so it is not recorded twice. */
    private static bool $applying = false;

    public static function ready(): bool
    {
        return SchemaCache::hasTable('employee_job_changes') && SchemaCache::hasColumn('employees', 'aadhaar_hash');
    }

    public static function apply(array $defs): array
    {
        if (! self::ready() || ! isset($defs['employees'])) {
            return $defs;
        }
        $defs = self::employees($defs);
        $defs = self::sections($defs);
        $defs['jobChanges'] = self::jobChanges();
        $defs['numberingSeries'] = self::numberingSeries();

        return $defs;
    }

    // ================================================================== employee master

    private static function employees(array $defs): array
    {
        $f = &$defs['employees']['fields'];
        $f['userId'] = F::expr('t.user_id', 'int');
        $f['workerType'] = F::col('worker_type', null, ['values' => self::WORKER_TYPES]);
        $f['grade'] = F::ref('grades', 'grade_id', 'r.name', false);
        $f['businessUnit'] = F::ref('business_units', 'business_unit_id', 'r.name', false);
        $f['costCentre'] = F::ref('cost_centers', 'cost_center_id', 'r.name', false);
        $f['workEmail'] = F::col('work_email');
        $f['personalEmail'] = F::col('personal_email');
        $f['alternatePhone'] = F::col('alternate_phone');
        $f['maritalStatus'] = F::col('marital_status', null, ['values' => ['Single', 'Married', 'Divorced', 'Widowed']]);
        $f['fatherOrSpouseName'] = F::col('father_or_spouse_name');
        $f['nationality'] = F::col('nationality');
        $f['permanentAddress'] = F::col('permanent_address');
        $f['languages'] = F::col('languages');
        $f['aadhaar'] = F::col('aadhaar_number', null, ['encrypted' => true]);
        $f['uan'] = F::col('uan');
        $f['pfNumber'] = F::col('pf_number');
        $f['esicIpNumber'] = F::col('esic_ip_number');
        $f['pfApplicable'] = F::bool('pf_applicable');
        $f['esicApplicable'] = F::bool('esic_applicable');
        $f['bloodGroup'] = F::col('blood_group', null, ['values' => self::BLOOD_GROUPS]);
        $f['disability'] = F::bool('disability');
        $f['disabilityDetails'] = F::col('disability_details');
        $f['medicalNotes'] = F::col('medical_notes');
        $f['passportNumber'] = F::col('passport_number');
        $f['passportExpiry'] = F::date('passport_expiry');
        $f['visaDetails'] = F::col('visa_details');
        $f['visaExpiry'] = F::date('visa_expiry');
        $f['workAuthorization'] = F::col('work_authorization', null, ['values' => ['Indian citizen', 'OCI card holder', 'Work visa', 'Other']]);
        $f['willingToRelocate'] = F::bool('willing_to_relocate');
        $f['preferredLocations'] = F::col('preferred_locations');
        $f['probationEndDate'] = F::expr('t.probation_end_date', 'date');
        $f['confirmationDate'] = F::expr('t.confirmation_date', 'date');
        $f['confirmationStatus'] = F::expr("initcap(replace(t.confirmation_status, '_', ' '))");
        $f['noticePeriodDays'] = F::expr('t.notice_period_days', 'int');
        unset($f);

        // others' identifiers are masked and medical data hidden unless the role may see them
        $defs['employees']['sensitive'] = [
            'aadhaar' => ['mask', 'view-sensitive-employee-data'], 'taxId' => ['mask', 'view-sensitive-employee-data'],
            'accountNumber' => ['mask', 'view-sensitive-employee-data'], 'uan' => ['mask', 'view-sensitive-employee-data'],
            'pfNumber' => ['mask', 'view-sensitive-employee-data'], 'esicIpNumber' => ['mask', 'view-sensitive-employee-data'],
            'passportNumber' => ['mask', 'view-sensitive-employee-data'],
            'bloodGroup' => ['hidden', 'view-employee-medical'], 'disability' => ['hidden', 'view-employee-medical'],
            'disabilityDetails' => ['hidden', 'view-employee-medical'], 'medicalNotes' => ['hidden', 'view-employee-medical'],
        ];

        $defs['employees']['form'] = self::employeeForm($defs['employees']['form'] ?? []);

        foreach (['create', 'update'] as $hook) {
            $inner = $defs['employees'][$hook] ?? null;
            if (! $inner) {
                continue;
            }
            $defs['employees'][$hook] = $hook === 'create'
                ? function (array $input, ModuleEngine $e) use ($inner) {
                    [$input, $extra, $code] = self::split($input, $e, null);
                    EmployeeCode::$manual = $code;
                    try {
                        $id = (int) $inner($input, $e);
                    } finally {
                        EmployeeCode::$manual = null;
                    }
                    self::saveExtra($id, $extra, $e, true);
                    self::applyProbation($id, $e->ctx, true);

                    return $id;
                }
            : function (int $id, array $input, ModuleEngine $e) use ($inner) {
                $before = $e->find($id);
                [$input, $extra, $code] = self::split($input, $e, $id);
                $inner($id, $input, $e);
                self::saveExtra($id, $extra, $e, false);
                if ($code !== null) {
                    DB::table('employees')->where('id', $id)->update(['employee_id' => $code, 'updated_at' => now()]);
                    EmployeeCode::record($e->ctx->companyId, $code, null, 'manual', $id); // the old code stays reserved too
                }
                $after = $e->find($id);
                if (($before['joined'] ?? null) !== ($after['joined'] ?? null) || ($before['employmentType'] ?? null) !== ($after['employmentType'] ?? null)
                    || ($before['grade'] ?? null) !== ($after['grade'] ?? null)) {
                    self::applyProbation($id, $e->ctx, false);
                }
                if (! self::$applying) {
                    self::recordHistory($id, $before, $after, $e->ctx, 'Edited on the employee record');
                }
            };
        }

        $defs['employees']['rowActions'] = ($defs['employees']['rowActions'] ?? []) + [
            'confirm' => [
                'label' => 'Confirm employee', 'icon' => 'check', 'admin' => true, 'permission' => 'edit-employees',
                'confirm' => 'Confirm this employee? The notice period switches to the post-confirmation rule.',
                'visible' => fn (array $row) => in_array($row['confirmationStatus'] ?? null, ['On Probation', 'Extended'], true),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::confirm($id, $e),
            ],
            'extendProbation' => [
                'label' => 'Extend probation', 'icon' => 'arrow-up-circle', 'admin' => true, 'permission' => 'edit-employees',
                'fields' => [F::field('days', 'Extend by (days)', 'number', ['required' => true]), F::field('reason', 'Reason', 'textarea')],
                'visible' => fn (array $row) => in_array($row['confirmationStatus'] ?? null, ['On Probation', 'Extended'], true),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::extendProbation($id, $input, $e),
            ],
        ];

        return $defs;
    }

    /** The base employee form plus the new groups of fields, each group introduced by a heading. */
    private static function employeeForm(array $form): array
    {
        $out = [];
        foreach ($form as $field) {
            $key = $field['key'] ?? null;
            if ($key === 'account') {
                $field['section'] = 'Official details';
            }
            if ($key === 'employmentType') {
                $out[] = $field;
                $out[] = F::field('workerType', 'Worker type', 'select', ['options' => self::WORKER_TYPES, 'default' => 'Employee']);
                $out[] = F::field('grade', 'Grade', 'select', ['options' => self::labels('grades')]);
                $out[] = F::field('businessUnit', 'Business unit', 'select', ['options' => self::labels('business_units')]);
                $out[] = F::field('costCentre', 'Cost centre', 'select', ['options' => self::labels('cost_centers')]);
                $out[] = F::field('workEmail', 'Work email', 'email');
                $out[] = F::field('employeeCode', 'Employee ID', 'text', ['help' => 'Leave empty to use the numbering series. Typing an ID needs the "Override Employee Code" permission.']);
                continue;
            }
            if ($key === 'phone') {
                $field['section'] = 'Personal & contact details';
                $out[] = $field;
                $out[] = F::field('alternatePhone', 'Alternate phone', 'tel');
                $out[] = F::field('personalEmail', 'Personal email', 'email');
                continue;
            }
            if ($key === 'dateOfBirth') {
                $out[] = $field;
                $out[] = F::field('maritalStatus', 'Marital status', 'select', ['options' => ['Single', 'Married', 'Divorced', 'Widowed']]);
                $out[] = F::field('fatherOrSpouseName', "Father's / spouse's name", 'text', ['help' => 'Needed on PF and ESIC forms.']);
                $out[] = F::field('nationality', 'Nationality', 'text', ['default' => 'Indian']);
                $out[] = F::field('languages', 'Languages known', 'text', ['placeholder' => 'Hindi, English, Marathi']);
                continue;
            }
            if ($key === 'postalCode') {
                $out[] = $field;
                $out[] = F::field('permanentAddress', 'Permanent address', 'textarea', ['help' => 'Leave empty when it is the same as the current address.']);
                continue;
            }
            if ($key === 'emergencyName') {
                $field['section'] = 'Primary emergency contact';
            }
            if ($key === 'bankName') {
                $field['section'] = 'Bank & statutory details';
            }
            if ($key === 'bankCode') {
                $field['label'] = 'IFSC';
                $field['placeholder'] = 'HDFC0001234';
            }
            if ($key === 'taxId') {
                $field['label'] = 'PAN';
                $field['placeholder'] = 'ABCDE1234F';
                $out[] = $field;
                $out[] = F::field('aadhaar', 'Aadhaar number', 'text', ['placeholder' => '12 digits', 'help' => 'Stored encrypted; masked for people without access to sensitive data.']);
                $out[] = F::field('uan', 'UAN (PF)', 'text', ['placeholder' => '12 digits']);
                $out[] = F::field('pfNumber', 'PF member ID', 'text');
                $out[] = F::field('esicIpNumber', 'ESIC IP number', 'text', ['placeholder' => '10 digits']);
                $out[] = F::field('pfApplicable', 'PF applicable', 'select', ['options' => ['Yes', 'No'], 'help' => 'Empty = from the employment type.']);
                $out[] = F::field('esicApplicable', 'ESIC applicable', 'select', ['options' => ['Yes', 'No'], 'help' => 'Empty = from the employment type.']);
                $out[] = F::field('bloodGroup', 'Blood group', 'select', ['options' => self::BLOOD_GROUPS, 'section' => 'Medical (restricted)']);
                $out[] = F::field('disability', 'Person with disability', 'select', ['options' => ['No', 'Yes']]);
                $out[] = F::field('disabilityDetails', 'Disability details', 'textarea', ['showIf' => ['disability' => 'Yes']]);
                $out[] = F::field('medicalNotes', 'Allergies / emergency medical details', 'textarea');
                $out[] = F::field('passportNumber', 'Passport number', 'text', ['section' => 'Passport, visa & mobility']);
                $out[] = F::field('passportExpiry', 'Passport expiry', 'date');
                $out[] = F::field('workAuthorization', 'Work authorization', 'select', ['options' => ['Indian citizen', 'OCI card holder', 'Work visa', 'Other']]);
                $out[] = F::field('visaDetails', 'Visa details', 'text');
                $out[] = F::field('visaExpiry', 'Visa expiry', 'date');
                $out[] = F::field('willingToRelocate', 'Willing to relocate', 'select', ['options' => ['No', 'Yes']]);
                $out[] = F::field('preferredLocations', 'Preferred locations', 'text', ['showIf' => ['willingToRelocate' => 'Yes']]);
                continue;
            }
            if ($key === 'status') {
                $field['section'] = 'Status';
            }
            $out[] = $field;
        }

        return $out;
    }

    /**
     * Split the payload: base employee keys stay, the new fields are validated and converted here,
     * and a manual employee ID is checked against the override permission.
     *
     * @return array{0: array, 1: array, 2: ?string}
     */
    private static function split(array $input, ModuleEngine $e, ?int $id): array
    {
        $current = $id ? DB::table('employees')->find($id) : null;
        $extra = array_intersect_key($input, array_flip(self::EXTRA_KEYS));
        foreach (self::EXTRA_KEYS as $key) {
            unset($input[$key]);
        }

        // statutory identifiers on the old columns: validate only when the value changes
        if (array_key_exists('taxId', $input) && ! $e->blank($input['taxId'])) {
            $pan = strtoupper(preg_replace('/\s+/', '', (string) $input['taxId']));
            if (! $current || $pan !== strtoupper((string) $current->tax_payer_id)) {
                $input['taxId'] = IndiaStates::identifier('pan', $pan, 'taxId');
            }
        }
        if (array_key_exists('bankCode', $input) && ! $e->blank($input['bankCode'])) {
            $ifsc = strtoupper(preg_replace('/\s+/', '', (string) $input['bankCode']));
            if (! $current || $ifsc !== strtoupper((string) $current->bank_identifier_code)) {
                $input['bankCode'] = IndiaStates::identifier('ifsc', $ifsc, 'bankCode');
            }
        }
        foreach (['workEmail', 'personalEmail'] as $key) {
            if (! empty($extra[$key]) && ! filter_var($extra[$key], FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages([$key => 'Enter a valid email address.']);
            }
        }

        $code = null;
        $typed = trim((string) ($input['employeeCode'] ?? ''));
        unset($input['employeeCode']);
        if ($typed !== '' && (! $current || $typed !== $current->employee_id)) {
            if ($e->ctx->tier !== 'company' && ! ($e->ctx->isStaff() && $e->ctx->can('override-employee-code'))) {
                throw ValidationException::withMessages(['employeeCode' => 'Employee IDs come from the numbering series. You need the "Override Employee Code" permission to type one.']);
            }
            if (mb_strlen($typed) > 50 || ! preg_match('/^[A-Za-z0-9\/_.-]+$/', $typed)) {
                throw ValidationException::withMessages(['employeeCode' => 'Use up to 50 letters, digits, / _ . or -.']);
            }
            if (DB::table('employees')->where('employee_id', $typed)->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                throw ValidationException::withMessages(['employeeCode' => "Employee ID {$typed} is already in use."]);
            }
            // Phase 2: a code that was ever used (e.g. by a deleted employee) is never given out again
            if (EmployeeCode::isUsed($typed, $id)) {
                throw ValidationException::withMessages(['employeeCode' => "Employee ID {$typed} was used before and can't be reused."]);
            }
            $code = $typed;
        }

        return [$input, $extra, $code];
    }

    /** Validate and write the new employee fields (after the base handler created / updated the row). */
    private static function saveExtra(int $id, array $extra, ModuleEngine $e, bool $creating): void
    {
        $employee = DB::table('employees')->find($id);
        $row = [];
        if ($extra) {
            foreach (['aadhaar' => 'aadhaar', 'uan' => 'uan', 'esicIpNumber' => 'esic_ip', 'passportNumber' => 'passport'] as $key => $type) {
                if (array_key_exists($key, $extra)) {
                    $extra[$key] = IndiaStates::identifier($type, $extra[$key], $key);
                }
            }
            if (array_key_exists('pfNumber', $extra)) {
                $extra['pfNumber'] = IndiaStates::identifier('pf_member', str_replace(['/', '-'], '', (string) $extra['pfNumber']), 'pfNumber');
            }
            if (! empty($extra['aadhaar'])) {
                if (! IndiaStates::verhoeff($extra['aadhaar'])) {
                    throw ValidationException::withMessages(['aadhaar' => 'This Aadhaar number fails the checksum. Check for a typo.']);
                }
                $hash = hash_hmac('sha256', $extra['aadhaar'], (string) config('app.key'));
                $clash = DB::table('employees')->where('aadhaar_hash', $hash)->where('id', '!=', $id)
                    ->whereIn('created_by', $e->ctx->companyUserIds)->exists();
                if ($clash) {
                    throw ValidationException::withMessages(['aadhaar' => 'Another employee already has this Aadhaar number.']);
                }
                $row['aadhaar_hash'] = $hash;
            } elseif (array_key_exists('aadhaar', $extra)) {
                $row['aadhaar_hash'] = null;
            }
            foreach (['passportExpiry', 'visaExpiry'] as $key) {
                if (! empty($extra[$key]) && strtotime((string) $extra[$key]) === false) {
                    throw ValidationException::withMessages([$key => 'Enter a valid date.']);
                }
            }
            $row += $e->toDbRow($extra, false, $id);
        }
        if ($creating) {
            // PF / ESIC applicability defaults from the employment type master
            $type = DB::table('employment_types')->where('company_id', $e->ctx->companyId)
                ->whereRaw('lower(name) = lower(?)', [(string) $employee->employment_type])->first();
            if ($type) {
                $row['pf_applicable'] ??= (bool) $type->pf_applicable;
                $row['esic_applicable'] ??= (bool) $type->esic_applicable;
            }
            $row['worker_type'] ??= 'Employee';
            $row['nationality'] ??= 'Indian';
        }
        if ($row) {
            DB::table('employees')->where('id', $id)->update($row + ['updated_at' => now()]);
        }
    }

    // ================================================================== probation / confirmation

    /** Most specific active rule for the employee: employment type + grade, then priority. */
    public static function ruleFor(?int $companyId, object $employee): ?object
    {
        if (! $companyId || ! SchemaCache::hasTable('employment_rules')) {
            return null;
        }
        $typeId = DB::table('employment_types')->where('company_id', $companyId)
            ->whereRaw('lower(name) = lower(?)', [(string) $employee->employment_type])->value('id');

        return DB::table('employment_rules')->where('company_id', $companyId)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('employment_type_id')->orWhere('employment_type_id', $typeId ?? 0))
            ->where(fn ($q) => $q->whereNull('grade_id')->orWhere('grade_id', $employee->grade_id ?? 0))
            ->orderByRaw('(employment_type_id is not null) desc, (grade_id is not null) desc, priority asc, id asc')
            ->first();
    }

    /** Set probation end, status and notice period from the rule (never touches confirmed employees). */
    private static function applyProbation(int $id, ApiContext $ctx, bool $creating): void
    {
        $employee = DB::table('employees')->find($id);
        if (! $employee || ! $employee->date_of_joining || $employee->confirmation_status === 'confirmed') {
            return;
        }
        if (! $creating && $employee->confirmation_status === 'extended') {
            return; // an extension was decided by hand
        }
        $rule = self::ruleFor($ctx->companyId, $employee);
        if (! $rule) {
            return;
        }
        $row = (int) $rule->probation_days > 0
            ? ['confirmation_status' => 'on_probation', 'confirmation_date' => null, 'notice_period_days' => (int) $rule->notice_days_probation,
                'probation_end_date' => date('Y-m-d', strtotime($employee->date_of_joining . ' +' . (int) $rule->probation_days . ' days'))]
            : ['confirmation_status' => 'not_applicable', 'probation_end_date' => null, 'confirmation_date' => $employee->date_of_joining,
                'notice_period_days' => (int) $rule->notice_days_confirmed];
        DB::table('employees')->where('id', $id)->update($row + ['updated_at' => now()]);
    }

    private static function confirm(int $id, ModuleEngine $e): string
    {
        $employee = DB::table('employees')->find($id);
        if (! in_array($employee->confirmation_status, ['on_probation', 'extended'], true)) {
            throw ValidationException::withMessages(['_' => 'Only employees on probation can be confirmed.']);
        }
        $rule = self::ruleFor($e->ctx->companyId, $employee);
        DB::table('employees')->where('id', $id)->update([
            'confirmation_status' => 'confirmed', 'confirmation_date' => now()->toDateString(),
            'notice_period_days' => $rule ? (int) $rule->notice_days_confirmed : $employee->notice_period_days, 'updated_at' => now(),
        ]);
        self::insertChange($employee->user_id, now()->toDateString(), ['Confirmation' => 'Confirmed'], ['Confirmation' => 'On probation'], 'Probation completed', $e->ctx);

        return 'Employee confirmed';
    }

    private static function extendProbation(int $id, array $input, ModuleEngine $e): string
    {
        $employee = DB::table('employees')->find($id);
        $days = (int) ($input['days'] ?? 0);
        if ($days < 1) {
            throw ValidationException::withMessages(['days' => 'Enter the number of days to extend by.']);
        }
        $rule = self::ruleFor($e->ctx->companyId, $employee);
        $max = $rule ? (int) $rule->max_extension_days : 90;
        $base = $rule && $employee->date_of_joining ? strtotime($employee->date_of_joining . ' +' . (int) $rule->probation_days . ' days') : strtotime((string) $employee->probation_end_date);
        $newEnd = strtotime(((string) $employee->probation_end_date ?: date('Y-m-d')) . " +{$days} days");
        if ($base && ($newEnd - $base) / 86400 > $max) {
            throw ValidationException::withMessages(['days' => "Probation can be extended by at most {$max} days in total under this rule."]);
        }
        DB::table('employees')->where('id', $id)->update(['confirmation_status' => 'extended', 'probation_end_date' => date('Y-m-d', $newEnd), 'updated_at' => now()]);
        self::insertChange($employee->user_id, now()->toDateString(), ['Probation end' => date('Y-m-d', $newEnd)], ['Probation end' => $employee->probation_end_date],
            trim('Probation extended by ' . $days . ' days. ' . ($input['reason'] ?? '')), $e->ctx);

        return 'Probation extended to ' . date('d M Y', $newEnd);
    }

    // ================================================================== job history / effective-dated changes

    private static function recordHistory(int $employeeId, array $before, array $after, ApiContext $ctx, string $reason): void
    {
        $new = [];
        $old = [];
        foreach (self::JOB_FIELDS as $key => $label) {
            if (array_key_exists($key, $after) && (string) ($before[$key] ?? '') !== (string) ($after[$key] ?? '')) {
                $new[$label] = $after[$key];
                $old[$label] = $before[$key] ?? null;
            }
        }
        if ($new) {
            $userId = (int) DB::table('employees')->where('id', $employeeId)->value('user_id');
            self::insertChange($userId, now()->toDateString(), $new, $old, $reason, $ctx);
        }
    }

    private static function insertChange(int $userId, string $date, array $changes, array $previous, string $reason, ApiContext $ctx): void
    {
        DB::table('employee_job_changes')->insert([
            'company_id' => $ctx->companyId, 'employee_id' => $userId, 'effective_date' => $date,
            'changes' => json_encode($changes), 'previous' => json_encode($previous), 'reason' => mb_substr($reason, 0, 255),
            'status' => 'applied', 'applied_at' => now(), 'created_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private static function jobChanges(): array
    {
        $fields = [
            'employee' => F::user('employee_id'),
            'effectiveDate' => F::date('effective_date'),
            'summary' => F::expr("(select string_agg(j.key || ': ' || coalesce(t.previous::json->>j.key, '—') || ' → ' || coalesce(j.value, '—'), '; ') from json_each_text(t.changes::json) j)"),
            'reason' => F::col('reason'),
            'appliedAt' => F::expr('t.applied_at', 'datetime'),
            'error' => F::expr('t.error'),
        ];
        // the requested values (writable on create only; shown from the stored JSON)
        foreach (self::JOB_FIELDS as $key => $label) {
            $fields[$key] = F::expr("(t.changes::json->>'" . $label . "')", null, true);
            $fields[$key]['options'] = self::jobOptions($key);
        }

        return [
            'title' => 'Job Changes', 'table' => 'employee_job_changes',
            'fields' => $fields,
            'status' => F::statusCol('status', ['scheduled', 'applied', 'cancelled', 'failed']),
            'statusLocked' => true,
            'employee' => 'read',
            'create' => fn (array $input, ModuleEngine $e) => self::scheduleChange($input, $e),
            'update' => function () {
                throw ValidationException::withMessages(['_' => 'A job change cannot be edited. Cancel it and create a new one.']);
            },
            'delete' => function (int $id) {
                if (DB::table('employee_job_changes')->where('id', $id)->value('status') === 'applied') {
                    throw ValidationException::withMessages(['_' => 'Applied job changes are history and cannot be deleted.']);
                }
                DB::table('employee_job_changes')->where('id', $id)->delete();
            },
            'rowActions' => [
                'applyNow' => [
                    'label' => 'Apply now', 'icon' => 'check', 'admin' => true, 'permission' => 'edit-employees',
                    'confirm' => 'Apply this change today instead of on its effective date?',
                    'visible' => fn (array $row) => ($row['status'] ?? '') === 'Scheduled',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $result = self::applyChange((int) $id, $e->ctx);

                        return $result === true ? 'Job change applied' : throw ValidationException::withMessages(['_' => $result]);
                    },
                ],
                'cancel' => [
                    'label' => 'Cancel change', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => 'edit-employees',
                    'confirm' => 'Cancel this scheduled job change?',
                    'visible' => fn (array $row) => ($row['status'] ?? '') === 'Scheduled',
                    'handle' => function (int $id) {
                        DB::table('employee_job_changes')->where('id', $id)->where('status', 'scheduled')->update(['status' => 'cancelled', 'updated_at' => now()]);

                        return 'Job change cancelled';
                    },
                ],
            ],
            'formConfig' => ['labels' => ['employee' => 'Employee', 'effectiveDate' => 'Effective date', 'reason' => 'Reason'], 'locked' => ['employee', 'effectiveDate']],
        ];
    }

    private static function jobOptions(string $key): \Closure
    {
        return match ($key) {
            'department' => self::labels('departments'),
            'designation' => self::labels('designations'),
            'location' => self::labels('branches'),
            'position' => self::labels('positions'),
            'grade' => self::labels('grades'),
            'businessUnit' => self::labels('business_units'),
            'costCentre' => self::labels('cost_centers'),
            'employmentType' => function (ModuleEngine $e) {
                return self::labels('employment_types')($e) ?: ['Full time', 'Part time', 'Contract', 'Intern', 'Probation'];
            },
            'workerType' => fn () => self::WORKER_TYPES,
            default => function (ModuleEngine $e) { // managers: active people of the company
                $q = DB::table('users')->whereIn('id', $e->ctx->companyUserIds)->where('type', '!=', 'superadmin')->where('status', 'active');
                if (($allowed = AccessScope::allowedUserIds($e->ctx)) !== null) {
                    $q->whereIn('id', $allowed ?: [0]);
                }

                return $q->orderBy('name')->limit(500)->pluck('name')->all();
            },
        };
    }

    private static function scheduleChange(array $input, ModuleEngine $e): int
    {
        if ($e->ctx->isEmployee()) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'Employees cannot change job details.');
        }
        if ($e->blank($input['employee'] ?? null)) {
            throw ValidationException::withMessages(['employee' => 'Choose the employee.']);
        }
        $userId = $e->resolveUser((string) $input['employee'], 'employee');
        if (! AccessScope::covers($e->ctx, $userId)) {
            throw ValidationException::withMessages(['employee' => 'That person is outside your access scope.']);
        }
        if (! DB::table('employees')->where('user_id', $userId)->exists()) {
            throw ValidationException::withMessages(['employee' => 'That person has no employee profile.']);
        }
        $date = $e->convert('employee_job_changes', 'effective_date', $input['effectiveDate'] ?? null, 'effectiveDate');
        if (! $date) {
            throw ValidationException::withMessages(['effectiveDate' => 'Effective date is required.']);
        }
        $changes = [];
        foreach (self::JOB_FIELDS as $key => $label) {
            if (! $e->blank($input[$key] ?? null)) {
                $changes[$label] = trim((string) $input[$key]);
            }
        }
        if (! $changes) {
            throw ValidationException::withMessages(['department' => 'Choose at least one job detail to change.']);
        }
        // fail early on unknown references (the real validation runs again when applied)
        $refs = ['department' => 'departments', 'designation' => 'designations', 'location' => 'branches', 'position' => 'positions',
            'grade' => 'grades', 'businessUnit' => 'business_units', 'costCentre' => 'cost_centers'];
        foreach ($refs as $key => $table) {
            if (! $e->blank($input[$key] ?? null)) {
                $e->resolveRef(F::ref($table, 'x', 'r.name', false), (string) $input[$key], $key);
            }
        }
        foreach (['manager', 'functionalManager'] as $key) {
            if (! $e->blank($input[$key] ?? null)) {
                $e->resolveUser((string) $input[$key], $key);
            }
        }
        if (DB::table('employee_job_changes')->where('employee_id', $userId)->where('status', 'scheduled')->where('effective_date', $date)->exists()) {
            throw ValidationException::withMessages(['effectiveDate' => 'This employee already has a scheduled change on that date. Cancel it first.']);
        }

        $id = (int) DB::table('employee_job_changes')->insertGetId([
            'company_id' => $e->ctx->companyId, 'employee_id' => $userId, 'effective_date' => $date,
            'changes' => json_encode($changes), 'reason' => $e->blank($input['reason'] ?? null) ? null : mb_substr(trim((string) $input['reason']), 0, 255),
            'status' => 'scheduled', 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($date <= now()->toDateString()) {
            $result = self::applyChange($id, $e->ctx);
            if ($result !== true) {
                throw ValidationException::withMessages(['_' => $result]); // the transaction rolls the change back
            }
        }

        return $id;
    }

    /** Apply one scheduled change through the employee master (same validation as a manual edit). */
    public static function applyChange(int $changeId, ?ApiContext $ctx = null): true|string
    {
        $change = DB::table('employee_job_changes')->find($changeId);
        if (! $change || $change->status !== 'scheduled') {
            return 'This change is no longer scheduled.';
        }
        $ctx ??= new ApiContext(User::find($change->created_by) ?? User::find($change->company_id));
        $employeeRowId = (int) DB::table('employees')->where('user_id', $change->employee_id)->value('id');
        if (! $employeeRowId) {
            return 'The employee profile no longer exists.';
        }
        $labels = array_flip(self::JOB_FIELDS);
        $input = [];
        foreach (json_decode($change->changes, true) ?: [] as $label => $value) {
            if (isset($labels[$label])) {
                $input[$labels[$label]] = $value;
            }
        }
        $engine = new ModuleEngine($ctx, 'employees', ModuleRegistry::get('employees'));
        $before = $engine->find($employeeRowId);
        try {
            self::$applying = true;
            DB::transaction(fn () => $engine->update($employeeRowId, $input));
        } catch (ValidationException $ex) {
            $message = collect($ex->errors())->flatten()->first() ?? $ex->getMessage();
            DB::table('employee_job_changes')->where('id', $changeId)->update(['status' => 'failed', 'error' => mb_substr($message, 0, 500), 'updated_at' => now()]);

            return $message;
        } finally {
            self::$applying = false;
        }
        $previous = [];
        foreach ($input as $key => $value) {
            $previous[self::JOB_FIELDS[$key]] = $before[$key] ?? null;
        }
        DB::table('employee_job_changes')->where('id', $changeId)->update([
            'status' => 'applied', 'previous' => json_encode($previous), 'applied_at' => now(), 'error' => null, 'updated_at' => now(),
        ]);

        return true;
    }

    /** Apply every scheduled change that is due (daily command). Returns [applied, failed]. */
    public static function applyDue(?int $companyId = null): array
    {
        $applied = $failed = 0;
        $q = DB::table('employee_job_changes')->where('status', 'scheduled')->where('effective_date', '<=', now()->toDateString())
            ->when($companyId, fn ($w) => $w->where('company_id', $companyId))->orderBy('effective_date')->orderBy('id');
        foreach ($q->pluck('id') as $id) {
            self::applyChange((int) $id) === true ? $applied++ : $failed++;
        }

        return [$applied, $failed];
    }

    // ================================================================== profile sections

    private static function sections(array $defs): array
    {
        $section = function (string $title, string $table, array $fields, array $extra = []) {
            $labels = [];
            foreach ($fields as $key => $spec) {
                if ($key !== 'employee' && in_array($spec['kind'], ['col', 'ref', 'bool', 'user'], true)) {
                    $labels[$key] = ucfirst(strtolower(preg_replace('/(?<!^)[A-Z]/', ' $0', $key)));
                }
            }

            return array_replace([
                'title' => $title, 'table' => $table,
                'fields' => ['employee' => F::user('employee_id')] + $fields,
                'status' => F::statusConst('Active'),
                'selfService' => true,
                'formConfig' => ['labels' => ['employee' => 'Employee'] + $labels, 'locked' => ['employee', array_key_first($fields)]],
            ], $extra);
        };
        $notFuture = function (array $row, array $columns) {
            foreach ($columns as $column => $key) {
                if (! empty($row[$column]) && $row[$column] > now()->toDateString()) {
                    throw ValidationException::withMessages([$key => 'This date cannot be in the future.']);
                }
            }
        };
        $order = function (array $row, string $from, string $to, string $key, ?object $old) {
            $start = array_key_exists($from, $row) ? $row[$from] : ($old->{$from} ?? null);
            $end = array_key_exists($to, $row) ? $row[$to] : ($old->{$to} ?? null);
            if ($start !== null && $end !== null && $end < $start) {
                throw ValidationException::withMessages([$key => 'The end cannot be before the start.']);
            }
        };

        $defs['employeeFamily'] = $section('Family Members', 'employee_family', [
            'name' => F::col('name'),
            'relationship' => F::col('relationship', null, ['values' => self::RELATIONS]),
            'dateOfBirth' => F::date('date_of_birth'),
            'gender' => F::col('gender', null, ['values' => ['Male', 'Female', 'Other']]),
            'occupation' => F::col('occupation'),
            'phone' => F::col('phone'),
            'dependent' => F::bool('is_dependent'),
            'nominee' => F::bool('is_nominee'),
            'nomineeShare' => F::ranged('nominee_share', 0, 100),
        ], ['derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($notFuture) {
            $notFuture($row, ['date_of_birth' => 'dateOfBirth']);
            $old = $id ? DB::table('employee_family')->find($id) : null;
            $nominee = array_key_exists('is_nominee', $row) ? $row['is_nominee'] : (bool) ($old->is_nominee ?? false);
            $share = array_key_exists('nominee_share', $row) ? $row['nominee_share'] : ($old->nominee_share ?? null);
            if (! $nominee && $share) {
                throw ValidationException::withMessages(['nomineeShare' => 'Only a nominee can have a nomination share.']);
            }
            if ($nominee && $share) {
                $owner = $row['employee_id'] ?? ($old->employee_id ?? null);
                $others = (float) DB::table('employee_family')->where('employee_id', $owner)->where('is_nominee', true)
                    ->when($id, fn ($q) => $q->where('id', '!=', $id))->sum('nominee_share');
                if ($others + (float) $share > 100) {
                    throw ValidationException::withMessages(['nomineeShare' => 'Nomination shares cannot add up to more than 100% (' . (100 - $others) . '% left).']);
                }
            }

            return $row;
        }]);
        $defs['employeeFamily']['formConfig']['labels']['nomineeShare'] = 'Nomination share (%)';

        $defs['employeeEducation'] = $section('Education', 'employee_education', [
            'qualification' => F::col('qualification'),
            'level' => F::col('level', null, ['values' => ['10th', '12th', 'Diploma', 'Graduate', 'Post Graduate', 'Doctorate', 'Certificate', 'Other']]),
            'institution' => F::col('institution'),
            'boardUniversity' => F::col('board_university'),
            'specialization' => F::col('specialization'),
            'startYear' => F::ranged('start_year', 1950, 2100, true),
            'endYear' => F::ranged('end_year', 1950, 2100, true),
            'score' => F::col('score'),
        ], ['derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($order) {
            $order($row, 'start_year', 'end_year', 'endYear', $id ? DB::table('employee_education')->find($id) : null);

            return $row;
        }]);

        $defs['employeeExperience'] = $section('Previous Employment', 'employee_experience', [
            'companyName' => F::col('company_name'),
            'designation' => F::col('designation'),
            'startDate' => F::date('start_date'),
            'endDate' => F::date('end_date'),
            'lastCtc' => F::ranged('last_ctc', 0, 999999999999),
            'reasonForLeaving' => F::col('reason_for_leaving'),
            'referenceContact' => F::col('reference_contact'),
        ], ['derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($order, $notFuture) {
            $notFuture($row, ['start_date' => 'startDate', 'end_date' => 'endDate']);
            $order($row, 'start_date', 'end_date', 'endDate', $id ? DB::table('employee_experience')->find($id) : null);

            return $row;
        }]);
        $defs['employeeExperience']['formConfig']['labels']['lastCtc'] = 'Last annual CTC (₹)';

        $defs['employeeCertifications'] = $section('Certifications', 'employee_certifications', [
            'name' => F::col('name'),
            'issuedBy' => F::col('issued_by'),
            'issueDate' => F::date('issue_date'),
            'expiryDate' => F::date('expiry_date'),
            'credentialId' => F::col('credential_id'),
        ], [
            'status' => F::statusExpr("case when t.expiry_date is null then 'No expiry' when t.expiry_date < current_date then 'Expired' when t.expiry_date < current_date + 30 then 'Expiring soon' else 'Valid' end",
                ['Valid', 'Expiring soon', 'Expired', 'No expiry']),
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($order, $notFuture) {
                $notFuture($row, ['issue_date' => 'issueDate']);
                $order($row, 'issue_date', 'expiry_date', 'expiryDate', $id ? DB::table('employee_certifications')->find($id) : null);

                return $row;
            },
        ]);

        $defs['employeeSkills'] = $section('Skill Matrix', 'employee_skills', [
            'skill' => F::col('skill'),
            'category' => F::col('category', null, ['values' => ['Technical', 'Functional', 'Soft skill', 'Language', 'Tool', 'Domain']]),
            'proficiency' => F::ranged('proficiency', 1, 5, true),
            'level' => F::expr("case t.proficiency when 1 then 'Beginner' when 2 then 'Elementary' when 3 then 'Intermediate' when 4 then 'Advanced' else 'Expert' end"),
            'yearsExperience' => F::ranged('years_experience', 0, 60),
            'primary' => F::bool('is_primary'),
        ], ['unique' => [['employee_id', 'skill']]]);
        $defs['employeeSkills']['formConfig']['labels']['proficiency'] = 'Proficiency (1 beginner – 5 expert)';

        $defs['emergencyContacts'] = $section('Emergency Contacts', 'employee_emergency_contacts', [
            'name' => F::col('name'),
            'relationship' => F::col('relationship', null, ['values' => self::RELATIONS]),
            'phone' => F::col('phone'),
            'alternatePhone' => F::col('alternate_phone'),
            'address' => F::col('address'),
            'primary' => F::bool('is_primary'),
        ], [
            'derive' => function (array $row) {
                foreach (['phone', 'alternate_phone'] as $column) {
                    if (! empty($row[$column])) {
                        $digits = preg_replace('/[\s()-]/', '', (string) $row[$column]);
                        if (! preg_match('/^\+?[0-9]{8,15}$/', $digits)) {
                            throw ValidationException::withMessages([$column === 'phone' ? 'phone' : 'alternatePhone' => 'Enter a valid phone number.']);
                        }
                        $row[$column] = $digits;
                    }
                }

                return $row;
            },
            // one primary contact per employee
            'afterSave' => function (int $id, array $input, bool $creating, ModuleEngine $e) {
                $row = DB::table('employee_emergency_contacts')->find($id);
                if ($row && $row->is_primary) {
                    DB::table('employee_emergency_contacts')->where('employee_id', $row->employee_id)->where('id', '!=', $id)->update(['is_primary' => false]);
                }
            },
        ]);

        return $defs;
    }

    // ================================================================== numbering series

    private static function numberingSeries(): array
    {
        $def = [
            'title' => 'Numbering Series', 'table' => 'numbering_series',
            'employee' => 'hidden',
            'fields' => [
                'name' => F::col('name'),
                // Phase 2: + legal entity, business unit and employee category scopes
                'scope' => F::col('scope', null, ['values' => self::seriesScopes()]),
                'legalEntity' => F::ref('legal_entities', 'legal_entity_id', 'r.name', false),
                'businessUnit' => F::ref('business_units', 'business_unit_id', 'r.name', false),
                'branch' => F::ref('branches', 'branch_id', 'r.name', false),
                'department' => F::ref('departments', 'department_id', 'r.name', false),
                'category' => F::col('employment_type', null, ['options' => self::categoryOptions()]),
                'used' => F::expr('(select count(*) from employee_codes_used u where u.numbering_series_id = t.id)', 'int'),
                'prefix' => F::col('prefix', null, ['upper' => true]),
                'suffix' => F::col('suffix', null, ['upper' => true]),
                'padding' => F::ranged('padding', 1, 10, true),
                'nextNumber' => F::ranged('next_number', 1, 99999999, true),
                'preview' => F::expr("t.prefix || lpad(t.next_number::text, t.padding, '0') || coalesce(t.suffix, '')"),
            ],
            'status' => F::statusCol('status', OrgSetup::ACTIVE),
            'unique' => [['name']],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $old = $id ? DB::table('numbering_series')->find($id) : null;
                $scope = $row['scope'] ?? ($old->scope ?? 'company');
                $row['scope'] = $scope;
                $v2 = SchemaCache::hasColumn('numbering_series', 'employment_type');
                // scope → the one id column it needs; the other scope columns are cleared
                $need = ['branch' => ['branch_id', 'branch', 'branch'], 'department' => ['department_id', 'department', 'department'],
                    'legal_entity' => ['legal_entity_id', 'legalEntity', 'legal entity'], 'business_unit' => ['business_unit_id', 'businessUnit', 'business unit']];
                foreach ($need as $s => [$col]) {
                    if ($s !== $scope && ($v2 || in_array($s, ['branch', 'department'], true))) {
                        $row[$col] = null;
                    }
                }
                if (isset($need[$scope])) {
                    [$col, $key, $label] = $need[$scope];
                    if (empty($row[$col] ?? $old->{$col} ?? null)) {
                        throw ValidationException::withMessages([$key => "Choose the {$label} this series numbers."]);
                    }
                }
                if ($v2) {
                    if (array_key_exists('employment_type', $row)) {
                        $row['employment_type'] = trim((string) $row['employment_type']) ?: null;
                    }
                    $category = array_key_exists('employment_type', $row) ? $row['employment_type'] : ($old->employment_type ?? null);
                    if ($scope === 'employee_category' && ! $category) {
                        throw ValidationException::withMessages(['category' => 'Choose the employee category this series numbers.']);
                    }
                }
                $prefix = $row['prefix'] ?? ($old->prefix ?? '');
                if ($prefix !== '' && ! preg_match('/^[A-Z0-9\/_.-]{1,20}$/', $prefix)) {
                    throw ValidationException::withMessages(['prefix' => 'Use up to 20 letters, digits, / _ . or -.']);
                }
                $status = $row['status'] ?? ($old->status ?? 'active');
                if ($status === 'active') {
                    // one active series per exact target (scope + its entity + category filter)
                    $val = fn (string $col) => array_key_exists($col, $row) ? $row[$col] : ($old->{$col} ?? null);
                    $q = DB::table('numbering_series')->where('company_id', $e->ctx->companyId)->where('status', 'active')
                        ->where('scope', $scope)
                        ->when($id, fn ($q) => $q->where('id', '!=', $id));
                    foreach (array_merge(['branch_id', 'department_id'], $v2 ? ['legal_entity_id', 'business_unit_id'] : []) as $col) {
                        $q->where($col, $val($col));
                    }
                    if ($v2) {
                        $category = $val('employment_type');
                        $category
                            ? $q->whereRaw('lower(employment_type) = ?', [mb_strtolower($category)])
                            : $q->where(fn ($w) => $w->whereNull('employment_type')->orWhere('employment_type', ''));
                    }
                    if ($q->exists()) {
                        $what = str_replace('_', ' ', $scope) . ($v2 && $val('employment_type') ? ' and category' : '');
                        throw ValidationException::withMessages(['scope' => "An active series already exists for this {$what}. Deactivate it first."]);
                    }
                }

                return $row;
            },
            'formConfig' => ['labels' => ['name' => 'Name', 'scope' => 'Applies to', 'legalEntity' => 'Legal entity', 'businessUnit' => 'Business unit',
                'branch' => 'Branch', 'department' => 'Department', 'category' => 'Employee category',
                'prefix' => 'Prefix', 'suffix' => 'Suffix', 'padding' => 'Digits', 'nextNumber' => 'Next number'], 'locked' => ['name', 'scope']],
        ];
        if (SchemaCache::hasTable('employee_codes_used')) {
            // the real next ID: the first number from next_number whose code was never used
            $fmt = "t.prefix || lpad(n::text, t.padding, '0') || coalesce(t.suffix, '')";
            $def['fields']['preview'] = F::expr("coalesce((select {$fmt} from generate_series(t.next_number, t.next_number + 1000) n"
                . " where not exists (select 1 from employee_codes_used u where u.code = {$fmt})"
                . " and not exists (select 1 from employees x where x.employee_id = {$fmt}) order by n limit 1),"
                . " t.prefix || lpad(t.next_number::text, t.padding, '0') || coalesce(t.suffix, ''))");
        }
        if (! SchemaCache::hasColumn('numbering_series', 'employment_type')) {
            // database not migrated yet (2026_12_22_000001): keep the previous company / branch / department form
            unset($def['fields']['legalEntity'], $def['fields']['businessUnit'], $def['fields']['category'], $def['fields']['used'],
                $def['formConfig']['labels']['legalEntity'], $def['formConfig']['labels']['businessUnit'], $def['formConfig']['labels']['category']);
            $def['fields']['scope'] = F::col('scope', null, ['values' => ['company', 'branch', 'department']]);
        }

        return $def;
    }

    /** "Applies to" values (stored raw, shown humanised: Legal Entity, Business Unit, Employee Category). */
    private static function seriesScopes(): array
    {
        return ['company', 'legal_entity', 'business_unit', 'branch', 'department', 'employee_category'];
    }

    /** Employee categories = the company's employment types (or the built-in list when none). */
    private static function categoryOptions(): \Closure
    {
        return function (ModuleEngine $e) {
            $own = self::labels('employment_types')($e);

            return $own ?: ['Full time', 'Part time', 'Contract', 'Intern', 'Probation']; // = the employee form's built-in list
        };
    }

    private static function labels(string $table): \Closure
    {
        return function (ModuleEngine $e) use ($table) {
            $q = DB::table("{$table} as r");
            $e->applyTenantScope($q, $table, 'r');
            if (SchemaCache::hasColumn($table, 'status')) {
                $q->where('r.status', 'active');
            }

            return $q->orderBy('r.name')->limit(500)->pluck('r.name')->filter()->unique()->values()->all();
        };
    }
}
