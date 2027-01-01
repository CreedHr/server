<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Recruitment → Onboarding (applied after DocumentCenter; skipped until its migration has run).
 *
 *   jobRequisitions   + position (vacancy check), submit / approve / reject / hold / close, create posting.
 *                     Maker-checker: whoever raised a requisition cannot approve it.
 *   offers            submit / approve (maker-checker) / release → starts onboarding and invites the candidate
 *   onboarding        one joiner: pre-boarding portal (offer e-sign, personal / statutory / bank details,
 *                     document uploads, policy acknowledgements), HR verification, send back for
 *                     correction, approve → employee created (ID from the numbering series), documents
 *                     filed, profile sections filled, appointment letter drafted, welcome mail
 *   onboardingTasks   the joiner's checklist (candidate, HR, IT, manager and buddy tasks)
 *   onboardingChecklists / checklistItems   templates, chosen by department, branch, designation, employment type
 */
class Onboarding
{
    public const TASK_TYPES = ['offer', 'form', 'document', 'acknowledgement', 'bgv', 'asset', 'induction', 'task'];

    public const OWNERS = ['candidate', 'hr', 'it', 'manager', 'buddy'];

    /** Default template: [title, type, owner, due day (relative to joining), required, document type] */
    public const DEFAULT_ITEMS = [
        ['Accept the offer', 'offer', 'candidate', -10, true, null],
        ['Personal, statutory & bank details', 'form', 'candidate', -7, true, null],
        ['Upload Aadhaar card', 'document', 'candidate', -7, true, 'Aadhaar Card'],
        ['Upload PAN card', 'document', 'candidate', -7, true, 'PAN Card'],
        ['Upload a photograph', 'document', 'candidate', -7, true, 'Photograph'],
        ['Upload highest educational certificate', 'document', 'candidate', -7, true, 'Educational Certificate'],
        ['Upload relieving / experience letter', 'document', 'candidate', -7, false, 'Experience Certificate'],
        ['Upload bank proof (cancelled cheque)', 'document', 'candidate', -7, false, 'Bank Proof'],
        ['Acknowledge HR policies and code of conduct', 'acknowledgement', 'candidate', -3, true, null],
        ['Background verification', 'bgv', 'hr', -2, true, null],
        ['Laptop, e-mail account and system access', 'asset', 'it', -1, true, null],
        ['Assign a buddy', 'task', 'hr', -1, false, null],
        ['Induction session', 'induction', 'hr', 1, true, null],
        ['Day-one welcome and team introduction', 'task', 'manager', 0, false, null],
    ];

    /**
     * Phase 2 row 143: checklist_items.category only allows these values (Postgres CHECK / MySQL ENUM),
     * so the default checklist maps each task type onto one. Writing ucfirst($type) ("Offer", "Form" …)
     * made the first offer release of every company fail with "One of the values is not allowed".
     */
    public const TASK_CATEGORY = [
        'offer' => 'Documentation', 'form' => 'Documentation', 'document' => 'Documentation', 'acknowledgement' => 'HR',
        'bgv' => 'HR', 'asset' => 'IT Setup', 'induction' => 'Training', 'task' => 'Other',
    ];

    public static function checklistCategory(string $type): string
    {
        $allowed = SchemaCache::enum('checklist_items', 'category');
        if (! $allowed || in_array(ucfirst($type), $allowed, true)) {
            return $allowed ? ucfirst($type) : (self::TASK_CATEGORY[$type] ?? 'Other');
        }

        return in_array(self::TASK_CATEGORY[$type] ?? 'Other', $allowed, true) ? (self::TASK_CATEGORY[$type] ?? 'Other') : (string) end($allowed);
    }

    /** Portal form: section => [title, [key => [label, type, required, options]]] */
    public const FORM = [
        'personal' => ['Personal details', [
            'dateOfBirth' => ['Date of birth', 'date', true, null], 'gender' => ['Gender', 'select', true, ['Male', 'Female', 'Other']],
            'maritalStatus' => ['Marital status', 'select', false, ['Single', 'Married', 'Divorced', 'Widowed']],
            'fatherOrSpouseName' => ["Father's / spouse's name", 'text', true, null], 'bloodGroup' => ['Blood group', 'select', false, EmployeeMaster::BLOOD_GROUPS],
            'personalEmail' => ['Personal email', 'email', false, null], 'alternatePhone' => ['Alternate phone', 'tel', false, null],
            'address1' => ['Current address', 'text', true, null], 'city' => ['City', 'text', true, null],
            'state' => ['State', 'select', true, 'states'], 'postalCode' => ['PIN code', 'text', true, null],
            'permanentAddress' => ['Permanent address (if different)', 'textarea', false, null],
        ]],
        'statutory' => ['Statutory details', [
            'pan' => ['PAN', 'text', true, null], 'aadhaar' => ['Aadhaar number', 'text', true, null], 'uan' => ['UAN (if you had PF before)', 'text', false, null],
            'passportNumber' => ['Passport number', 'text', false, null], 'passportExpiry' => ['Passport expiry', 'date', false, null],
        ]],
        'bank' => ['Bank details (salary account)', [
            'bankName' => ['Bank name', 'text', true, null], 'accountHolder' => ['Account holder name', 'text', true, null],
            'accountNumber' => ['Account number', 'text', true, null], 'ifsc' => ['IFSC', 'text', true, null],
        ]],
        'emergency' => ['Emergency contact', [
            'emergencyName' => ['Name', 'text', true, null], 'emergencyRelation' => ['Relationship', 'select', true, EmployeeMaster::RELATIONS],
            'emergencyPhone' => ['Phone', 'tel', true, null],
        ]],
        'education' => ['Highest qualification', [
            'qualification' => ['Qualification', 'text', false, null], 'institution' => ['Institution', 'text', false, null],
            'passingYear' => ['Passing year', 'number', false, null],
        ]],
    ];

