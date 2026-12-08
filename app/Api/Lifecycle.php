<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Employee Lifecycle & Separation (applied after Onboarding; skipped until its migration has run).
 *
 *   confirmationReviews  probation reviews: reporting manager + head of department feedback, HR decision
 *                        (confirm → confirmation letter draft, extend, not confirmed → exit).
 *                        `lifecycle:daily` opens reviews 15 days before probation ends, or auto-confirms
 *                        when the employment rule needs no review.
 *   promotions/transfers approval runs through the employee master (job history, validation) + letter draft
 *   employees            + Rehire action for former employees
 *   resignations         notice period and last working day from the employee's rule, approve (not your own),
 *                        reject, withdraw → separation case
 *   terminations         + Start exit
 *   separations          notice, retention, exit interview, clearance (incl. asset recovery), full & final
 *                        settlement (maker-checker), completion: login disabled, position freed, experience
 *                        and relieving letter drafts, alumni
 *   separationTasks      clearance checklist
 */
class Lifecycle
{
    public const TYPES = ['resignation', 'termination', 'retirement', 'end_of_contract', 'absconding', 'death'];

    public const REASONS = ['Better opportunity', 'Compensation', 'Career growth', 'Relocation', 'Personal', 'Health', 'Higher studies',
        'Work environment', 'Manager', 'Performance', 'Misconduct', 'Contract end', 'Retirement', 'Other'];

    public const RECOMMENDATIONS = ['confirm', 'extend', 'not_confirmed'];

    /** Default clearance: department => title */
    public const CLEARANCE = [
        'manager' => 'Knowledge transfer and hand-over', 'it' => 'Revoke system access and collect devices',
        'admin' => 'ID card and access card returned', 'finance' => 'Advances, loans and expense claims settled',
        'hr' => 'Exit interview and exit documents',
    ];

    public static function ready(): bool
    {
        return SchemaCache::hasTable('separation_tasks') && SchemaCache::hasColumn('resignations', 'separation_case_id');
    }

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $defs['confirmationReviews'] = self::reviewsDef();
        $defs = self::jobMoves($defs);
        $defs = self::rehire($defs);
        $defs = self::resignations($defs);
        $defs['separations'] = self::separationsDef();
        $defs['separationTasks'] = self::tasksDef();

