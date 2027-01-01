<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Employee Document Management + Letter Management (applied after EmployeeMaster).
 *
 *   employeeDocuments  digital employee file: typed / categorised uploads, versions, verification,
 *                      expiry tracking, access levels (employee | hr | restricted), masked numbers
 *   letterTemplates    company letter templates with merge fields ({{employee.name}} …)
 *   letters            letters generated from a template: draft → issued (numbered, PDF stored in the
 *                      employee file) → e-mailed → acknowledged by the employee (typed-name e-sign)
 * Files live on a private disk (S3 when the company storage is S3, otherwise storage/app/private).
 */
class DocumentCenter
{
    public const ACCESS = ['employee' => 'Employee & HR', 'hr' => 'HR only', 'restricted' => 'Restricted (medical)'];

    public const LETTER_TYPES = [
        'offer' => ['Offer Letter', 'OFR'], 'appointment' => ['Appointment Letter', 'APT'], 'confirmation' => ['Confirmation Letter', 'CNF'],
        'promotion' => ['Promotion Letter', 'PRM'], 'transfer' => ['Transfer Letter', 'TRF'], 'increment' => ['Increment Letter', 'INC'],
        'salary_revision' => ['Salary Revision Letter', 'SRV'], 'warning' => ['Warning Letter', 'WRN'], 'experience' => ['Experience Letter', 'EXP'],
        'relieving' => ['Relieving Letter', 'REL'], 'other' => ['Letter', 'LTR'],
    ];

    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt'];

    public const CATEGORIES = ['Recruitment', 'Employee', 'Payroll', 'Compliance', 'Performance', 'Travel', 'Expenses', 'Assets', 'Helpdesk'];

    /** name => [category, required, requires expiry, default access] */
    public const TYPES = [
        'Aadhaar Card' => ['Compliance', true, false, 'employee'], 'PAN Card' => ['Compliance', true, false, 'employee'],
        'Passport' => ['Employee', false, true, 'employee'], 'Driving Licence' => ['Employee', false, true, 'employee'],
        'Photograph' => ['Employee', false, false, 'employee'], 'Bank Proof' => ['Payroll', false, false, 'employee'],
        'Educational Certificate' => ['Employee', false, false, 'employee'], 'Experience Certificate' => ['Employee', false, false, 'employee'],
        'PF / ESIC Document' => ['Compliance', false, false, 'employee'], 'Salary Document' => ['Payroll', false, false, 'employee'],
        'Offer Letter' => ['Recruitment', false, false, 'employee'], 'Appointment Letter' => ['Employee', false, false, 'employee'],
        'Confirmation Letter' => ['Employee', false, false, 'employee'], 'Promotion Letter' => ['Employee', false, false, 'employee'],
        'Transfer Letter' => ['Employee', false, false, 'employee'], 'Increment Letter' => ['Payroll', false, false, 'employee'],
        'Salary Revision Letter' => ['Payroll', false, false, 'employee'], 'Warning Letter' => ['Employee', false, false, 'employee'],
        'Experience Letter' => ['Employee', false, false, 'employee'], 'Relieving Letter' => ['Employee', false, false, 'employee'],
        'Performance Document' => ['Performance', false, false, 'employee'], 'Exit Document' => ['Employee', false, false, 'hr'],
        'Signed HR Policy' => ['Compliance', false, false, 'employee'], 'Employee Agreement' => ['Employee', false, false, 'employee'],
        'Medical Record' => ['Employee', false, false, 'restricted'], 'Asset Acknowledgement' => ['Assets', false, false, 'employee'],
        'Background Verification' => ['Recruitment', false, false, 'hr'],
    ];

    /** File metadata of the upload being created (set by DocumentController before ModuleEngine::create). */
    public static ?array $pendingFile = null;

    public static function ready(): bool
    {
        return SchemaCache::hasTable('letters') && SchemaCache::hasColumn('employee_documents', 'access_level');
    }