    public static function ready(): bool
    {
        return SchemaCache::hasTable('onboarding_tasks') && SchemaCache::hasColumn('job_requisitions', 'position_id');
    }

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $defs = self::requisitions($defs);
        $defs = self::offers($defs);
        $defs = self::templates($defs);
        $defs['onboarding'] = self::casesDef();
        $defs['onboardingTasks'] = self::tasksDef();

        return $defs;
    }

    // ================================================================== recruitment approvals

    /** Maker-checker: company owners may approve anything; others never what they raised themselves. */
    private static function assertNotOwnRequest(ModuleEngine $e, ?int $raisedBy, string $what): void
    {
        if ($e->ctx->tier !== 'company' && $raisedBy && $raisedBy === (int) $e->ctx->user->id) {
            throw ValidationException::withMessages(['_' => "You raised this {$what}, so someone else has to approve it."]);
        }
    }

    private static function requisitions(array $defs): array
    {
        $defs['jobRequisitions']['fields']['position'] = F::ref('positions', 'position_id', 'r.name', false);
        $defs['jobRequisitions']['fields']['vacancies'] = F::expr('(select greatest(p.headcount - (select count(*) from employees x where x.position_id = p.id), 0) from positions p where p.id = t.position_id)', 'int');
        $defs['jobRequisitions']['fields']['rejectionReason'] = F::expr('t.rejection_reason');
        $defs['jobRequisitions']['fields']['requestedBy'] = F::expr('(select u.name from users u where u.id = coalesce(t.requested_by, t.created_by))');
        $defs['jobRequisitions']['statusLocked'] = true;
        $defs['jobRequisitions']['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
            $old = $id ? DB::table('job_requisitions')->find($id) : null;
            if ($old && ! in_array($old->status, ['Draft', 'Rejected', 'On Hold'], true)) {
                throw ValidationException::withMessages(['_' => "A {$old->status} requisition cannot be edited."]);
            }
            $positionId = $row['position_id'] ?? ($old->position_id ?? null);
            $openings = (int) ($row['positions_count'] ?? ($old->positions_count ?? 1));
            if ($positionId) {
                $p = DB::table('positions')->find($positionId);
                $vacant = max(0, (int) $p->headcount - DB::table('employees')->where('position_id', $positionId)->count());
                if ($p->status !== 'active') {
                    throw ValidationException::withMessages(['position' => "Position {$p->name} is {$p->status}."]);
                }
                if ($openings > $vacant) {
                    throw ValidationException::withMessages(['openings' => "Position {$p->name} has {$vacant} vacancy(ies); ask for at most that many openings or raise the headcount."]);
                }
                $row['department_id'] ??= $p->department_id;
            }
            if ($creating) {
                $row['status'] = 'Draft';
                $row['requested_by'] ??= $e->ctx->user->id;
                $row['requisition_code'] ??= 'REQ-' . date('Y') . '-' . str_pad((string) (DB::table('job_requisitions')->whereIn('created_by', $e->ctx->companyUserIds)->count() + 1), 4, '0', STR_PAD_LEFT);
                $row['positions_count'] ??= 1;
            }

            return $row;
        };
        $perm = ['edit-job-requisitions', 'recruitment.edit'];
        $set = fn (int $id, array $row) => DB::table('job_requisitions')->where('id', $id)->update($row + ['updated_at' => now()]);
        $defs['jobRequisitions']['rowActions'] = [
            'submit' => ['label' => 'Submit for approval', 'icon' => 'arrow-up-circle', 'admin' => true, 'permission' => $perm,
                'visible' => fn (array $r) => in_array($r['status'], ['Draft', 'Rejected', 'On Hold'], true),
                'handle' => fn (int $id) => tap('Submitted for approval', fn () => $set($id, ['status' => 'Pending', 'rejection_reason' => null]))],
            'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => $perm,
                'visible' => fn (array $r) => $r['status'] === 'Pending',
                'handle' => function (int $id, array $input, ModuleEngine $e) use ($set) {
                    $req = DB::table('job_requisitions')->find($id);
                    self::assertNotOwnRequest($e, (int) ($req->requested_by ?? $req->created_by), 'requisition');
                    $set($id, ['status' => 'Approved', 'approved_by' => $e->ctx->user->id, 'approval_date' => now()]);

                    return 'Requisition approved';
                }],
            'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => $perm,
                'fields' => [F::field('reason', 'Reason', 'textarea', ['required' => true])],
                'visible' => fn (array $r) => $r['status'] === 'Pending',
                'handle' => function (int $id, array $input, ModuleEngine $e) use ($set) {
                    $req = DB::table('job_requisitions')->find($id);
                    self::assertNotOwnRequest($e, (int) ($req->requested_by ?? $req->created_by), 'requisition');
                    if (trim((string) ($input['reason'] ?? '')) === '') {
                        throw ValidationException::withMessages(['reason' => 'Give a reason.']);
                    }
                    $set($id, ['status' => 'Rejected', 'rejection_reason' => mb_substr(trim((string) $input['reason']), 0, 500)]);

                    return 'Requisition rejected';
                }],
            'hold' => ['label' => 'Put on hold', 'icon' => 'x', 'admin' => true, 'permission' => $perm,
                'visible' => fn (array $r) => in_array($r['status'], ['Pending', 'Approved'], true),
                'handle' => fn (int $id) => tap('Requisition on hold', fn () => $set($id, ['status' => 'On Hold']))],
            'close' => ['label' => 'Close', 'icon' => 'x', 'admin' => true, 'permission' => $perm, 'confirm' => 'Close this requisition?',
                'visible' => fn (array $r) => in_array($r['status'], ['Approved', 'On Hold'], true),
                'handle' => fn (int $id) => tap('Requisition closed', fn () => $set($id, ['status' => 'Closed']))],
            'createPosting' => ['label' => 'Create job posting', 'icon' => 'arrow-up-circle', 'admin' => true, 'permission' => ['create-job-postings', 'recruitment.create'],
                'visible' => fn (array $r) => $r['status'] === 'Approved',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $req = DB::table('job_requisitions')->find($id);
                    $row = ['title' => $req->title, 'department_id' => $req->department_id, 'description' => $req->description ?? $req->title, 'status' => 'Draft'];
                    if (SchemaCache::hasColumn('job_postings', 'requisition_id')) {
                        $row['requisition_id'] = $id;
                    }
                    $posting = new ModuleEngine($e->ctx, 'jobPostings', ModuleRegistry::get('jobPostings'));
                    $pid = DB::table('job_postings')->insertGetId($posting->autofill('job_postings', $row));

                    return "Draft job posting #{$pid} created — review and publish it on Job Postings";
                }],
        ];

        return $defs;
    }

    private static function offers(array $defs): array
    {
        $defs['offers']['statusLocked'] = true;
        $defs['offers']['fields']['email'] = F::expr('(select c.email from candidates c where c.id = t.candidate_id)');
        $defs['offers']['fields']['onboarding'] = F::expr("(select initcap(replace(o.status, '_', ' ')) from onboarding_cases o where o.offer_id = t.id order by o.id desc limit 1)");
        $base = $defs['offers']['derive'] ?? null;
        $defs['offers']['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($base) {
            if ($id && ! in_array(DB::table('offers')->where('id', $id)->value('status'), ['Draft', 'Rejected'], true)) {
                throw ValidationException::withMessages(['_' => 'Only draft offers can be edited.']);
            }
            $row = $base ? $base($row, $input, $creating, $e, $id) : $row;
            if ($creating) {
                $row['status'] = 'Draft';
            }

            return $row;
        };
        $perm = ['edit-offers', 'recruitment.manage_offer'];
        $set = fn (int $id, array $row) => DB::table('offers')->where('id', $id)->update($row + ['updated_at' => now()]);
        $defs['offers']['rowActions'] = [
            'submit' => ['label' => 'Submit for approval', 'icon' => 'arrow-up-circle', 'admin' => true, 'permission' => $perm,
                'visible' => fn (array $r) => in_array($r['status'], ['Draft', 'Rejected'], true),
                'handle' => fn (int $id) => tap('Offer submitted for approval', fn () => $set($id, ['status' => 'Pending Approval']))],
            'approve' => ['label' => 'Approve offer', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => $perm,
                'visible' => fn (array $r) => $r['status'] === 'Pending Approval',
                'handle' => function (int $id, array $input, ModuleEngine $e) use ($set) {
                    self::assertNotOwnRequest($e, (int) DB::table('offers')->where('id', $id)->value('created_by'), 'offer');
                    $set($id, ['status' => 'Approved', 'approved_by' => $e->ctx->user->id]);

                    return 'Offer approved';
                }],
            'release' => ['label' => 'Release offer & start onboarding', 'icon' => 'log-in', 'tone' => 'primary', 'admin' => true, 'permission' => $perm,
                'confirm' => 'Release the offer? The candidate receives the offer letter and a pre-boarding link to accept it, fill in their details and upload documents.',
                'fields' => [F::field('extra', 'Additional values for the offer letter (optional)', 'textarea', [
                    'help' => 'Only needed when your offer template uses extra fields: one per line as name = value, e.g. probation_months = 6.'])],
                'visible' => fn (array $r) => $r['status'] === 'Approved',
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::releaseOffer($id, $input, $e)],
            // Phase 2 row 143: preview before release (DRAFT mark), the letter that was sent afterwards
            'offerLetter' => ['label' => 'Offer letter', 'icon' => 'download', 'ability' => 'read',
                'visible' => fn (array $r) => $r['status'] !== 'Rejected' || ! empty($r['releasedOn']),
                'handle' => fn (int $id) => ['message' => 'Downloading the offer letter…', 'data' => ['download' => "/offers/{$id}/offer-letter",
                    'fileName' => OfferLetter::fileName(DB::table('offers')->find($id))]]],
        ];

        return $defs;
    }

    private static function releaseOffer(int $offerId, array $input, ModuleEngine $e): string
    {
        $offer = DB::table('offers')->find($offerId);
        $c = $offer->candidate_id ? DB::table('candidates')->find($offer->candidate_id) : null;
        if (! $c || ! filter_var($c->email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['_' => 'The candidate needs a valid e-mail address to receive the offer.']);
        }
        $joining = $offer->start_date ?? ($offer->joining_date ?? null);
        if (! $joining) {
            throw ValidationException::withMessages(['_' => 'Set the joining date on the offer first.']);
        }
        $designation = $offer->position
            ? DB::table('designations')->whereIn('created_by', $e->ctx->companyUserIds)->whereRaw('lower(name) = lower(?)', [$offer->position])->first(['id', 'department_id']) : null;
        $designationId = $designation->id ?? null;
        // Phase 2 row 143: the offer form has no department; the designation's department fills the
        // onboarding (and so the department numbering series) instead of HR having to set it by hand
        $departmentId = $offer->department_id ?: ($designation->department_id ?? null);
        // the offer letter is rendered and checked first: a missing value stops the release
        $extra = LetterRenderer::parseExtra($input['extra'] ?? null);
        $caseId = DB::table('onboarding_cases')->where('offer_id', $offerId)->whereNotIn('status', ['cancelled'])->value('id');
        if (! $caseId) {
            $caseId = self::createCase($e, [
                'candidate_id' => $c->id, 'offer_id' => $offerId, 'first_name' => $c->first_name, 'last_name' => $c->last_name, 'email' => $c->email,
                'phone' => $c->phone ?? null, 'department_id' => $departmentId, 'designation_id' => $designationId,
                'joining_date' => substr((string) $joining, 0, 10), 'annual_ctc' => $offer->salary,
            ]);
        }
        $letter = OfferLetter::issue(DB::table('offers')->find($offerId), (int) $e->ctx->companyId, $extra);
        DB::table('offers')->where('id', $offerId)->update(['status' => 'Released', 'released_at' => now(), 'updated_at' => now()]);
        AuditLog::record('action', 'offers', $offerId, "Offer letter {$letter['number']} issued to {$c->email}", [], $e->ctx->user, $e->ctx->companyId);
        $link = self::invite($caseId, $e->ctx);

        return "Offer released: offer letter {$letter['number']} and the pre-boarding link sent to {$c->email}: {$link}";
    }

    // ================================================================== templates

    private static function templates(array $defs): array
    {
        $defs['onboardingChecklists']['fields'] += [
            'department' => F::ref('departments', 'department_id', 'r.name', false),
            'branch' => F::ref('branches', 'branch_id', 'r.name', false),
            'designation' => F::ref('designations', 'designation_id', 'r.name', false),
            'employmentType' => F::col('employment_type'),
            'isDefault' => F::bool('is_default'),
            'tasks' => F::expr('(select count(*) from checklist_items i where i.checklist_id = t.id)', 'int'),
        ];
        $defs['onboardingChecklists']['employee'] = 'hidden';
        $defs['checklistItems']['fields'] += [
            'taskType' => F::col('task_type', null, ['values' => self::TASK_TYPES]),
            'owner' => F::col('assigned_to_role', null, ['values' => self::OWNERS]),
            'documentType' => F::ref('document_types', 'document_type_id', 'r.name', false),
            'dueDay' => F::ranged('due_day', -60, 90, true),
            'required' => F::bool('is_required'),
            'order' => F::ranged('sort_order', 0, 999, true),
        ];
        $defs['checklistItems']['employee'] = 'hidden';
        $defs['checklistItems']['derive'] = function (array $row) {
            if (($row['task_type'] ?? null) === 'document' && empty($row['document_type_id'])) {
                throw ValidationException::withMessages(['documentType' => 'Document tasks need the document type to collect.']);
            }

            return $row;
        };

        return $defs;
    }

    /** The company's default onboarding template (created on first use). */
    public static function ensureDefaultTemplate(ApiContext $ctx): int
    {
        $existing = DB::table('onboarding_checklists')->whereIn('created_by', $ctx->companyUserIds)->where('is_default', true)->orderBy('id')->value('id');
        if ($existing) {
            return (int) $existing;
        }
        DocumentCenter::ensureDefaults((int) $ctx->companyId);
        $id = DB::table('onboarding_checklists')->insertGetId(['name' => 'Standard onboarding', 'description' => 'Pre-boarding, joining formalities and first week',
            'is_default' => true, 'status' => 'active', 'created_by' => $ctx->companyId, 'created_at' => now(), 'updated_at' => now()]);
        foreach (self::DEFAULT_ITEMS as $i => [$title, $type, $owner, $day, $required, $docType]) {
            DB::table('checklist_items')->insert([
                'checklist_id' => $id, 'task_name' => $title, 'description' => null, 'category' => self::checklistCategory($type), 'assigned_to_role' => $owner,
                'due_day' => $day, 'is_required' => $required, 'status' => 'active', 'task_type' => $type, 'sort_order' => $i + 1,
                'document_type_id' => $docType ? DB::table('document_types')->where('created_by', $ctx->companyId)->where('name', $docType)->value('id') : null,
                'created_by' => $ctx->companyId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    /** Most specific active template for the joiner (designation → department → branch → employment type → default). */
    public static function templateFor(ApiContext $ctx, array $case): int
    {
        $best = null;
        $bestScore = -1;
        foreach (DB::table('onboarding_checklists')->whereIn('created_by', $ctx->companyUserIds)->where('status', 'active')->get() as $t) {
            $score = 0;
            foreach (['designation_id' => 8, 'department_id' => 4, 'branch_id' => 2] as $col => $weight) {
                if ($t->{$col}) {
                    if ((int) $t->{$col} !== (int) ($case[$col] ?? 0)) {
                        continue 2;
                    }
                    $score += $weight;
                }
            }
            if ($t->employment_type) {
                if (strcasecmp((string) $t->employment_type, (string) ($case['employment_type'] ?? '')) !== 0) {
                    continue;
                }
                $score += 1;
            }
            if ($score > $bestScore || ($score === $bestScore && $t->is_default)) {
                [$best, $bestScore] = [(int) $t->id, $score];
            }
        }

        return $best ?? self::ensureDefaultTemplate($ctx);
    }

    // ================================================================== onboarding cases

    private static function casesDef(): array
    {
        $name = "trim(t.first_name || ' ' || coalesce(t.last_name, ''))";
        $done = "(select count(*) from onboarding_tasks k where k.case_id = t.id and k.status in ('verified', 'done', 'waived'))";
        $all = '(select count(*) from onboarding_tasks k where k.case_id = t.id)';

        return [
            'title' => 'Onboarding', 'table' => 'onboarding_cases', 'self' => null, 'employee' => 'hidden',
            'fields' => [
                'name' => F::expr($name, null, true),
                'email' => F::col('email'),
                'phone' => F::col('phone'),
                'department' => F::ref('departments', 'department_id', 'r.name', false),
                'designation' => F::ref('designations', 'designation_id', 'r.name', false),
                'location' => F::ref('branches', 'branch_id', 'r.name', false),
                'position' => F::ref('positions', 'position_id', 'r.name', false),
                'employmentType' => F::col('employment_type'),
                'manager' => F::user('reporting_manager_id'),
                'buddy' => F::user('buddy_id'),
                'joiningDate' => F::date('joining_date'),
                'annualCtc' => F::ranged('annual_ctc', 0, 999999999999),
                'template' => F::ref('onboarding_checklists', 'checklist_id', 'r.name', false),
                'progress' => F::expr("case when {$all} = 0 then 0 else round(100.0 * {$done} / {$all}) end", 'int'),
                'toReview' => F::expr("(select count(*) from onboarding_tasks k where k.case_id = t.id and k.status = 'submitted')", 'int'),
                'offer' => F::expr("case when t.offer_accepted_at is not null then 'Accepted' when t.offer_declined_at is not null then 'Declined' when t.offer_id is not null then 'Awaiting' else '—' end"),
                'sentBackNote' => F::expr('t.sent_back_note'),
                'employee' => F::expr('(select u.name from users u where u.id = t.employee_user_id)'),
                'employeeCode' => F::expr('(select e.employee_id from employees e where e.user_id = t.employee_user_id)'),
            ],
            'status' => F::statusCol('status', ['draft', 'invited', 'in_progress', 'submitted', 'sent_back', 'approved', 'converted', 'cancelled']),
            'statusLocked' => true,
            'create' => function (array $input, ModuleEngine $e) {
                $row = $e->toDbRow(array_diff_key($input, array_flip(['name', 'template'])), true);
                [$first, $last] = array_pad(preg_split('/\s+/', trim((string) ($input['name'] ?? '')), 2), 2, null);
                if (! $first) {
                    throw ValidationException::withMessages(['name' => 'Name is required.']);
                }
                if (! filter_var($row['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages(['email' => 'Enter a valid e-mail address.']);
                }
                if (empty($row['joining_date'])) {
                    throw ValidationException::withMessages(['joiningDate' => 'Joining date is required.']);
                }
                if (! $e->blank($input['template'] ?? null)) {
                    $row['checklist_id'] = $e->resolveRef(F::ref('onboarding_checklists', 'checklist_id', 'r.name', false), (string) $input['template'], 'template');
                }

                return self::createCase($e, $row + ['first_name' => $first, 'last_name' => $last]);
            },
            'update' => function (int $id, array $input, ModuleEngine $e) {
                $case = DB::table('onboarding_cases')->find($id);
                if (in_array($case->status, ['converted', 'cancelled'], true)) {
                    throw ValidationException::withMessages(['_' => 'This onboarding is closed.']);
                }
                unset($input['template']);
                $row = $e->toDbRow(array_diff_key($input, array_flip(['name'])), false, $id);
                if (! $e->blank($input['name'] ?? null)) {
                    [$row['first_name'], $row['last_name']] = array_pad(preg_split('/\s+/', trim((string) $input['name']), 2), 2, null);
                }
                if (isset($row['email']) && ! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages(['email' => 'Enter a valid e-mail address.']);
                }
                if ($row) {
                    DB::table('onboarding_cases')->where('id', $id)->update($row + ['updated_at' => now()]);
                }
                if (isset($row['joining_date'])) { // due dates follow the joining date
                    foreach (DB::table('onboarding_tasks as k')->leftJoin('checklist_items as i', 'i.id', '=', 'k.item_id')->where('k.case_id', $id)->whereNotNull('i.due_day')->get(['k.id', 'i.due_day']) as $t) {
                        DB::table('onboarding_tasks')->where('id', $t->id)->update(['due_date' => date('Y-m-d', strtotime($row['joining_date'] . " {$t->due_day} days"))]);
                    }
                }
            },
            'delete' => function (int $id) {
                if (DB::table('onboarding_cases')->where('id', $id)->value('status') === 'converted') {
                    throw ValidationException::withMessages(['_' => 'Completed onboardings are records. They cannot be deleted.']);
                }
                foreach (DB::table('onboarding_tasks')->where('case_id', $id)->whereNotNull('file_path')->get() as $t) {
                    \Illuminate\Support\Facades\Storage::disk($t->disk)->delete($t->file_path);
                }
                DB::table('onboarding_cases')->where('id', $id)->delete();
            },
            'rowActions' => [
                'invite' => ['label' => 'Send pre-boarding link', 'icon' => 'log-in', 'admin' => true, 'permission' => ['edit-employees', 'create-employees'],
                    'visible' => fn (array $r) => in_array($r['status'], ['Draft', 'Invited', 'In Progress', 'Sent Back'], true),
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => 'Pre-boarding link sent: ' . self::invite($id, $e->ctx)],
                'sendBack' => ['label' => 'Send back for correction', 'icon' => 'x', 'admin' => true, 'permission' => ['edit-employees'],
                    'fields' => [F::field('note', 'What needs correcting (shown to the candidate)', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => $r['status'] === 'Submitted',
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::sendBack($id, (string) ($input['note'] ?? ''), $e->ctx)],
                'approve' => ['label' => 'Approve & create employee', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['create-employees'],
                    'confirm' => 'Create the employee from this onboarding? The employee ID comes from the numbering series and the documents move to the employee file.',
                    'visible' => fn (array $r) => in_array($r['status'], ['Submitted', 'In Progress', 'Invited'], true),
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => OnboardingConversion::convert($id, $e)],
                'cancel' => ['label' => 'Cancel onboarding', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => ['edit-employees'],
                    'confirm' => 'Cancel this onboarding? The pre-boarding link stops working.',
                    'visible' => fn (array $r) => ! in_array($r['status'], ['Converted', 'Cancelled'], true),
                    'handle' => function (int $id) {
                        DB::table('onboarding_cases')->where('id', $id)->update(['status' => 'cancelled', 'portal_token' => null, 'portal_token_hash' => null, 'updated_at' => now()]);

                        return 'Onboarding cancelled';
                    }],
            ],
            'formConfig' => ['labels' => ['email' => 'Email', 'phone' => 'Phone', 'department' => 'Department', 'designation' => 'Designation',
                'location' => 'Branch', 'position' => 'Position', 'employmentType' => 'Employment type', 'manager' => 'Reporting manager',
                'buddy' => 'Buddy', 'joiningDate' => 'Joining date', 'annualCtc' => 'Annual CTC'], 'locked' => ['email', 'joiningDate']],
        ];
    }

    /** Create a case and its tasks from the matching template. */
    public static function createCase(ModuleEngine $e, array $row): int
    {
        $email = trim((string) $row['email']);
        if (DB::table('users')->whereRaw('lower(email) = lower(?)', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => "{$email} already has an account. Use another e-mail address for the joiner."]);
        }
        if (DB::table('onboarding_cases')->where('company_id', $e->ctx->companyId)->whereRaw('lower(email) = lower(?)', [$email])
            ->whereNotIn('status', ['cancelled', 'converted'])->exists()) {
            throw ValidationException::withMessages(['email' => 'An onboarding for this e-mail address is already open.']);
        }
        if (! empty($row['position_id'])) {
            $p = DB::table('positions')->find($row['position_id']);
            if (DB::table('employees')->where('position_id', $p->id)->count() >= (int) $p->headcount) {
                throw ValidationException::withMessages(['position' => "Position {$p->name} has no vacancy."]);
            }
        }
        $row['checklist_id'] ??= self::templateFor($e->ctx, $row);
        $id = (int) DB::table('onboarding_cases')->insertGetId($row + ['company_id' => $e->ctx->companyId, 'status' => 'draft',
            'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
        $hasOffer = ! empty($row['offer_id']);
        $items = DB::table('checklist_items')->where('checklist_id', $row['checklist_id'])->where('status', 'active')->orderBy('sort_order')->orderBy('id')->get()->all();
        // templates from before the pre-boarding portal are plain to-do lists: give the candidate the
        // built-in portal steps (offer, details form, mandatory documents, policy acknowledgement)
        if (! collect($items)->contains(fn ($i) => $i->task_type === 'form')) {
            DocumentCenter::ensureDefaults((int) $e->ctx->companyId);
            $essentials = [];
            foreach (self::DEFAULT_ITEMS as $i => [$title, $type, $owner, $day, $required, $docType]) {
                if ($owner !== 'candidate' || ($type === 'document' && ! $required)) {
                    continue;
                }
                $essentials[] = (object) ['id' => null, 'task_name' => $title, 'description' => null, 'task_type' => $type, 'assigned_to_role' => 'candidate',
                    'due_day' => $day, 'is_required' => $required, 'sort_order' => -100 + $i,
                    'document_type_id' => $docType ? DB::table('document_types')->whereIn('created_by', $e->ctx->companyUserIds)->where('name', $docType)->value('id') : null];
            }
            $items = array_merge($essentials, $items);
        }
        foreach ($items as $item) {
            if ($item->task_type === 'offer' && ! $hasOffer) {
                continue; // nothing to accept when the joiner came without an offer in the system
            }
            // legacy role names ("HR", "IT", "Admin", "Employee") → task owners
            $role = strtolower(trim((string) $item->assigned_to_role));
            $item->assigned_to_role = match (true) {
                in_array($role, self::OWNERS, true) => $role,
                in_array($role, ['employee', 'new hire', 'joiner'], true) => 'candidate',
                default => 'hr',
            };
            $assignee = match ($item->assigned_to_role) {
                'manager' => $row['reporting_manager_id'] ?? null,
                'buddy' => $row['buddy_id'] ?? null,
                default => null,
            };
            DB::table('onboarding_tasks')->insert([
                'company_id' => $e->ctx->companyId, 'case_id' => $id, 'item_id' => $item->id, 'title' => $item->task_name, 'description' => $item->description,
                'task_type' => $item->task_type ?: 'task', 'document_type_id' => $item->document_type_id, 'owner_role' => $item->assigned_to_role ?: 'hr',
                'assignee_id' => $assignee, 'is_required' => (bool) $item->is_required, 'sort_order' => (int) $item->sort_order,
                'due_date' => $item->due_day !== null ? date('Y-m-d', strtotime($row['joining_date'] . " {$item->due_day} days")) : null,
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    /** (Re)issue the portal link and e-mail it. Returns the link. */
    public static function invite(int $caseId, ApiContext $ctx): string
    {
        $case = DB::table('onboarding_cases')->find($caseId);
        if (in_array($case->status, ['converted', 'cancelled', 'approved'], true)) {
            throw ValidationException::withMessages(['_' => 'This onboarding is closed.']);
        }
        $token = $case->portal_token ? Crypt::decryptString($case->portal_token) : Str::random(48);
        DB::table('onboarding_cases')->where('id', $caseId)->update([
            'portal_token' => Crypt::encryptString($token), 'portal_token_hash' => hash('sha256', $token),
            'portal_expires_at' => date('Y-m-d 23:59:59', strtotime($case->joining_date . ' +30 days')),
            'status' => in_array($case->status, ['draft'], true) ? 'invited' : $case->status, 'invited_at' => now(), 'updated_at' => now(),
        ]);
        $link = self::portalUrl($token);
        $company = (string) DB::table('users')->where('id', $case->company_id)->value('name');
        $offer = $case->offer_id ? DB::table('offers')->find($case->offer_id) : null;
        $stored = $offer ? OfferLetter::stored($offer) : null;
        try {
            $intro = $stored ? "Your offer letter is attached. " : '';
            Mail::raw("Dear {$case->first_name},\n\nWelcome to {$company}! {$intro}Please complete your joining formalities before {$case->joining_date}:\n\n{$link}\n\n"
                . ($offer ? "You can review and accept your offer, fill in your personal details and upload the required documents there. "
                    : "There you fill in your personal details and upload the required documents. ")
                . "After HR verifies them, your employee ID is created. The link is personal — do not share it.",
                function ($m) use ($case, $company, $stored, $offer) {
                    $m->to($case->email)->subject($stored ? "Your offer letter from {$company}" : "Your joining formalities at {$company}");
                    if ($stored) {
                        $m->attachData(\Illuminate\Support\Facades\Storage::disk($stored[0])->get($stored[1]), OfferLetter::fileName($offer), ['mime' => 'application/pdf']);
                    }
                });
        } catch (\Throwable $mailError) {
            report($mailError); // the link is still shown to HR, who can share it another way
        }
        AuditLog::record('action', 'onboarding', $caseId, "Pre-boarding link sent to {$case->email}", [], $ctx->user, $ctx->companyId);

        return $link;
    }

    public static function portalUrl(string $token): string
    {
        return rtrim((string) (env('FRONTEND_URL') ?: config('app.url')), '/') . '/onboarding/' . $token;
    }

    private static function sendBack(int $id, string $note, ApiContext $ctx): string
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'Tell the candidate what to correct.']);
        }
        $case = DB::table('onboarding_cases')->find($id);
        DB::table('onboarding_cases')->where('id', $id)->update(['status' => 'sent_back', 'sent_back_at' => now(), 'sent_back_note' => mb_substr($note, 0, 2000), 'updated_at' => now()]);
        try {
            $link = $case->portal_token ? self::portalUrl(Crypt::decryptString($case->portal_token)) : '';
            Mail::raw("Dear {$case->first_name},\n\nPlease correct the following and submit again:\n\n{$note}\n\n{$link}", fn ($m) => $m->to($case->email)->subject('Please update your joining details'));
        } catch (\Throwable $mailError) {
            report($mailError);
        }

        return 'Sent back to the candidate';
    }

    // ================================================================== tasks

    private static function tasksDef(): array
    {
        return [
            'title' => 'Onboarding Tasks', 'table' => 'onboarding_tasks', 'self' => null, 'employee' => 'hidden', 'parent' => 'case_id',
            'fields' => [
                'joiner' => F::ref('onboarding_cases', 'case_id', "trim(r.first_name || ' ' || coalesce(r.last_name, ''))", false),
                'title' => F::col('title'),
                'taskType' => F::col('task_type', null, ['values' => self::TASK_TYPES]),
                'owner' => F::col('owner_role', null, ['values' => self::OWNERS]),
                'assignee' => F::user('assignee_id'),
                'dueDate' => F::date('due_date'),
                'required' => F::bool('is_required'),
                'documentType' => F::ref('document_types', 'document_type_id', 'r.name', false),
                'note' => F::col('note'),
                'fileName' => F::expr('t.file_name'),
                'completedAt' => F::expr('t.completed_at', 'datetime'),
                'overdue' => F::expr("case when t.status in ('pending', 'rejected') and t.due_date < current_date then 'Yes' else 'No' end"),
            ],
            'status' => F::statusCol('status', ['pending', 'submitted', 'verified', 'rejected', 'done', 'waived']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                    $row['status'] = 'pending';
                    $row['task_type'] ??= 'task';
                    $row['owner_role'] ??= 'hr';
                }

                return $row;
            },
            'rowActions' => [
                'download' => ['label' => 'Download', 'icon' => 'download', 'ability' => 'read',
                    'visible' => fn (array $r) => ! empty($r['fileName']),
                    'handle' => fn (int $id) => ['message' => 'Downloading…', 'data' => ['download' => "/onboarding-tasks/{$id}/download",
                        'fileName' => (string) DB::table('onboarding_tasks')->where('id', $id)->value('file_name')]]],
                'verify' => ['label' => 'Verify', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-employees'],
                    'visible' => fn (array $r) => $r['status'] === 'Submitted',
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::setTask($id, 'verified', null, $e)],
                'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => ['edit-employees'],
                    'fields' => [F::field('reason', 'Reason (shown to the candidate)', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => $r['status'] === 'Submitted',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        if (trim((string) ($input['reason'] ?? '')) === '') {
                            throw ValidationException::withMessages(['reason' => 'Give a reason.']);
                        }

                        return self::setTask($id, 'rejected', trim((string) $input['reason']), $e);
                    }],
                'complete' => ['label' => 'Mark done', 'icon' => 'check', 'admin' => true, 'permission' => ['edit-employees'],
                    'fields' => [F::field('note', 'Note / result (e.g. BGV clear, laptop serial)', 'textarea')],
                    'visible' => fn (array $r) => in_array($r['status'], ['Pending', 'Rejected'], true) && ! in_array($r['owner'], ['Candidate'], true),
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::setTask($id, 'done', $input['note'] ?? null, $e)],
                'waive' => ['label' => 'Waive', 'icon' => 'x', 'admin' => true, 'permission' => ['edit-employees'],
                    'fields' => [F::field('reason', 'Why is this not needed?', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => in_array($r['status'], ['Pending', 'Rejected', 'Submitted'], true),
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        if (trim((string) ($input['reason'] ?? '')) === '') {
                            throw ValidationException::withMessages(['reason' => 'Give a reason.']);
                        }

                        return self::setTask($id, 'waived', trim((string) $input['reason']), $e);
                    }],
            ],
        ];
    }

    private static function setTask(int $id, string $status, ?string $note, ModuleEngine $e): string
    {
        $row = ['status' => $status, 'note' => $note !== null ? mb_substr($note, 0, 2000) : DB::raw('note'), 'updated_at' => now()];
        if (in_array($status, ['verified', 'rejected'], true)) {
            $row += ['verified_by' => $e->ctx->user->id, 'verified_at' => now()];
        } else {
            $row += ['completed_by' => $e->ctx->user->id, 'completed_at' => now()];
        }
        DB::table('onboarding_tasks')->where('id', $id)->update($row);

        return ['verified' => 'Verified', 'rejected' => 'Rejected — the candidate sees the reason', 'done' => 'Task completed', 'waived' => 'Task waived'][$status];
    }

    /** Portal form data of a case (stored encrypted). */
    public static function data(object $case): array
    {
        if (! $case->data) {
            return [];
        }
        try {
            return json_decode(Crypt::decryptString($case->data), true) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function saveData(int $caseId, array $data): void
    {
        DB::table('onboarding_cases')->where('id', $caseId)->update(['data' => Crypt::encryptString(json_encode($data)), 'updated_at' => now()]);
    }
}