        return $defs;
    }

    private static function employeesEngine(ApiContext $ctx): ModuleEngine
    {
        return new ModuleEngine($ctx, 'employees', ModuleRegistry::get('employees'));
    }

    private static function employeeRowId(int $userId): int
    {
        return (int) DB::table('employees')->where('user_id', $userId)->value('id');
    }

    /** Draft a letter of the given type when the company has an active template for it. */
    public static function draftLetter(ApiContext $ctx, int $userId, string $type): bool
    {
        $template = DB::table('letter_templates')->where('company_id', $ctx->companyId)->where('letter_type', $type)->where('status', 'active')->orderBy('id')->first();
        if (! $template) {
            return false;
        }
        try {
            $fresh = new ApiContext($ctx->user);
            LetterService::draft(null, ['employee' => (string) $userId, 'template' => (string) $template->id], new ModuleEngine($fresh, 'letters', ModuleRegistry::get('letters')));

            return true;
        } catch (\Throwable $error) {
            report($error);

            return false;
        }
    }

    private static function notOwn(ModuleEngine $e, int $employeeUserId, string $what): void
    {
        if ($employeeUserId === (int) $e->ctx->user->id) {
            throw ValidationException::withMessages(['_' => "You cannot decide your own {$what}. Ask another approver."]);
        }
    }

    // ================================================================== probation & confirmation

    private static function reviewsDef(): array
    {
        $rec = ['confirm', 'extend', 'not_confirmed'];
        $isReviewer = fn (string $col) => fn (array $r, ModuleEngine $e) => $r['status'] === 'Open'
            && ((int) DB::table('confirmation_reviews')->where('id', $r['id'])->value($col) === (int) $e->ctx->user->id || $e->ctx->isTenantAdmin());
        $feedback = function (string $prefix) {
            return function (int $id, array $input, ModuleEngine $e) use ($prefix) {
                $review = DB::table('confirmation_reviews')->find($id);
                $reviewer = (int) $review->{"{$prefix}_id"};
                if ($reviewer !== (int) $e->ctx->user->id && ! $e->ctx->isTenantAdmin()) {
                    throw new HttpException(403, 'Only the assigned reviewer can give this feedback.');
                }
                if ((int) $review->employee_id === (int) $e->ctx->user->id) {
                    throw ValidationException::withMessages(['_' => 'You cannot review your own probation.']);
                }
                $rating = (int) ($input['rating'] ?? 0);
                $recommendation = F::matchValue((string) ($input['recommendation'] ?? ''), self::RECOMMENDATIONS);
                if ($rating < 1 || $rating > 5 || ! $recommendation) {
                    throw ValidationException::withMessages(['rating' => 'Give a rating from 1 to 5 and a recommendation.']);
                }
                DB::table('confirmation_reviews')->where('id', $id)->update([
                    "{$prefix}_rating" => $rating, "{$prefix}_recommendation" => $recommendation,
                    "{$prefix}_comments" => mb_substr(trim((string) ($input['comments'] ?? '')), 0, 2000) ?: null, "{$prefix}_at" => now(), 'updated_at' => now(),
                ]);

                return 'Feedback saved';
            };
        };
        $fields = [F::field('rating', 'Rating (1 = poor, 5 = excellent)', 'select', ['required' => true, 'options' => ['1', '2', '3', '4', '5']]),
            F::field('recommendation', 'Recommendation', 'select', ['required' => true, 'options' => ['Confirm', 'Extend', 'Not Confirmed']]),
            F::field('comments', 'Comments', 'textarea')];

        return [
            'title' => 'Confirmation Reviews', 'table' => 'confirmation_reviews', 'self' => null, 'employee' => 'read',
            // employees see only the reviews they have to give (as manager or head of department)
            'scope' => function ($q, ModuleEngine $e) {
                $e->applyTenantScope($q, 'confirmation_reviews', 't');
                if ($e->ctx->isEmployee()) {
                    $uid = $e->ctx->user->id;
                    $q->where(fn ($w) => $w->where('t.manager_id', $uid)->orWhere('t.hod_id', $uid));
                } elseif (($allowed = AccessScope::allowedUserIds($e->ctx)) !== null) {
                    $uid = $e->ctx->user->id;
                    $q->where(fn ($w) => $w->whereIn('t.employee_id', $allowed ?: [0])->orWhere('t.manager_id', $uid)->orWhere('t.hod_id', $uid));
                }
            },
            'fields' => [
                'employee' => F::user('employee_id'),
                'dueDate' => F::date('due_date'),
                'manager' => F::expr('(select u.name from users u where u.id = t.manager_id)'),
                'managerRating' => F::expr('t.manager_rating', 'int'),
                'managerRecommendation' => F::expr("initcap(replace(t.manager_recommendation, '_', ' '))"),
                'managerComments' => F::expr('t.manager_comments'),
                'hod' => F::expr('(select u.name from users u where u.id = t.hod_id)'),
                'hodRating' => F::expr('t.hod_rating', 'int'),
                'hodRecommendation' => F::expr("initcap(replace(t.hod_recommendation, '_', ' '))"),
                'hodComments' => F::expr('t.hod_comments'),
                'decision' => F::expr("initcap(replace(t.decision, '_', ' '))"),
                'hrComments' => F::expr('t.hr_comments'),
            ],
            'status' => F::statusCol('status', ['open', 'decided']),
            'statusLocked' => true,
            'create' => function (array $input, ModuleEngine $e) {
                if ($e->blank($input['employee'] ?? null)) {
                    throw ValidationException::withMessages(['employee' => 'Choose the employee.']);
                }
                $uid = $e->resolveUser((string) $input['employee'], 'employee');
                if (! AccessScope::covers($e->ctx, $uid)) {
                    throw ValidationException::withMessages(['employee' => 'That person is outside your access scope.']);
                }

                return self::openReview($uid, (int) $e->ctx->companyId) ?? throw ValidationException::withMessages(['employee' => 'Only employees on probation with an open probation end date can be reviewed, once per probation.']);
            },
            'update' => fn () => throw ValidationException::withMessages(['_' => 'Use the feedback and decision actions.']),
            'rowActions' => [
                'managerFeedback' => ['label' => 'Manager feedback', 'icon' => 'check', 'ability' => 'read', 'fields' => $fields,
                    'visible' => $isReviewer('manager_id'), 'handle' => $feedback('manager')],
                'hodFeedback' => ['label' => 'Head of department feedback', 'icon' => 'check', 'ability' => 'read', 'fields' => $fields,
                    'visible' => $isReviewer('hod_id'), 'handle' => $feedback('hod')],
                'decide' => ['label' => 'HR decision', 'icon' => 'arrow-up-circle', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-employees'],
                    'fields' => [F::field('decision', 'Decision', 'select', ['required' => true, 'options' => ['Confirm', 'Extend', 'Not Confirmed']]),
                        F::field('days', 'Extend by (days)', 'number', ['showIf' => ['decision' => 'Extend']]),
                        F::field('comments', 'HR comments', 'textarea')],
                    'visible' => fn (array $r) => $r['status'] === 'Open',
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::decide($id, $input, $e)],
            ],
        ];
    }

    /** Open a review for an employee on probation (null when not applicable or one is already open). */
    public static function openReview(int $userId, int $companyId): ?int
    {
        $emp = DB::table('employees')->where('user_id', $userId)->first();
        if (! $emp || ! in_array($emp->confirmation_status, ['on_probation', 'extended'], true) || ! $emp->probation_end_date) {
            return null;
        }
        if (DB::table('confirmation_reviews')->where('employee_id', $userId)->where('status', 'open')->exists()) {
            return null;
        }
        $hod = $emp->department_id ? DB::table('departments')->where('id', $emp->department_id)->value('head_id') : null;

        return (int) DB::table('confirmation_reviews')->insertGetId([
            'company_id' => $companyId, 'employee_id' => $userId, 'due_date' => $emp->probation_end_date,
            'manager_id' => $emp->reporting_manager_id, 'hod_id' => $hod && (int) $hod !== $userId ? $hod : null,
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private static function decide(int $id, array $input, ModuleEngine $e): string
    {
        $review = DB::table('confirmation_reviews')->find($id);
        self::notOwn($e, (int) $review->employee_id, 'probation review');
        $decision = F::matchValue((string) ($input['decision'] ?? ''), self::RECOMMENDATIONS);
        if (! $decision) {
            throw ValidationException::withMessages(['decision' => 'Choose a decision.']);
        }
        $employees = self::employeesEngine($e->ctx);
        $rowId = self::employeeRowId((int) $review->employee_id);
        $message = match ($decision) {
            'confirm' => $employees->runAction($rowId, 'confirm', [])['message'] ?? 'Employee confirmed',
            'extend' => $employees->runAction($rowId, 'extendProbation', ['days' => $input['days'] ?? 0, 'reason' => $input['comments'] ?? null])['message'] ?? 'Probation extended',
            default => null,
        };
        if ($decision === 'not_confirmed') {
            $emp = DB::table('employees')->find($rowId);
            $rule = EmployeeMaster::ruleFor($e->ctx->companyId, $emp);
            $notice = $rule ? (int) $rule->notice_days_probation : (int) ($emp->notice_period_days ?? 0);
            $termId = (int) DB::table('terminations')->insertGetId([
                'employee_id' => $review->employee_id, 'termination_type' => 'Probation not confirmed', 'termination_date' => now()->addDays($notice)->toDateString(),
                'notice_date' => now()->toDateString(), 'notice_period' => (string) $notice, 'reason' => mb_substr((string) ($input['comments'] ?? 'Probation not confirmed'), 0, 1000),
                'status' => 'in progress', 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            self::createCase($e->ctx, (int) $review->employee_id, 'termination', now()->toDateString(), $notice, now()->addDays($notice)->toDateString(),
                ['termination_id' => $termId, 'reason_category' => 'Performance', 'reason' => 'Probation not confirmed', 'eligible_for_rehire' => false]);
            $message = 'Not confirmed — a termination and exit process were started';
        }
        DB::table('confirmation_reviews')->where('id', $id)->update(['decision' => $decision, 'extension_days' => $decision === 'extend' ? (int) ($input['days'] ?? 0) : null,
            'hr_comments' => mb_substr(trim((string) ($input['comments'] ?? '')), 0, 2000) ?: null, 'decided_by' => $e->ctx->user->id, 'decided_at' => now(),
            'status' => 'decided', 'updated_at' => now()]);
        if ($decision === 'confirm' && self::draftLetter($e->ctx, (int) $review->employee_id, 'confirmation')) {
            $message .= ' — a confirmation letter draft is ready on Letters';
        }

        return $message;
    }

    /** Daily: open reviews 15 days ahead, auto-confirm when the rule needs no review. Returns [reviews, confirmed]. */
    public static function runProbation(): array
    {
        $opened = $confirmed = 0;
        $rows = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')
            ->whereIn('e.confirmation_status', ['on_probation', 'extended'])->whereNotNull('e.probation_end_date')
            ->where('e.probation_end_date', '<=', now()->addDays(15)->toDateString())->where('u.status', 'active')
            ->get(['e.id', 'e.user_id', 'e.probation_end_date', 'e.confirmation_status']);
        foreach ($rows as $row) {
            $companyId = (int) (companyId((int) $row->user_id) ?? 0);
            $owner = User::find($companyId);
            if (! $owner) {
                continue;
            }
            $ctx = new ApiContext($owner);
            $rule = EmployeeMaster::ruleFor($companyId, DB::table('employees')->find($row->id));
            if ($rule && ! $rule->confirmation_review && $row->confirmation_status === 'on_probation') {
                if ($row->probation_end_date <= now()->toDateString()) {
                    self::employeesEngine($ctx)->runAction((int) $row->id, 'confirm', []);
                    self::draftLetter($ctx, (int) $row->user_id, 'confirmation');
                    $confirmed++;
                }
                continue;
            }
            if (self::openReview((int) $row->user_id, $companyId)) {
                $opened++;
                try {
                    $review = DB::table('confirmation_reviews')->where('employee_id', $row->user_id)->where('status', 'open')->first();
                    foreach (array_filter([$review->manager_id, $review->hod_id]) as $reviewer) {
                        app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser((int) $reviewer, 'probation.review',
                            ['employee' => (string) DB::table('users')->where('id', $row->user_id)->value('name'), 'due_date' => (string) $row->probation_end_date]);
                    }
                } catch (\Throwable $notifyError) {
                    report($notifyError);
                }
            }
        }

        return [$opened, $confirmed];
    }

    // ================================================================== promotions / transfers / rehire

    private static function jobMoves(array $defs): array
    {
        $move = function (string $table, string $what, \Closure $changes, string $letter) {
            return [
                'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true,
                    'fields' => [F::field('comments', 'Comments', 'textarea')],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) use ($table, $what, $changes, $letter) {
                        $row = DB::table($table)->find($id);
                        self::notOwn($e, (int) $row->employee_id, $what);
                        $input2 = $changes($row);
                        $rowId = self::employeeRowId((int) $row->employee_id);
                        if ($input2 && $rowId) {
                            $date = substr((string) ($row->effective_date ?? now()->toDateString()), 0, 10);
                            if ($date > now()->toDateString()) {
                                // future effective date: schedule it (applied by employees:apply-job-changes)
                                DB::table('employee_job_changes')->insert(['company_id' => $e->ctx->companyId, 'employee_id' => $row->employee_id,
                                    'effective_date' => $date, 'changes' => json_encode(array_combine(array_map(fn ($k) => EmployeeMaster::JOB_FIELDS[$k], array_keys($input2)), array_values($input2))),
                                    'reason' => ucfirst($what), 'status' => 'scheduled', 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
                            } else {
                                self::employeesEngine($e->ctx)->update($rowId, $input2); // validation + job history
                            }
                        }
                        $update = ['status' => 'approved', 'updated_at' => now()];
                        if (SchemaCache::hasColumn($table, 'approved_by')) {
                            $update += ['approved_by' => $e->ctx->user->id, 'approved_at' => now()];
                        }
                        DB::table($table)->where('id', $id)->update($update);
                        $drafted = self::draftLetter($e->ctx, (int) $row->employee_id, $letter);

                        return ucfirst($what) . ' approved — the employee record and job history were updated' . ($drafted ? "; a {$letter} letter draft is ready" : '');
                    }],
                'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true,
                    'fields' => [F::field('comments', 'Reason', 'textarea')],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) use ($table, $what) {
                        self::notOwn($e, (int) DB::table($table)->where('id', $id)->value('employee_id'), $what);
                        DB::table($table)->where('id', $id)->update(['status' => 'rejected', 'updated_at' => now()]);

                        return ucfirst($what) . ' rejected';
                    }],
            ];
        };
        $name = fn (string $t, $id) => $id ? DB::table($t)->where('id', $id)->value('name') : null;
        $defs['promotions']['rowActions'] = $move('promotions', 'promotion', fn ($p) => array_filter(['designation' => $name('designations', $p->designation_id)]), 'promotion');
        $defs['transfers']['rowActions'] = $move('employee_transfers', 'transfer', fn ($t) => array_filter([
            'location' => $name('branches', $t->to_branch_id), 'department' => $name('departments', $t->to_department_id), 'designation' => $name('designations', $t->to_designation_id),
        ]), 'transfer');

        return $defs;
    }

    private static function rehire(array $defs): array
    {
        $defs['employees']['rowActions']['rehire'] = [
            'label' => 'Rehire', 'icon' => 'log-in', 'admin' => true, 'permission' => ['create-employees'],
            'fields' => [F::field('joined', 'New joining date', 'date', ['required' => true]), F::field('reason', 'Note', 'textarea')],
            'visible' => fn (array $r) => ($r['status'] ?? '') === 'Inactive',
            'handle' => function (int $id, array $input, ModuleEngine $e) {
                $emp = DB::table('employees')->find($id);
                $case = DB::table('separation_cases')->where('employee_id', $emp->user_id)->where('status', 'completed')->orderByDesc('id')->first();
                if ($case && ! $case->eligible_for_rehire) {
                    throw ValidationException::withMessages(['_' => 'This person was marked as not eligible for rehire at exit.']);
                }
                $joined = $e->convert('employees', 'date_of_joining', $input['joined'] ?? null, 'joined');
                if (! $joined) {
                    throw ValidationException::withMessages(['joined' => 'Enter the new joining date.']);
                }
                $previous = $emp->date_of_joining;
                DB::table('users')->where('id', $emp->user_id)->update(['status' => 'active', 'updated_at' => now()]);
                DB::table('employees')->where('id', $id)->update(['confirmation_status' => null, 'confirmation_date' => null, 'probation_end_date' => null, 'updated_at' => now()]);
                self::employeesEngine($e->ctx)->update($id, ['joined' => $joined, 'status' => 'Active']); // new probation from the rules
                DB::table('employee_job_changes')->insert(['company_id' => $e->ctx->companyId, 'employee_id' => $emp->user_id, 'effective_date' => $joined,
                    'changes' => json_encode(['Employment' => 'Rehired']), 'previous' => json_encode(['Employment' => 'Separated (joined ' . $previous . ')']),
                    'reason' => mb_substr((string) ($input['reason'] ?? 'Rehired'), 0, 255) ?: 'Rehired', 'status' => 'applied', 'applied_at' => now(),
                    'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);

                return 'Rehired — login enabled; probation restarts from the new joining date';
            },
        ];

        return $defs;
    }

    // ================================================================== resignations

    private static function resignations(array $defs): array
    {
        $defs['resignations']['status'] = F::statusCol('status', ['pending', 'approved', 'rejected', 'withdrawn', 'retained', 'completed']);
        $defs['resignations']['statusLocked'] = true;
        $defs['resignations']['fields']['earlyRelease'] = F::bool('early_release_requested');
        $defs['resignations']['fields']['separation'] = F::expr("(select initcap(replace(s.status, '_', ' ')) from separation_cases s where s.id = t.separation_case_id)");
        $defs['resignations']['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
            if (! $creating) {
                $status = DB::table('resignations')->where('id', $id)->value('status');
                if ($status !== 'pending') {
                    throw ValidationException::withMessages(['_' => 'Only pending resignations can be changed.']);
                }
            }
            $uid = (int) ($row['employee_id'] ?? DB::table('resignations')->where('id', $id)->value('employee_id'));
            if ($creating) {
                if (DB::table('resignations')->where('employee_id', $uid)->whereIn('status', ['pending', 'approved'])->exists()) {
                    throw ValidationException::withMessages(['_' => 'There is already an open resignation for this employee.']);
                }
                $row['resignation_date'] ??= now()->toDateString();
                $row['status'] = 'pending';
            }
            $date = $row['resignation_date'] ?? DB::table('resignations')->where('id', $id)->value('resignation_date');
            $notice = (int) (DB::table('employees')->where('user_id', $uid)->value('notice_period_days') ?? 30);
            if (empty($row['notice_period'])) {
                $row['notice_period'] = (string) $notice;
            }
            $standard = date('Y-m-d', strtotime($date . ' +' . (int) $row['notice_period'] . ' days'));
            $row['last_working_day'] ??= $standard;
            if ($row['last_working_day'] < $date) {
                throw ValidationException::withMessages(['lastDay' => 'The last working day cannot be before the resignation date.']);
            }
            $row['early_release_requested'] = $row['last_working_day'] < $standard;

            return $row;
        };
        $defs['resignations']['rowActions'] = [
            'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-resignations', 'edit-employees'],
                'fields' => [F::field('lastDay', 'Agreed last working day', 'date', ['help' => 'Empty = as requested.']),
                    F::field('buyoutDays', 'Notice days waived / bought out', 'number'),
                    F::field('regretted', 'Regretted loss?', 'select', ['options' => ['No', 'Yes']])],
                'visible' => fn (array $r) => $r['status'] === 'Pending',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $r = DB::table('resignations')->find($id);
                    self::notOwn($e, (int) $r->employee_id, 'resignation');
                    $lwd = ! $e->blank($input['lastDay'] ?? null) ? $e->convert('resignations', 'last_working_day', $input['lastDay'], 'lastDay') : $r->last_working_day;
                    $caseId = self::createCase($e->ctx, (int) $r->employee_id, 'resignation', $r->resignation_date, (int) $r->notice_period, $lwd, [
                        'resignation_id' => $id, 'buyout_days' => max(0, (int) ($input['buyoutDays'] ?? 0)), 'reason' => $r->reason,
                        'regretted' => strcasecmp((string) ($input['regretted'] ?? 'No'), 'Yes') === 0,
                    ]);
                    DB::table('resignations')->where('id', $id)->update(['status' => 'approved', 'last_working_day' => $lwd, 'separation_case_id' => $caseId,
                        'approved_by' => $e->ctx->user->id, 'approved_at' => now(), 'updated_at' => now()]);

                    return 'Resignation approved — exit process started (last working day ' . $lwd . ')';
                }],
            'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => ['edit-resignations', 'edit-employees'],
                'visible' => fn (array $r) => $r['status'] === 'Pending',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    self::notOwn($e, (int) DB::table('resignations')->where('id', $id)->value('employee_id'), 'resignation');
                    DB::table('resignations')->where('id', $id)->update(['status' => 'rejected', 'updated_at' => now()]);

                    return 'Resignation rejected';
                }],
            'withdraw' => ['label' => 'Withdraw resignation', 'icon' => 'x', 'ability' => 'read', 'confirm' => 'Withdraw this resignation?',
                'visible' => fn (array $r, ModuleEngine $e) => in_array($r['status'], ['Pending', 'Approved'], true),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::withdraw((int) DB::table('resignations')->where('id', $id)->value('separation_case_id'), $id, $e)],
        ];

        $defs['terminations']['rowActions'] = ($defs['terminations']['rowActions'] ?? []) + [
            'startExit' => ['label' => 'Start exit process', 'icon' => 'arrow-up-circle', 'admin' => true, 'permission' => ['edit-terminations', 'edit-employees'],
                'fields' => [F::field('lastDay', 'Last working day', 'date', ['required' => true]), F::field('noticeDays', 'Notice period (days)', 'number')],
                'visible' => fn (array $r) => ! DB::table('separation_cases')->where('termination_id', $r['id'])->exists(),
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $t = DB::table('terminations')->find($id);
                    self::notOwn($e, (int) $t->employee_id, 'termination');
                    $lwd = $e->convert('terminations', 'termination_date', $input['lastDay'] ?? null, 'lastDay') ?? $t->termination_date;
                    self::createCase($e->ctx, (int) $t->employee_id, 'termination', now()->toDateString(), (int) ($input['noticeDays'] ?? 0), $lwd,
                        ['termination_id' => $id, 'reason' => $t->reason, 'reason_category' => 'Misconduct', 'eligible_for_rehire' => false]);
                    DB::table('terminations')->where('id', $id)->update(['status' => 'in progress', 'updated_at' => now()]);

                    return 'Exit process started';
                }],
        ];

        return $defs;
    }

    // ================================================================== separations

    /** Create a separation case with the default clearance and one task per asset still assigned. */
    public static function createCase(ApiContext $ctx, int $userId, string $type, string $noticeDate, int $noticeDays, string $lwd, array $extra = []): int
    {
        if (DB::table('separation_cases')->where('employee_id', $userId)->whereNotIn('status', ['completed', 'withdrawn', 'retained'])->exists()) {
            throw ValidationException::withMessages(['_' => 'This employee already has an open exit process.']);
        }
        if ($lwd < $noticeDate) {
            throw ValidationException::withMessages(['lastDay' => 'The last working day cannot be before the notice date.']);
        }
        $id = (int) DB::table('separation_cases')->insertGetId($extra + [
            'company_id' => $ctx->companyId, 'employee_id' => $userId, 'separation_type' => $type, 'notice_date' => $noticeDate,
            'notice_days' => $noticeDays, 'last_working_day' => $lwd, 'status' => 'notice', 'created_by' => $ctx->user->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $i = 0;
        foreach (self::CLEARANCE as $dept => $title) {
            DB::table('separation_tasks')->insert(['company_id' => $ctx->companyId, 'case_id' => $id, 'department' => $dept, 'title' => $title,
                'status' => 'pending', 'sort_order' => ++$i, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (DB::table('asset_assignments as aa')->join('assets as a', 'a.id', '=', 'aa.asset_id')->where('aa.employee_id', $userId)->whereNull('aa.checkin_date')
            ->get(['aa.id', 'a.name', 'a.serial_number']) as $asset) {
            DB::table('separation_tasks')->insert(['company_id' => $ctx->companyId, 'case_id' => $id, 'department' => 'assets',
                'title' => 'Return asset: ' . $asset->name . ($asset->serial_number ? " ({$asset->serial_number})" : ''), 'asset_assignment_id' => $asset->id,
                'status' => 'pending', 'sort_order' => ++$i, 'created_at' => now(), 'updated_at' => now()]);
        }
        AuditLog::record('created', 'separations', $id, 'Exit process started (' . str_replace('_', ' ', $type) . ", last working day {$lwd})", [], $ctx->user, $ctx->companyId);

        return $id;
    }

    private static function separationsDef(): array
    {
        $cleared = "(select count(*) from separation_tasks k where k.case_id = t.id and k.status in ('cleared', 'waived'))";
        $all = '(select count(*) from separation_tasks k where k.case_id = t.id)';
        $open = fn (array $r) => ! in_array($r['status'], ['Completed', 'Withdrawn', 'Retained'], true);

        return [
            'title' => 'Separations', 'table' => 'separation_cases', 'self' => 'employee_id', 'employee' => 'read',
            'fields' => [
                'employee' => F::user('employee_id'),
                'type' => F::col('separation_type', null, ['values' => self::TYPES]),
                'noticeDate' => F::date('notice_date'),
                'noticeDays' => F::ranged('notice_days', 0, 365, true),
                'lastWorkingDay' => F::date('last_working_day'),
                'buyoutDays' => F::ranged('buyout_days', 0, 365, true),
                'reasonCategory' => F::col('reason_category', null, ['values' => self::REASONS]),
                'reason' => F::col('reason'),
                'regretted' => F::bool('regretted'),
                'eligibleForRehire' => F::bool('eligible_for_rehire'),
                'retention' => F::expr("initcap(t.retention_status)"),
                'clearance' => F::expr("{$cleared} || ' / ' || {$all}"),
                'exitInterview' => F::expr("case when t.exit_interview_at is null then 'Pending' else 'Done' end"),
                'fnfTotal' => F::expr('t.fnf_total', 'number'),
                'fnfStatus' => F::expr("initcap(t.fnf_status)"),
                'fnfBreakup' => F::expr("(select string_agg(j->>'label' || ': ' || (j->>'amount'), '; ') from json_array_elements(coalesce(t.fnf::json, '[]'::json)) j)"),
                'department' => F::expr('(select d.name from employees e join departments d on d.id = e.department_id where e.user_id = t.employee_id)'),
            ],
            'status' => F::statusCol('status', ['notice', 'clearance', 'completed', 'withdrawn', 'retained']),
            'statusLocked' => true,
            'create' => function (array $input, ModuleEngine $e) {
                if ($e->ctx->isEmployee()) {
                    throw new HttpException(403, 'Employees resign through Resignations.');
                }
                $input['type'] ??= 'end_of_contract';
                $input['noticeDate'] ??= now()->toDateString();
                $row = $e->toDbRow($input, false); // creating checks happen in createCase()
                if ($e->blank($input['employee'] ?? null) || $e->blank($input['lastWorkingDay'] ?? null)) {
                    throw ValidationException::withMessages(['lastWorkingDay' => 'Choose the employee and the last working day.']);
                }
                $type = F::matchValue((string) $input['type'], self::TYPES)
                    ?? throw ValidationException::withMessages(['type' => 'Choose a valid separation type.']);
                unset($row['employee_id'], $row['separation_type'], $row['notice_date'], $row['notice_days'], $row['last_working_day']);

                return self::createCase($e->ctx, (int) $e->resolveUser((string) $input['employee'], 'employee'), $type,
                    $e->convert('separation_cases', 'notice_date', $input['noticeDate'] ?? now()->toDateString(), 'noticeDate'), (int) ($input['noticeDays'] ?? 0),
                    $e->convert('separation_cases', 'last_working_day', $input['lastWorkingDay'], 'lastWorkingDay'), $row);
            },
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                if ($id && in_array(DB::table('separation_cases')->where('id', $id)->value('status'), ['completed', 'withdrawn', 'retained'], true)) {
                    throw ValidationException::withMessages(['_' => 'This exit is closed.']);
                }
                if ($e->ctx->isEmployee()) {
                    throw new HttpException(403, 'HR maintains the exit details.');
                }
                unset($row['employee_id'], $row['separation_type']);

                return $row;
            },
            'delete' => fn () => throw ValidationException::withMessages(['_' => 'Exit records are kept. Withdraw or complete the exit instead.']),
            'rowActions' => [
                'retain' => ['label' => 'Employee retained', 'icon' => 'check', 'admin' => true, 'permission' => ['edit-employees'],
                    'fields' => [F::field('note', 'What was agreed', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => in_array($r['status'], ['Notice', 'Clearance'], true) && $r['type'] === 'Resignation',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $c = DB::table('separation_cases')->find($id);
                        self::notOwn($e, (int) $c->employee_id, 'exit');
                        DB::table('separation_cases')->where('id', $id)->update(['status' => 'retained', 'retention_status' => 'retained',
                            'retention_note' => mb_substr((string) ($input['note'] ?? ''), 0, 2000), 'updated_at' => now()]);
                        if ($c->resignation_id) {
                            DB::table('resignations')->where('id', $c->resignation_id)->update(['status' => 'retained', 'updated_at' => now()]);
                        }

                        return 'Marked as retained — the resignation is closed';
                    }],
                'exitInterview' => ['label' => 'Exit interview', 'icon' => 'check', 'ability' => 'read',
                    'fields' => [
                        F::field('reasonCategory', 'Main reason for leaving', 'select', ['required' => true, 'options' => self::REASONS]),
                        F::field('overall', 'Overall experience (1–5)', 'select', ['required' => true, 'options' => ['1', '2', '3', '4', '5']]),
                        F::field('manager', 'Relationship with manager (1–5)', 'select', ['options' => ['1', '2', '3', '4', '5']]),
                        F::field('growth', 'Learning and growth (1–5)', 'select', ['options' => ['1', '2', '3', '4', '5']]),
                        F::field('pay', 'Compensation and benefits (1–5)', 'select', ['options' => ['1', '2', '3', '4', '5']]),
                        F::field('recommend', 'Would you recommend us as an employer?', 'select', ['options' => ['Yes', 'No']]),
                        F::field('rejoin', 'Would you consider rejoining?', 'select', ['options' => ['Yes', 'No']]),
                        F::field('comments', 'Anything else we should know?', 'textarea'),
                    ],
                    'visible' => fn (array $r, ModuleEngine $e) => in_array($r['status'], ['Notice', 'Clearance'], true) && $r['exitInterview'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $reason = F::matchValue((string) ($input['reasonCategory'] ?? ''), self::REASONS);
                        if (! $reason || ! in_array((string) ($input['overall'] ?? ''), ['1', '2', '3', '4', '5'], true)) {
                            throw ValidationException::withMessages(['reasonCategory' => 'Choose the main reason and an overall rating.']);
                        }
                        $answers = array_intersect_key($input, array_flip(['overall', 'manager', 'growth', 'pay', 'recommend', 'rejoin', 'comments']));
                        DB::table('separation_cases')->where('id', $id)->update(['exit_interview' => json_encode($answers + ['by' => $e->ctx->user->name]),
                            'exit_interview_at' => now(), 'reason_category' => $reason, 'updated_at' => now()]);
                        DB::table('separation_tasks')->where('case_id', $id)->where('department', 'hr')->where('status', 'pending')
                            ->update(['note' => 'Exit interview recorded', 'updated_at' => now()]);

                        return 'Exit interview recorded — thank you';
                    }],
                'computeFnf' => ['label' => 'Calculate full & final', 'icon' => 'arrow-up-circle', 'admin' => true, 'permission' => ['edit-employees'],
                    'fields' => [F::field('adjustments', 'Other items (one per line: label = amount, negative to recover)', 'textarea',
                        ['placeholder' => "Bonus = 15000\nSalary advance = -5000"])],
                    'visible' => fn (array $r) => $r['status'] !== 'Completed' && in_array($r['fnfStatus'], ['Pending', 'Draft'], true) && ! in_array($r['status'], ['Withdrawn', 'Retained'], true),
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::computeFnf($id, (string) ($input['adjustments'] ?? ''), $e)],
                'approveFnf' => ['label' => 'Approve full & final', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-employees'],
                    'confirm' => 'Approve this settlement? It is locked afterwards.',
                    'visible' => fn (array $r) => $r['fnfStatus'] === 'Draft',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $c = DB::table('separation_cases')->find($id);
                        self::notOwn($e, (int) $c->employee_id, 'settlement');
                        if ($e->ctx->tier !== 'company' && (int) $c->fnf_by === (int) $e->ctx->user->id) {
                            throw ValidationException::withMessages(['_' => 'You calculated this settlement, so someone else has to approve it.']);
                        }
                        DB::table('separation_cases')->where('id', $id)->update(['fnf_status' => 'approved', 'fnf_approved_by' => $e->ctx->user->id, 'fnf_approved_at' => now(), 'updated_at' => now()]);

                        return 'Full & final settlement approved';
                    }],
                'complete' => ['label' => 'Complete exit', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-employees'],
                    'confirm' => 'Complete the exit? The login is disabled, the position is freed and the experience / relieving letters are drafted.',
                    'visible' => $open,
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::complete($id, $e)],
                'withdraw' => ['label' => 'Withdraw exit', 'icon' => 'x', 'admin' => true, 'permission' => ['edit-employees'], 'confirm' => 'Withdraw this exit process?',
                    'visible' => $open,
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::withdraw($id, (int) DB::table('separation_cases')->where('id', $id)->value('resignation_id'), $e)],
            ],
            'formConfig' => ['labels' => ['employee' => 'Employee', 'type' => 'Type', 'noticeDate' => 'Notice date', 'noticeDays' => 'Notice days',
                'lastWorkingDay' => 'Last working day', 'reasonCategory' => 'Reason', 'reason' => 'Details'], 'locked' => ['employee', 'lastWorkingDay']],
        ];
    }

    private static function withdraw(int $caseId, int $resignationId, ModuleEngine $e): string
    {
        $resignation = $resignationId ? DB::table('resignations')->find($resignationId) : null;
        $owner = (int) ($resignation->employee_id ?? DB::table('separation_cases')->where('id', $caseId)->value('employee_id'));
        if ($e->ctx->isEmployee() && $owner !== (int) $e->ctx->user->id) {
            throw new HttpException(403, 'You can only withdraw your own resignation.');
        }
        if ($caseId) {
            $case = DB::table('separation_cases')->find($caseId);
            if ($case && in_array($case->status, ['completed', 'withdrawn', 'retained'], true)) {
                throw ValidationException::withMessages(['_' => 'This exit is already closed.']);
            }
            if ($case && $e->ctx->isEmployee() && $case->last_working_day <= now()->toDateString()) {
                throw ValidationException::withMessages(['_' => 'Your last working day has passed. Please talk to HR.']);
            }
            DB::table('separation_cases')->where('id', $caseId)->update(['status' => 'withdrawn', 'updated_at' => now()]);
        }
        if ($resignation) {
            DB::table('resignations')->where('id', $resignation->id)->update(['status' => 'withdrawn', 'withdrawn_at' => now(), 'updated_at' => now()]);
        }

        return 'Resignation withdrawn';
    }

    /** Full & final: pending salary, leave encashment, notice shortfall, gratuity, clearance recoveries, other items. */
    private static function computeFnf(int $id, string $adjustments, ModuleEngine $e): string
    {
        $c = DB::table('separation_cases')->find($id);
        $emp = DB::table('employees')->where('user_id', $c->employee_id)->first();
        $basic = (float) (DB::table('employee_salaries')->where('employee_id', $c->employee_id)->orderByDesc('id')->value('basic_salary') ?? 0);
        $perDay = round($basic / 30, 2);
        $lwd = strtotime($c->last_working_day);
        $items = [];
        $daysWorked = (int) date('j', $lwd);
        $items[] = ['label' => 'Salary for ' . date('M Y', $lwd) . " ({$daysWorked} days)", 'amount' => round($basic / (int) date('t', $lwd) * $daysWorked, 2)];
        $leave = (float) DB::table('leave_balances')->where('employee_id', $c->employee_id)->where('year', (int) date('Y', $lwd))->sum('remaining_days');
        if ($leave > 0) {
            $items[] = ['label' => "Leave encashment ({$leave} days)", 'amount' => round($leave * $perDay, 2)];
        }
        $served = (int) floor((min($lwd, strtotime($c->notice_date . " +{$c->notice_days} days")) - strtotime($c->notice_date)) / 86400);
        $shortfall = max(0, (int) $c->notice_days - $served - (int) $c->buyout_days);
        if ($shortfall > 0 && $c->separation_type === 'resignation') {
            $items[] = ['label' => "Notice shortfall recovery ({$shortfall} days)", 'amount' => -round($shortfall * $perDay, 2)];
        }
        if ($emp && $emp->date_of_joining) {
            // Payment of Gratuity Act: 15/26 × last basic × completed years; eligible from 4 years 240 days of service
            $days = (int) floor(($lwd - strtotime($emp->date_of_joining)) / 86400);
            $years = intdiv($days, 365);
            $rest = $days % 365;
            if ($years >= 5 || ($years === 4 && $rest >= 240)) {
                $countYears = $years + ($rest >= 183 ? 1 : 0);
                $items[] = ['label' => "Gratuity ({$countYears} years)", 'amount' => min(2000000, round(15 / 26 * $basic * $countYears, 2))];
            }
        }
        foreach (DB::table('separation_tasks')->where('case_id', $id)->where('recovery_amount', '>', 0)->get() as $t) {
            $items[] = ['label' => 'Recovery: ' . $t->title, 'amount' => -round((float) $t->recovery_amount, 2)];
        }
        foreach (preg_split('/\r?\n/', $adjustments) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$label, $amount] = array_pad(array_map('trim', explode('=', $line, 2)), 2, '');
            $amount = str_replace([',', '₹', ' '], '', $amount);
            if ($label === '' || ! is_numeric($amount)) {
                throw ValidationException::withMessages(['adjustments' => "Write each item as label = amount (\"{$line}\")."]);
            }
            $items[] = ['label' => mb_substr($label, 0, 100), 'amount' => round((float) $amount, 2)];
        }
        $total = round(array_sum(array_column($items, 'amount')), 2);
        DB::table('separation_cases')->where('id', $id)->update(['fnf' => json_encode($items), 'fnf_total' => $total, 'fnf_status' => 'draft',
            'fnf_by' => $e->ctx->user->id, 'status' => $c->status === 'notice' ? 'clearance' : $c->status, 'updated_at' => now()]);

        return 'Full & final calculated: ₹' . number_format($total, 2) . ($basic <= 0 ? ' (no active salary found — add one or enter the amounts as other items)' : '');
    }

    private static function complete(int $id, ModuleEngine $e): string
    {
        $c = DB::table('separation_cases')->find($id);
        self::notOwn($e, (int) $c->employee_id, 'exit');
        $problems = [];
        $open = DB::table('separation_tasks')->where('case_id', $id)->where('status', 'pending')->pluck('title')->all();
        if ($open) {
            $problems[] = 'clear: ' . implode(', ', $open);
        }
        if ($c->fnf_status !== 'approved' && $c->separation_type !== 'death') {
            $problems[] = 'approve the full & final settlement';
        }
        if ($c->last_working_day > now()->toDateString()) {
            $problems[] = 'wait until the last working day (' . $c->last_working_day . ')';
        }
        if ($problems) {
            throw ValidationException::withMessages(['_' => 'Not ready — ' . implode('; ', $problems) . '.']);
        }
        DB::transaction(function () use ($c, $id, $e) {
            DB::table('users')->where('id', $c->employee_id)->update(['status' => 'inactive', 'updated_at' => now()]);
            DB::table('personal_access_tokens')->where('tokenable_id', $c->employee_id)->where('tokenable_type', 'like', '%User')->delete();
            DB::table('employees')->where('user_id', $c->employee_id)->update(['position_id' => null, 'updated_at' => now()]);
            if ($c->resignation_id) {
                DB::table('resignations')->where('id', $c->resignation_id)->update(['status' => 'completed', 'updated_at' => now()]);
            }
            if ($c->termination_id) {
                DB::table('terminations')->where('id', $c->termination_id)->update(['status' => 'completed', 'updated_at' => now()]);
            }
            DB::table('separation_cases')->where('id', $id)->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
            DB::table('employee_job_changes')->insert(['company_id' => $e->ctx->companyId, 'employee_id' => $c->employee_id, 'effective_date' => $c->last_working_day,
                'changes' => json_encode(['Employment' => 'Separated (' . str_replace('_', ' ', $c->separation_type) . ')']), 'previous' => json_encode(['Employment' => 'Active']),
                'reason' => $c->reason_category ?? 'Exit', 'status' => 'applied', 'applied_at' => now(), 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
        });
        $letters = array_filter([self::draftLetter($e->ctx, (int) $c->employee_id, 'experience') ? 'experience' : null,
            in_array($c->separation_type, ['resignation', 'retirement', 'end_of_contract'], true) && self::draftLetter($e->ctx, (int) $c->employee_id, 'relieving') ? 'relieving' : null]);

        return 'Exit completed — login disabled and position freed' . ($letters ? '; ' . implode(' and ', $letters) . ' letter drafts are ready on Letters' : '');
    }

    private static function tasksDef(): array
    {
        return [
            'title' => 'Exit Clearance', 'table' => 'separation_tasks', 'self' => null, 'employee' => 'hidden', 'parent' => 'case_id',
            'fields' => [
                'employee' => F::expr('(select u.name from separation_cases s join users u on u.id = s.employee_id where s.id = t.case_id)'),
                'case' => F::ref('separation_cases', 'case_id', 'r.id::text', false),
                'department' => F::col('department', null, ['values' => ['manager', 'it', 'admin', 'finance', 'hr', 'assets']]),
                'title' => F::col('title'),
                'recoveryAmount' => F::ranged('recovery_amount', 0, 99999999),
                'note' => F::col('note'),
            ],
            'status' => F::statusCol('status', ['pending', 'cleared', 'waived']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                    $row['status'] = 'pending';
                }

                return $row;
            },
            'rowActions' => [
                'clear' => ['label' => 'Mark cleared', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-employees'],
                    'fields' => [F::field('note', 'Note (condition, serial, reference)', 'textarea'), F::field('recoveryAmount', 'Amount to recover in F&F (₹)', 'number')],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $t = DB::table('separation_tasks')->find($id);
                        $amount = is_numeric($input['recoveryAmount'] ?? null) ? max(0, (float) $input['recoveryAmount']) : null;
                        DB::table('separation_tasks')->where('id', $id)->update(['status' => 'cleared', 'note' => mb_substr((string) ($input['note'] ?? ''), 0, 1000) ?: $t->note,
                            'recovery_amount' => $amount ?? $t->recovery_amount, 'cleared_by' => $e->ctx->user->id, 'cleared_at' => now(), 'updated_at' => now()]);
                        if ($t->asset_assignment_id) { // asset recovery: the assignment is checked in
                            $aa = DB::table('asset_assignments')->find($t->asset_assignment_id);
                            DB::table('asset_assignments')->where('id', $aa->id)->update(['checkin_date' => now()->toDateString(),
                                'checkin_condition' => mb_substr((string) ($input['note'] ?? 'Returned at exit'), 0, 255), 'received_by' => $e->ctx->user->id, 'updated_at' => now()]);
                            DB::table('assets')->where('id', $aa->asset_id)->update(['status' => 'available', 'updated_at' => now()]);
                        }

                        return $t->asset_assignment_id ? 'Asset returned and checked in' : 'Cleared';
                    }],
                'waive' => ['label' => 'Waive', 'icon' => 'x', 'admin' => true, 'permission' => ['edit-employees'],
                    'fields' => [F::field('note', 'Reason', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        if (trim((string) ($input['note'] ?? '')) === '') {
                            throw ValidationException::withMessages(['note' => 'Give a reason.']);
                        }
                        DB::table('separation_tasks')->where('id', $id)->update(['status' => 'waived', 'note' => mb_substr((string) $input['note'], 0, 1000),
                            'cleared_by' => $e->ctx->user->id, 'cleared_at' => now(), 'updated_at' => now()]);

                        return 'Waived';
                    }],
            ],
        ];
    }

    // ================================================================== exit analytics

    public static function exitAnalytics(ApiContext $ctx, int $months): array
    {
        $from = now()->subMonths($months)->startOfMonth()->toDateString();
        $base = DB::table('separation_cases as s')->where('s.company_id', $ctx->companyId)->where('s.status', 'completed')->where('s.last_working_day', '>=', $from);
        if (($allowed = AccessScope::allowedUserIds($ctx)) !== null) {
            $base->whereIn('s.employee_id', $allowed ?: [0]);
        }
        $exits = (clone $base)->count();
        $headcount = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.created_by', $ctx->companyUserIds)->where('u.status', 'active')->count();
        $tenure = (clone $base)->join('employees as e', 'e.user_id', '=', 's.employee_id')->whereNotNull('e.date_of_joining')
            ->selectRaw('avg(s.last_working_day - e.date_of_joining) as d')->value('d');
        $group = fn (string $expr) => (clone $base)->selectRaw("{$expr} as k, count(*) as n")->groupByRaw($expr)->orderByDesc('n')->get()
            ->map(fn ($r) => ['label' => $r->k ?? 'Not given', 'count' => (int) $r->n])->values();

        return [
            'months' => $months, 'exits' => $exits, 'headcount' => $headcount,
            'attritionRate' => $headcount + $exits > 0 ? round(100 * $exits / (($headcount + $exits + $headcount) / 2), 1) : 0,
            'voluntary' => (clone $base)->whereIn('s.separation_type', ['resignation', 'retirement'])->count(),
            'involuntary' => (clone $base)->whereIn('s.separation_type', ['termination', 'absconding'])->count(),
            'regretted' => (clone $base)->where('s.regretted', true)->count(),
            'avgTenureMonths' => $tenure !== null ? round((float) $tenure / 30.4, 1) : null,
            'retained' => DB::table('separation_cases')->where('company_id', $ctx->companyId)->where('status', 'retained')->where('created_at', '>=', $from)->count(),
            'byReason' => $group('s.reason_category'),
            'byDepartment' => $group('(select d.name from employees e join departments d on d.id = e.department_id where e.user_id = s.employee_id)'),
            'byMonth' => $group("to_char(s.last_working_day, 'YYYY-MM')")->sortBy('label')->values(),
            'openExits' => DB::table('separation_cases')->where('company_id', $ctx->companyId)->whereIn('status', ['notice', 'clearance'])->count(),
            'alumni' => DB::table('separation_cases')->where('company_id', $ctx->companyId)->where('status', 'completed')->where('eligible_for_rehire', true)->count(),
        ];
    }
}