    /** Default document categories and types of a company (idempotent). */
    public static function ensureDefaults(int $companyId): void
    {
        $now = now();
        $categoryIds = [];
        foreach (self::CATEGORIES as $i => $name) {
            $id = DB::table('document_categories')->where('created_by', $companyId)->whereRaw('lower(name) = lower(?)', [$name])->value('id');
            if (! $id) {
                $row = ['name' => $name, 'description' => "{$name} documents", 'created_by' => $companyId, 'created_at' => $now, 'updated_at' => $now];
                foreach (['sort_order' => $i + 1, 'status' => 'active', 'is_mandatory' => false, 'color' => '#2d8cf0', 'icon' => 'folder'] as $col => $val) {
                    if (SchemaCache::hasColumn('document_categories', $col)) {
                        $row[$col] = $val;
                    }
                }
                $id = DB::table('document_categories')->insertGetId($row);
            }
            $categoryIds[$name] = (int) $id;
        }
        foreach (self::TYPES as $name => [$category, $required, $expiry, $access]) {
            $existing = DB::table('document_types')->where('created_by', $companyId)->whereRaw('lower(name) = lower(?)', [$name])->first();
            if ($existing) {
                // types created before document management: give them their category and access defaults
                if (! $existing->category_id) {
                    DB::table('document_types')->where('id', $existing->id)->update(['category_id' => $categoryIds[$category] ?? null,
                        'requires_expiry' => $expiry || (bool) $existing->requires_expiry, 'default_access' => $access, 'updated_at' => $now]);
                }
                continue;
            }
            DB::table('document_types')->insert([
                'name' => $name, 'is_required' => $required, 'description' => null, 'category_id' => $categoryIds[$category] ?? null,
                'requires_expiry' => $expiry, 'default_access' => $access, 'created_by' => $companyId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $defs['employeeDocuments'] = self::documentsDef();
        $defs['letterTemplates'] = self::templatesDef();
        $defs['letters'] = self::lettersDef();
        if (isset($defs['documentTypes']) && SchemaCache::hasColumn('document_types', 'requires_expiry')) {
            $defs['documentTypes']['fields'] += [
                'category' => F::ref('document_categories', 'category_id', 'r.name', false),
                'mandatory' => F::bool('is_required'),
                'requiresExpiry' => F::bool('requires_expiry'),
                'defaultAccess' => F::expr("case t.default_access when 'hr' then 'HR only' when 'restricted' then 'Restricted (medical)' else 'Employee & HR' end", null, true)
                    + ['options' => fn () => array_values(self::ACCESS)],
            ];
            $defs['documentTypes']['derive'] = function (array $row, array $input) {
                if (array_key_exists('defaultAccess', $input) && ($key = self::accessKey($input['defaultAccess']))) {
                    $row['default_access'] = $key;
                }

                return $row;
            };
        }

        return $defs;
    }

    public static function disk(): string
    {
        try {
            $active = \App\Services\StorageConfigService::getActiveDisk();
        } catch (\Throwable) {
            $active = 'local';
        }

        // never a public disk: these are personal files (private objects when a bucket is configured)
        if (in_array($active, ['s3', 'wasabi'], true) && config("filesystems.disks.{$active}-private")) {
            return "{$active}-private";
        }

        return $active === 's3' ? 's3' : 'local';
    }

    // ================================================================== employee documents

    private static function documentsDef(): array
    {
        $accessLabel = "case t.access_level when 'hr' then 'HR only' when 'restricted' then 'Restricted (medical)' else 'Employee & HR' end";

        return [
            'title' => 'Employee Documents', 'table' => 'employee_documents', 'self' => 'employee_id',
            'selfService' => true,
            'scope' => function ($q, ModuleEngine $e) {
                $e->applyTenantScope($q, 'employee_documents', 't');
                $q->where('t.is_current', true);
                if ($e->ctx->isEmployee()) {
                    $q->where('t.access_level', 'employee'); // HR-only and medical files stay with HR
                } elseif ($e->ctx->support || ($e->ctx->isStaff() && ! $e->ctx->can('view-employee-medical'))) {
                    $q->where('t.access_level', '!=', 'restricted');
                }
            },
            'fields' => [
                'employee' => F::user('employee_id'),
                'title' => F::col('title'),
                'documentType' => F::ref('document_types', 'document_type_id', 'r.name', false),
                'category' => F::ref('document_categories', 'category_id', 'r.name', false),
                'documentNumber' => F::col('document_number', null, ['upper' => true]),
                'issueDate' => F::date('issue_date'),
                'expiryDate' => F::date('expiry_date'),
                'accessLevel' => F::expr($accessLabel, null, true) + ['options' => fn () => array_values(self::ACCESS)],
                'expiry' => F::expr("case when t.expiry_date is null then 'No expiry' when t.expiry_date < current_date then 'Expired' when t.expiry_date <= current_date + 30 then 'Expiring soon' else 'Valid' end"),
                'fileName' => F::expr('t.file_name'),
                'size' => F::expr("case when t.file_size >= 1048576 then round(t.file_size / 1048576.0, 1) || ' MB' when t.file_size >= 1024 then round(t.file_size / 1024.0) || ' KB' when t.file_size > 0 then t.file_size || ' B' else '—' end"),
                'version' => F::expr('t.version', 'int'),
                'uploadedBy' => F::expr('(select u.name from users u where u.id = t.uploaded_by)'),
                'uploadedOn' => F::expr('t.created_at', 'date'),
                'verifiedBy' => F::expr('(select u.name from users u where u.id = t.verified_by)'),
                'rejectionReason' => F::expr('t.rejection_reason'),
                'notes' => F::col('notes'),
            ],
            'status' => F::statusCol('verification_status', ['pending', 'verified', 'rejected']),
            'statusLocked' => true,
            'dateFilter' => ['column' => 'expiry_date', 'label' => 'Expiry'],
            'sensitive' => ['documentNumber' => ['mask', 'view-sensitive-employee-data']],
            'create' => fn (array $input, ModuleEngine $e) => self::createDocument($input, $e),
            'update' => fn (int $id, array $input, ModuleEngine $e) => self::updateDocument($id, $input, $e),
            'delete' => function (int $id, ModuleEngine $e) {
                $doc = DB::table('employee_documents')->find($id);
                if ($e->ctx->isEmployee() && $doc->verification_status === 'verified') {
                    throw ValidationException::withMessages(['_' => 'Verified documents can only be removed by HR.']);
                }
                if (DB::table('letters')->where('document_id', $id)->whereNotIn('status', ['cancelled'])->exists()) {
                    throw ValidationException::withMessages(['_' => 'This file belongs to an issued letter. Cancel the letter instead.']);
                }
                // soft delete the whole version chain (files stay for the audit trail)
                DB::table('employee_documents')->whereIn('id', self::chainIds($id))->update(['deleted_at' => now()]);
            },
            'rowActions' => [
                'download' => [
                    'label' => 'Download', 'icon' => 'download', 'ability' => 'read',
                    'handle' => fn (int $id) => ['message' => 'Downloading…', 'data' => ['download' => "/employee-documents/{$id}/download",
                        'fileName' => (string) DB::table('employee_documents')->where('id', $id)->value('file_name')]],
                ],
                'verify' => [
                    'label' => 'Verify', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => 'edit-employees',
                    'visible' => fn (array $row) => ($row['status'] ?? '') !== 'Verified',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        DB::table('employee_documents')->where('id', $id)->update(['verification_status' => 'verified', 'verified_by' => $e->ctx->user->id,
                            'verified_at' => now(), 'rejection_reason' => null, 'updated_at' => now()]);

                        return 'Document verified';
                    },
                ],
                'reject' => [
                    'label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => 'edit-employees',
                    'fields' => [F::field('reason', 'Reason (shown to the employee)', 'textarea', ['required' => true])],
                    'visible' => fn (array $row) => ($row['status'] ?? '') === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $reason = trim((string) ($input['reason'] ?? ''));
                        if ($reason === '') {
                            throw ValidationException::withMessages(['reason' => 'Tell the employee why the document was rejected.']);
                        }
                        DB::table('employee_documents')->where('id', $id)->update(['verification_status' => 'rejected', 'verified_by' => $e->ctx->user->id,
                            'verified_at' => now(), 'rejection_reason' => mb_substr($reason, 0, 255), 'updated_at' => now()]);

                        return 'Document rejected — the employee can upload a new version';
                    },
                ],
            ],
            'formConfig' => ['labels' => ['title' => 'Title', 'documentType' => 'Document type', 'category' => 'Category',
                'documentNumber' => 'Document number', 'issueDate' => 'Issue date', 'expiryDate' => 'Expiry date', 'notes' => 'Notes'], 'locked' => []],
        ];
    }

    /** Access level label / key → stored key. */
    private static function accessKey(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        foreach (self::ACCESS as $key => $label) {
            if (strcasecmp(trim((string) $value), $key) === 0 || strcasecmp(trim((string) $value), $label) === 0) {
                return $key;
            }
        }
        throw ValidationException::withMessages(['accessLevel' => 'Choose ' . implode(', ', self::ACCESS) . '.']);
    }

    private static function createDocument(array $input, ModuleEngine $e): int
    {
        $file = self::$pendingFile;
        if (! $file) {
            throw ValidationException::withMessages(['file' => 'Attach the file to upload (use the Upload button).']);
        }
        $row = $e->toDbRow(array_intersect_key($input, array_flip(['employee', 'title', 'documentType', 'category', 'documentNumber', 'issueDate', 'expiryDate', 'notes'])), true);
        if (empty($row['employee_id'])) {
            throw ValidationException::withMessages(['employee' => 'Choose the employee.']);
        }
        $type = ! empty($row['document_type_id']) ? DB::table('document_types')->find($row['document_type_id']) : null;
        $row['category_id'] ??= $type->category_id ?? null;
        $row['title'] ??= $type->name ?? pathinfo($file['name'], PATHINFO_FILENAME);
        if ($type && $type->requires_expiry && empty($row['expiry_date'])) {
            throw ValidationException::withMessages(['expiryDate' => "{$type->name} needs an expiry date."]);
        }
        self::assertDates($row['issue_date'] ?? null, $row['expiry_date'] ?? null);
        $access = $e->ctx->isEmployee() ? 'employee' : (self::accessKey($input['accessLevel'] ?? null) ?? ($type->default_access ?? 'employee'));
        if ($access === 'restricted' && $e->ctx->isStaff() && ! $e->ctx->can('view-employee-medical')) {
            throw ValidationException::withMessages(['accessLevel' => 'You need access to medical data to file restricted documents.']);
        }
        $trusted = ! $e->ctx->isEmployee() && ($file['source'] ?? 'upload') !== 'self';

        return (int) DB::table('employee_documents')->insertGetId($row + [
            'company_id' => $e->ctx->companyId, 'file_path' => $file['path'], 'file_name' => $file['name'], 'mime_type' => $file['mime'],
            'file_size' => $file['size'], 'disk' => $file['disk'], 'checksum' => $file['checksum'], 'version' => $file['version'] ?? 1,
            'previous_id' => $file['previous_id'] ?? null, 'is_current' => true, 'access_level' => $access,
            'verification_status' => $trusted ? 'verified' : 'pending', 'verified_by' => $trusted ? $e->ctx->user->id : null,
            'verified_at' => $trusted ? now() : null, 'uploaded_by' => $e->ctx->user->id, 'source' => $file['source'] ?? 'upload',
            'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private static function updateDocument(int $id, array $input, ModuleEngine $e): void
    {
        $doc = DB::table('employee_documents')->find($id);
        if ($e->ctx->isEmployee() && $doc->verification_status === 'verified') {
            throw ValidationException::withMessages(['_' => 'Verified documents can only be changed by HR. Upload a new version instead.']);
        }
        unset($input['employee']); // a file never moves to another person
        $row = $e->toDbRow(array_intersect_key($input, array_flip(['title', 'documentType', 'category', 'documentNumber', 'issueDate', 'expiryDate', 'notes'])), false, $id);
        if (array_key_exists('accessLevel', $input) && ! $e->ctx->isEmployee()) {
            $access = self::accessKey($input['accessLevel']);
            if ($access === 'restricted' && $e->ctx->isStaff() && ! $e->ctx->can('view-employee-medical')) {
                throw ValidationException::withMessages(['accessLevel' => 'You need access to medical data to restrict documents.']);
            }
            if ($access) {
                $row['access_level'] = $access;
            }
        }
        self::assertDates($row['issue_date'] ?? $doc->issue_date, array_key_exists('expiry_date', $row) ? $row['expiry_date'] : $doc->expiry_date);
        if ($e->ctx->isEmployee() && $row) {
            $row['verification_status'] = 'pending'; // employee edits are re-checked
        }
        if ($row) {
            DB::table('employee_documents')->where('id', $id)->update($row + ['updated_at' => now()]);
        }
    }

    private static function assertDates(?string $issue, ?string $expiry): void
    {
        if ($issue && $issue > now()->toDateString()) {
            throw ValidationException::withMessages(['issueDate' => 'The issue date cannot be in the future.']);
        }
        if ($issue && $expiry && $expiry < $issue) {
            throw ValidationException::withMessages(['expiryDate' => 'The expiry date cannot be before the issue date.']);
        }
    }

    /** Every row of a document's version chain (oldest first). */
    public static function chainIds(int $id): array
    {
        $root = $id;
        $guard = 0;
        while (($prev = DB::table('employee_documents')->where('id', $root)->value('previous_id')) && $guard++ < 500) {
            $root = (int) $prev;
        }
        $ids = [$root];
        $cursor = $root;
        $guard = 0;
        while (($next = DB::table('employee_documents')->where('previous_id', $cursor)->value('id')) && $guard++ < 500) {
            $ids[] = $cursor = (int) $next;
        }

        return $ids;
    }

    /** Store an uploaded file privately; returns the metadata expected by createDocument(). */
    public static function storeUpload(\Illuminate\Http\UploadedFile $file, ?int $companyId, int $employeeId, int $maxMb): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, self::EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => 'Allowed file types: ' . strtoupper(implode(', ', self::EXTENSIONS)) . '.']);
        }
        if ($file->getSize() > $maxMb * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => "Files can be at most {$maxMb} MB."]);
        }
        $mime = (string) $file->getMimeType();
        $images = ['jpg', 'jpeg', 'png', 'webp'];
        if ((in_array($ext, $images, true) && ! str_starts_with($mime, 'image/')) || ($ext === 'pdf' && $mime !== 'application/pdf')) {
            throw ValidationException::withMessages(['file' => 'The file content does not match its .' . $ext . ' extension.']);
        }
        TenantAdmin::assertStorage((int) $companyId, (int) $file->getSize());   // plan storage quota
        $disk = self::disk();
        $path = $file->storeAs("employee-documents/{$companyId}/{$employeeId}", Str::uuid() . '.' . $ext, $disk);
        if (! $path) {
            throw ValidationException::withMessages(['file' => 'The file could not be stored.']);
        }

        return ['path' => $path, 'name' => mb_substr($file->getClientOriginalName(), 0, 255), 'mime' => $mime, 'size' => (int) $file->getSize(),
            'disk' => $disk, 'checksum' => hash_file('sha256', $file->getRealPath())];
    }

    /** Store generated content (letter PDFs). */
    public static function storeContent(string $content, string $fileName, ?int $companyId, int $employeeId): array
    {
        $disk = self::disk();
        $path = "employee-documents/{$companyId}/{$employeeId}/" . Str::uuid() . '.pdf';
        Storage::disk($disk)->put($path, $content);

        return ['path' => $path, 'name' => $fileName, 'mime' => 'application/pdf', 'size' => strlen($content), 'disk' => $disk,
            'checksum' => hash('sha256', $content)];
    }

    // ================================================================== letter templates

    private static function templatesDef(): array
    {
        $types = array_keys(self::LETTER_TYPES);

        return [
            'title' => 'Letter Templates', 'table' => 'letter_templates', 'employee' => 'hidden',
            'fields' => [
                'name' => F::col('name'),
                'letterType' => F::col('letter_type', null, ['values' => $types]),
                'subject' => F::col('subject'),
                'body' => F::col('body'),
                'requiresAcknowledgement' => F::bool('requires_acknowledgement'),
                'signatoryName' => F::col('signatory_name'),
                'signatoryDesignation' => F::col('signatory_designation'),
                'letters' => F::expr('(select count(*) from letters l where l.template_id = t.id)', 'int'),
            ],
            'status' => F::statusCol('status', OrgSetup::ACTIVE),
            'unique' => [['name']],
            'derive' => function (array $row) {
                foreach (['body', 'subject'] as $column) {
                    if (array_key_exists($column, $row) && $row[$column] !== null) {
                        if ($column === 'body') {
                            $row['body'] = LetterRenderer::sanitize((string) $row['body']);
                            if (trim(strip_tags($row['body'])) === '') {
                                throw ValidationException::withMessages(['body' => 'The letter body is empty.']);
                            }
                        }
                        $unknown = LetterRenderer::unknownPlaceholders((string) $row[$column]);
                        if ($unknown) {
                            throw ValidationException::withMessages([$column => 'Unknown merge field(s): ' . implode(', ', $unknown) . '. Use the merge field list, or custom.<name> for values typed when generating.']);
                        }
                    }
                }

                return $row;
            },
            'formConfig' => ['labels' => ['name' => 'Name', 'letterType' => 'Letter type', 'subject' => 'Subject', 'body' => 'Body',
                'requiresAcknowledgement' => 'Employee must acknowledge', 'signatoryName' => 'Signatory name', 'signatoryDesignation' => 'Signatory designation'],
                'locked' => ['name', 'letterType', 'body']],
        ];
    }

    /** Create the built-in templates the company does not have yet. Returns how many were added. */
    public static function installDefaultTemplates(ApiContext $ctx): int
    {
        $added = 0;
        foreach (LetterRenderer::DEFAULTS as $type => [$subject, $body]) {
            $name = self::LETTER_TYPES[$type][0];
            if (DB::table('letter_templates')->where('company_id', $ctx->companyId)->whereRaw('lower(name) = lower(?)', [$name])->exists()) {
                continue;
            }
            DB::table('letter_templates')->insert([
                'company_id' => $ctx->companyId, 'name' => $name, 'letter_type' => $type, 'subject' => $subject, 'body' => $body,
                'requires_acknowledgement' => ! in_array($type, ['experience', 'relieving'], true), 'is_default' => true, 'status' => 'active',
                'created_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $added++;
        }

        return $added;
    }

    // ================================================================== letters

    private static function lettersDef(): array
    {
        return [
            'title' => 'Letters', 'table' => 'letters',
            'employee' => 'read',
            'scope' => function ($q, ModuleEngine $e) {
                $e->applyTenantScope($q, 'letters', 't');
                if ($e->ctx->isEmployee()) {
                    $q->whereIn('t.status', ['issued', 'sent', 'acknowledged']); // drafts and cancelled letters stay with HR
                }
            },
            'fields' => [
                'employee' => F::user('employee_id'),
                'template' => F::ref('letter_templates', 'template_id', 'r.name', false),
                'letterType' => F::expr("initcap(replace(t.letter_type, '_', ' '))"),
                'letterNumber' => F::expr('t.letter_number'),
                'subject' => F::expr('t.subject'),
                'extra' => F::expr("coalesce((select string_agg(j.key || ' = ' || j.value, E'\\n' order by j.key) from json_each_text(case when json_typeof(t.extra::json) = 'object' then t.extra::json else '{}'::json end) j where j.key not like '\\_\\_%'), '')", null, true),
                'missing' => F::expr("coalesce(case when json_typeof(t.extra::json) = 'object' then t.extra::json->>'__missing' end, '')"),
                'issuedAt' => F::expr('t.issued_at', 'date'),
                'sentTo' => F::expr('t.sent_to'),
                'acknowledgedAt' => F::expr('t.acknowledged_at', 'datetime'),
                'acknowledgedAs' => F::expr('t.ack_name'),
            ],
            'status' => F::statusCol('status', ['draft', 'issued', 'sent', 'acknowledged', 'cancelled']),
            'statusLocked' => true,
            'create' => fn (array $input, ModuleEngine $e) => LetterService::draft(null, $input, $e),
            'update' => fn (int $id, array $input, ModuleEngine $e) => LetterService::draft($id, $input, $e),
            'delete' => function (int $id) {
                if (! in_array(DB::table('letters')->where('id', $id)->value('status'), ['draft', 'cancelled'], true)) {
                    throw ValidationException::withMessages(['_' => 'Issued letters are records. Cancel the letter instead of deleting it.']);
                }
                DB::table('letters')->where('id', $id)->delete();
            },
            'rowActions' => LetterService::actions(),
            'formConfig' => ['labels' => ['employee' => 'Employee', 'template' => 'Template', 'extra' => 'Additional values'], 'locked' => ['employee', 'template']],
        ];
    }
}
