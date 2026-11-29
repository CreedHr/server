<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fixes from QA-DEFECTS.md (Session 7), applied last in ModuleRegistry::build().
 * Engine-level causes (C1–C5) live in ModuleEngine; this class declares, per module:
 *   required / optional keys (C1), unique combinations (C5), min/max on fields (C4),
 *   cross-field rules (date order, overlaps), employee scopes (C6) and the module fixes
 *   referenced by their QA ids in comments.
 */
class QaRules
{
    // ------------------------------------------------------------------ helpers

    /** Field-level min/max (C4). */
    private static function range(array &$defs, string $module, string $field, ?float $min, ?float $max = null): void
    {
        if (isset($defs[$module]['fields'][$field])) {
            $defs[$module]['fields'][$field]['min'] = $min;
            if ($max !== null) {
                $defs[$module]['fields'][$field]['max'] = $max;
            }
        }
    }

    private static function add(array &$defs, string $module, string $key, array $list): void
    {
        $defs[$module][$key] = array_values(array_unique(array_merge($defs[$module][$key] ?? [], $list)));
    }

    private static function rule(array &$defs, string $module, \Closure $rule): void
    {
        $defs[$module]['rules'][] = $rule;
    }

    /** End must not be before start (M6-B2 and friends). */
    private static function dateOrder(string $start, string $end, string $message = 'must not be before the start date'): \Closure
    {
        return function (array $in) use ($start, $end, $message) {
            $a = $in[$start] ?? null;
            $b = $in[$end] ?? null;
            if ($a && $b && strtotime((string) $b) !== false && strtotime((string) $a) !== false && strtotime((string) $b) < strtotime((string) $a)) {
                return [$end => "End date {$message}."];
            }

            return null;
        };
    }

    /** Wrap an existing derive with extra logic that runs after it. */
    private static function after(array &$defs, string $module, \Closure $extra): void
    {
        $previous = $defs[$module]['derive'] ?? null;
        $defs[$module]['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($previous, $extra) {
            if ($previous) {
                $row = $previous($row, $input, $creating, $e, $id);
            }

            return $extra($row, $input, $creating, $e, $id);
        };
    }

    private static function afterSave(array &$defs, string $module, \Closure $extra): void
    {
        $previous = $defs[$module]['afterSave'] ?? null;
        $defs[$module]['afterSave'] = function (int $id, array $input, bool $creating, ModuleEngine $e) use ($previous, $extra) {
            if ($previous) {
                $previous($id, $input, $creating, $e);
            }
            $extra($id, $input, $creating, $e);
        };
    }

    /** Ids of rows in a tenant-scoped table whose label matches (multi-select inputs). */
    private static function idsByLabel(ModuleEngine $e, string $table, string $csv, string $label = 'name'): array
    {
        $names = array_filter(array_map('trim', explode(',', $csv)));
        if (! $names) {
            return [];
        }
        $q = DB::table("{$table} as r");
        $e->applyTenantScope($q, $table, 'r');
        $rows = $q->whereIn(DB::raw("lower(r.{$label})"), array_map('strtolower', $names))->pluck("r.{$label}", 'r.id');
        $missing = array_diff(array_map('strtolower', $names), array_map('strtolower', $rows->all()));
        if ($missing) {
            throw ValidationException::withMessages(['_' => 'Unknown ' . str_replace('_', ' ', $table) . ': ' . implode(', ', $missing)]);
        }

        return $rows->keys()->map(fn ($v) => (int) $v)->all();
    }

    private static function tenantLabels(string $table, string $label = 'name'): \Closure
    {
        return function (ModuleEngine $e) use ($table, $label) {
            $q = DB::table("{$table} as r");
            $e->applyTenantScope($q, $table, 'r');

            return $q->orderBy("r.{$label}")->limit(500)->pluck("r.{$label}")->filter()->unique()->values()->all();
        };
    }

    // ------------------------------------------------------------------ apply

    public static function apply(array $defs): array
    {
        // ---------------- C5 uniqueness (per tenant, case-insensitive, soft-deleted ignored)
        $byName = ['branches', 'departments', 'designations', 'documentTypes', 'awardTypes', 'leaveTypes', 'leavePolicies',
            'attendancePolicies', 'salaryComponents', 'contractTypes', 'contractTemplates', 'jobCategories', 'jobTypes',
            'jobLocations', 'candidateSources', 'interviewTypes', 'onboardingChecklists', 'pipelines', 'colleges', 'vendors',
            'indicatorCategories', 'goalTypes', 'reviewCycles', 'trainingTypes', 'trainingPrograms', 'meetingTypes', 'meetingRooms',
            'assetTypes', 'documentCategories', 'documentTemplates', 'offerTemplates'];
        foreach ($byName as $m) {
            if (isset($defs[$m]['fields']['name'])) {
                $defs[$m]['unique'][] = ['name'];
            }
        }
        $defs['shifts']['unique'][] = ['shift'];
        $defs['holidays']['unique'][] = ['name', 'date'];                   // M5-B2
        $defs['performance']['unique'][] = ['employee', 'cycle'];          // M9-B7
        $defs['employeeTrainings']['unique'][] = ['employee', 'program'];  // M10-B8
        $defs['candidateOnboarding']['unique'][] = ['candidate', 'checklist']; // M8-B8
        $defs['meetingAttendees']['unique'][] = ['meeting', 'name'];
        $defs['leaveBalances']['unique'][] = ['employee', 'type', 'year'];
        $defs['indicators']['unique'][] = ['name', 'category'];

        // ---------------- C1 required / optional
        self::add($defs, 'employees', 'required', ['name', 'email', 'department', 'designation']); // M4-B2
        self::add($defs, 'employees', 'optional', ['employeeCode']);
        self::add($defs, 'leave', 'optional', ['days', 'reason']);
        self::add($defs, 'wfh', 'optional', ['days', 'reason']);
        self::add($defs, 'leaveBalances', 'optional', ['year']);
        self::add($defs, 'employeeContracts', 'optional', ['contractNumber']);
        self::add($defs, 'contractRenewals', 'optional', ['newSalary']);
        self::add($defs, 'interviewRounds', 'optional', ['order']);
        self::add($defs, 'offers', 'optional', ['expires']);
        self::add($defs, 'coupons', 'optional', ['code']);
        self::add($defs, 'customPages', 'optional', ['slug']);
        self::add($defs, 'travel', 'optional', ['endDate']);
        self::add($defs, 'expenses', 'optional', ['trip']);
        self::add($defs, 'documents', 'optional', ['owner']);
        self::add($defs, 'meetings', 'optional', ['endTime']);
        self::add($defs, 'employeeTrainings', 'optional', ['enrolledOn']);    // dates default to today
        self::add($defs, 'assessments', 'optional', ['takenOn']);
        self::add($defs, 'complaints', 'optional', ['opened']);
        self::add($defs, 'performance', 'optional', ['reviewDate']);
        self::add($defs, 'recruitment', 'optional', ['email']);               // placeholder per candidate (M8-B4)
        self::add($defs, 'employeeSalaries', 'required', ['gross']);           // M7-B1
        self::add($defs, 'trainingSessions', 'required', ['date', 'time']);   // M10-B3

        // ---------------- C4 ranges
        self::range($defs, 'performance', 'rating', 1, 5);                 // M9-B4
        self::range($defs, 'employeeGoals', 'progress', 0, 100);
        self::range($defs, 'employeeTrainings', 'progress', 0, 100);       // M10-B4
        self::range($defs, 'meetingRooms', 'capacity', 1);                 // M11-W15
        self::range($defs, 'offers', 'ctc', 0.01);                         // M8-B9
        self::range($defs, 'employeeSalaries', 'gross', 0.01);             // M7-B1
        self::range($defs, 'wfh', 'days', 0.5);
        self::range($defs, 'assessments', 'maxScore', 1);
        self::range($defs, 'leaveBalances', 'year', 2000, 2100);

        // ---------------- Module 3 — users & staff
        // M3-B1: Staff = every staff-tier login (hr, manager, custom roles) — scope changed in ModuleRegistry
        // M3-B3: last login comes from users.last_login_at (stamped by AuthController::login)
        foreach (['users', 'staff'] as $m) {
            $defs[$m]['fields']['lastLogin'] = F::expr("to_char(t.last_login_at, 'YYYY-MM-DD HH24:MI')");
        }

        // ---------------- Module 1 — plans & billing
        // M1-B5 free plan → no expiry, M1-B7 paid upgrade clears trial flags: see App\Api\Billing (used by the
        // companies create/upgrade, plan request approve and PlanOrder::approve()).
        if (isset($defs['subscriptionPlans']['form'])) {
            $defs['subscriptionPlans']['form'][] = F::field('modules', 'Included modules', 'multiselect', [
                'options' => array_values(Billing::MODULE_GROUPS),
                'help' => 'None selected = every module. People & organization is always included.',
            ]);
        }
        self::after($defs, 'subscriptionPlans', function (array $row, array $input) {
            if (array_key_exists('modules', $input)) {
                $labels = array_filter(array_map('trim', explode(',', (string) $input['modules'])));
                $keys = [];
                foreach ($labels as $label) {
                    $key = array_search(strtolower($label), array_map('strtolower', Billing::MODULE_GROUPS), true)
                        ?: (isset(Billing::MODULE_GROUPS[strtolower($label)]) ? strtolower($label) : null);
                    if (! $key) {
                        throw ValidationException::withMessages(['modules' => "Unknown module group: {$label}"]);
                    }
                    $keys[] = $key;
                }
                $row['modules'] = $keys ? json_encode(array_values(array_unique(array_merge(['core'], $keys)))) : null;
            }

            return $row;
        });
        $defs['subscriptionPlans']['fields']['modules'] = F::expr("(select string_agg(case g.k " . implode(' ', array_map(
            fn ($k, $v) => "when '{$k}' then '{$v}'", array_keys(Billing::MODULE_GROUPS), Billing::MODULE_GROUPS
        )) . " end, ', ') from json_array_elements_text(t.modules) g(k))");
        $defs['subscriptionPlans']['writableExpr'] = ['modules'];

        // ---------------- Module 4 — employees
        // M4-B3 employment type default, M4-B4 per-tenant code — handled in ModuleRegistry::$employeeWrite (Session 7)
        // M4-B1 login gate — AuthController

        // ---------------- Module 5 — organization
        // M5-B4 holidays: branch-specific + multi-day
        $defs['holidays']['fields']['endDate'] = F::date('end_date');
        $defs['holidays']['fields']['branch'] = F::expr("coalesce((select string_agg(b.name, ', ' order by b.name) from holiday_branch hb join branches b on b.id = hb.branch_id where hb.holiday_id = t.id), 'All branches')");
        $defs['holidays']['form'] = [
            F::field('name', 'Holiday', 'text', ['required' => true]),
            F::field('date', 'Start date', 'date', ['required' => true]),
            F::field('endDate', 'End date', 'date', ['help' => 'Leave empty for a one-day holiday.']),
            F::field('type', 'Type', 'select', ['required' => true, 'options' => ['Public', 'Optional', 'Company'], 'default' => 'Public']),
            F::field('branch', 'Branches', 'multiselect', ['options' => self::tenantLabels('branches'), 'help' => 'None selected = all branches.']),
            F::field('description', 'Description', 'textarea'),
        ];
        self::rule($defs, 'holidays', self::dateOrder('date', 'endDate'));
        self::afterSave($defs, 'holidays', function (int $id, array $input, bool $creating, ModuleEngine $e) {
            if (array_key_exists('branch', $input)) {
                $value = trim((string) $input['branch']);
                $ids = $value === '' || F::normalize($value) === 'all branches' ? [] : self::idsByLabel($e, 'branches', $value);
                DB::table('holiday_branch')->where('holiday_id', $id)->delete();
                foreach ($ids as $bid) {
                    DB::table('holiday_branch')->insert(['holiday_id' => $id, 'branch_id' => $bid, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
        $defs['holidays']['unstoredOk'] = ['branch'];

        // M5-B5/B6 announcements: department audience + end date
        $defs['announcements']['fields']['endDate'] = F::date('end_date');
        $defs['announcements']['form'] = [
            F::field('title', 'Title', 'text', ['required' => true]),
            F::field('category', 'Category', 'select', ['required' => true, 'options' => ['General', 'Policy', 'Event', 'Payroll'], 'default' => 'General']),
            F::field('audience', 'Audience (departments)', 'multiselect', ['options' => self::tenantLabels('departments'), 'help' => 'None selected = everyone in the company.']),
            F::field('publishedAt', 'Publish from', 'date', ['required' => true]),
            F::field('endDate', 'Archive after', 'date', ['help' => 'Optional. After this date the announcement shows as Archived.']),
            F::field('body', 'Message', 'textarea', ['required' => true]),
        ];
        self::rule($defs, 'announcements', self::dateOrder('publishedAt', 'endDate'));
        self::after($defs, 'announcements', function (array $row, array $input) {
            if (array_key_exists('audience', $input)) {
                $value = F::normalize((string) $input['audience']);
                $row['is_company_wide'] = $value === '' || $value === 'everyone';
            }

            return $row;
        });
        self::afterSave($defs, 'announcements', function (int $id, array $input, bool $creating, ModuleEngine $e) {
            if (array_key_exists('audience', $input)) {
                $value = trim((string) $input['audience']);
                $ids = $value === '' || F::normalize($value) === 'everyone' ? [] : self::idsByLabel($e, 'departments', $value);
                DB::table('announcement_department')->where('announcement_id', $id)->delete();
                foreach ($ids as $did) {
                    DB::table('announcement_department')->insert(['announcement_id' => $id, 'department_id' => $did, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
        $defs['announcements']['unstoredOk'] = ['audience'];

        // ---------------- Module 6 — attendance & leave
        $defs['leave']['fields']['type']['create'] = false;          // M6-B5: no auto-created types
        $defs['leaveBalances']['fields']['type']['create'] = false;
        $defs['leavePolicies']['fields']['leaveType']['create'] = false;
        self::rule($defs, 'leave', self::dateOrder('from', 'to'));   // M6-B2
        self::rule($defs, 'leave', function (array $in, bool $creating, ModuleEngine $e) { // M6-B6 overlap
            $from = $in['from'] ?? null;
            $to = $in['to'] ?? $from;
            if (! $from || ! $creating) {
                return null;
            }
            $employee = $e->ctx->isEmployee() ? $e->ctx->user->id : (empty($in['employee']) ? null : $e->resolveUser((string) $in['employee'], 'employee'));
            if (! $employee) {
                return null;
            }
            $clash = DB::table('leave_applications')->where('employee_id', $employee)->whereIn('status', ['pending', 'approved'])
                ->where('start_date', '<=', date('Y-m-d', strtotime((string) $to)))->where('end_date', '>=', date('Y-m-d', strtotime((string) $from)))
                ->first(['start_date', 'end_date', 'status']);

            return $clash ? ['from' => "Overlaps an existing {$clash->status} leave ({$clash->start_date} → {$clash->end_date})."] : null;
        });
        self::after($defs, 'leave', function (array $row) {
            if (isset($row['start_date'], $row['end_date']) && strtotime($row['end_date']) < strtotime($row['start_date'])) {
                throw ValidationException::withMessages(['to' => 'End date must not be before the start date.']);
            }
            if (isset($row['total_days']) && (float) $row['total_days'] < 0.5) {
                throw ValidationException::withMessages(['days' => 'Leave must be at least half a day.']);
            }

            return $row;
        });

        // ---------------- Module 7 — payroll
        self::rule($defs, 'salaryComponents', function (array $all, bool $c, ModuleEngine $e, array $in) { // M7-B3
            if (isset($in['value']) && ! isset($in['calc'])) {
                $in['calc'] = $all['calc'] ?? null;
            }
            if (! isset($in['value']) || $in['value'] === '') {
                return null;
            }
            if (! is_numeric($in['value']) || (float) $in['value'] <= 0) {
                return ['value' => 'Value must be greater than 0.'];
            }
            if (F::normalize((string) ($in['calc'] ?? '')) === 'percentage' && (float) $in['value'] > 100) {
                return ['value' => 'A percentage cannot exceed 100.'];
            }

            return null;
        });

        // ---------------- Module 8 — recruitment
        // M8-B1/B2/B12 candidates: real name field, numeric experience, field-level stage errors
        $defs['recruitment']['required'] = ['name'];
        $defs['recruitment']['form'] = [
            F::field('name', 'Full name', 'text', ['required' => true]),
            F::field('email', 'Email', 'email'),
            F::field('phone', 'Phone', 'tel'),
            F::field('role', 'Current position', 'text'),
            F::field('experience', 'Experience (years)', 'number'),
            F::field('source', 'Source', 'text', ['options' => self::tenantLabels('candidate_sources')]),
            F::field('status', 'Stage', 'select', ['options' => ['New', 'Screening', 'Interview', 'Offer', 'Hired', 'Rejected'], 'default' => 'New']),
        ];
        $defs['recruitment']['unstoredOk'] = ['name'];
        $defs['recruitment']['fields']['experience'] = F::col('experience_years', 'int', ['max' => 60]);
        self::after($defs, 'recruitment', function (array $row, array $input, bool $creating) {
            if (! empty($input['stage']) && empty($input['status'])) {
                if (F::matchValue((string) $input['stage'], SchemaCache::enum('candidates', 'status') ?? []) === null) {
                    throw ValidationException::withMessages(['stage' => 'Unknown stage. Allowed: New, Screening, Interview, Offer, Hired, Rejected.']);
                }
            }
            if (array_key_exists('status', $row) && $row['status'] === null) {
                unset($row['status']);
            }
            if ($creating && empty($row['email'])) { // M8-B4: unique placeholder instead of '' (unique per company)
                $row['email'] = 'candidate-' . strtolower(Str::random(10)) . '@no-email.invalid';
            }

            return $row;
        });

        // M8-B3/B4/B10 applications link to candidates + pipeline + hired/rejected stamps
        $defs['applications']['fields']['candidate'] = F::ref('candidates', 'candidate_id', "trim(r.first_name || ' ' || r.last_name)", false);
        $defs['applications']['fields']['campusDrive'] = F::ref('campus_drives', 'campus_drive_id', 'r.title', false);
        $defs['applications']['fields']['stage'] = F::expr('(select s.name from pipeline_stages s where s.id = t.current_stage_id)');
        $defs['applications']['required'] = ['candidate', 'posting'];
        self::add($defs, 'applications', 'optional', ['appliedOn']);
        $defs['applications']['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
            if (! empty($row['candidate_id'])) {
                $c = DB::table('candidates')->find($row['candidate_id']);
                $email = $c->email ?: "candidate-{$c->id}@no-email.invalid"; // M8-B4: unique per candidate
                $profile = DB::table('candidate_profiles')->where('company_id', $e->ctx->companyId)->whereRaw('lower(email) = lower(?)', [$email])->value('id');
                if (! $profile) {
                    $profile = DB::table('candidate_profiles')->insertGetId($e->autofill('candidate_profiles', [
                        'first_name' => $c->first_name, 'last_name' => $c->last_name, 'email' => $email, 'phone' => $c->phone,
                    ]));
                }
                $row['candidate_profile_id'] = $profile;
            }
            if ($creating) {
                $row['applied_at'] ??= now()->toDateString();
                $posting = ! empty($row['job_posting_id']) ? DB::table('job_postings')->find($row['job_posting_id']) : null;
                $pipeline = $posting->hiring_pipeline_id ?? null;
                if (! $pipeline) {
                    $q = DB::table('hiring_pipelines as r');
                    $e->applyTenantScope($q, 'hiring_pipelines', 'r');
                    $pipeline = $q->whereNull('r.deleted_at')->orderByDesc('r.is_default')->orderBy('r.id')->value('r.id');
                }
                if ($pipeline) {
                    $row['pipeline_id'] = $pipeline;
                    $row['current_stage_id'] = DB::table('pipeline_stages')->where('pipeline_id', $pipeline)->whereNull('deleted_at')->orderBy('sort_order')->value('id');
                }
                $row['application_code'] ??= 'APP-' . strtoupper(Str::random(8));
            }
            if (($row['status'] ?? null) === 'Hired') {
                $row['hired_at'] = now();
            } elseif (($row['status'] ?? null) === 'Rejected') {
                $row['rejected_at'] = now();
            }

            return $row;
        };
        $defs['interviews']['fields']['candidate']['create'] = false; // M8-B6

        // M8-B7 offers: joining_date + lifecycle actions through OfferService
        $defs['offers']['statusLocked'] = true;
        self::after($defs, 'offers', function (array $row, array $input, bool $creating) {
            if (isset($row['start_date'])) {
                $row['joining_date'] = $row['start_date'];
            }
            if ($creating) {
                $row['status'] = 'Draft';
            }

            return $row;
        });
        $offer = fn (int $id) => \Modules\Recruitment\Models\Offer::findOrFail($id);
        $service = fn () => app(\Modules\Recruitment\Services\OfferService::class);
        $defs['offers']['rowActions'] = [
            'approve' => ['label' => 'Approve offer', 'icon' => 'check', 'admin' => true, 'permission' => 'approve-offers',
                'visible' => fn (array $r) => in_array($r['status'], ['Draft', 'Pending Approval'], true),
                'handle' => function (int $id) {
                    DB::table('offers')->where('id', $id)->update(['status' => 'Approved', 'approved_by' => auth()->id(), 'updated_at' => now()]);

                    return 'Offer approved';
                }],
            'release' => ['label' => 'Release to candidate', 'icon' => 'arrow-up-circle', 'tone' => 'primary', 'admin' => true, 'permission' => 'edit-offers',
                'visible' => fn (array $r) => $r['status'] === 'Approved',
                'handle' => fn (int $id) => tap('Offer released', fn () => $service()->release($offer($id)))],
            'accept' => ['label' => 'Candidate accepted', 'icon' => 'check', 'admin' => true, 'permission' => 'edit-offers',
                'visible' => fn (array $r) => $r['status'] === 'Released',
                'handle' => fn (int $id) => tap('Offer accepted — joining confirmed', fn () => $service()->recordResponse($offer($id), 'accept'))],
            'decline' => ['label' => 'Candidate declined', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => 'edit-offers',
                'visible' => fn (array $r) => $r['status'] === 'Released',
                'fields' => [F::field('reason', 'Reason', 'textarea')],
                'handle' => fn (int $id, array $in) => tap('Offer declined', fn () => $service()->recordResponse($offer($id), 'reject', $in['reason'] ?? null))],
        ];

        // M8-B8 onboarding progress, M8-B9 score ≤ max, M8-B13 checklist "code" is really category
        $defs['candidateOnboarding']['fields']['progress'] = F::col('progress', 'int', ['min' => 0, 'max' => 100]);
        self::after($defs, 'candidateOnboarding', function (array $row) {
            if (($row['status'] ?? null) === 'Completed') {
                $row['progress'] = 100;
            }

            return $row;
        });
        self::rule($defs, 'assessments', function (array $in) {
            if (isset($in['score'], $in['maxScore']) && is_numeric($in['score']) && is_numeric($in['maxScore']) && $in['score'] > $in['maxScore']) {
                return ['score' => 'Score cannot be higher than the maximum score.'];
            }

            return null;
        });
        self::after($defs, 'assessments', function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
            $score = $row['score'] ?? ($id ? DB::table('candidate_assessments')->where('id', $id)->value('score') : null);
            $max = $row['max_score'] ?? ($id ? DB::table('candidate_assessments')->where('id', $id)->value('max_score') : null);
            if ($score !== null && $max !== null && $score > $max) {
                throw ValidationException::withMessages(['score' => 'Score cannot be higher than the maximum score.']);
            }

            return $row;
        });
        $defs['checklistItems']['fields']['category'] = $defs['checklistItems']['fields']['code'];
        unset($defs['checklistItems']['fields']['code']);
        // M8-B11: inputs the server can't store (F::none) now get a 422 from ModuleEngine::validateInput();
        // the client registries no longer offer them.

        // ---------------- Module 9 — performance
        $defs['reviewCycles']['fields']['startDate'] = F::date('start_date');            // M9-B2
        $defs['reviewCycles']['fields']['endDate'] = F::date('end_date');
        $defs['reviewCycles']['fields']['frequency'] = F::enum('frequency', ['Monthly', 'Quarterly', 'Semi-Annual', 'Annual']); // M9-B3
        self::rule($defs, 'reviewCycles', self::dateOrder('startDate', 'endDate'));
        $defs['performance']['fields']['comments'] = F::col('comments');                 // M9-B6
        $defs['performance']['fields']['completionDate'] = F::date('completion_date');
        self::after($defs, 'performance', function (array $row) {
            if (($row['status'] ?? null) === 'completed') {
                $row['completion_date'] ??= now()->toDateString();
            }

            return $row;
        });
        $defs['indicators']['fields']['weight'] = F::col('target_value', 'number');      // M9-B9/B13
        self::rule($defs, 'indicators', function (array $all, bool $c, ModuleEngine $e, array $in) {
            if (isset($in['weight']) && $in['weight'] !== '' && (! is_numeric($in['weight']) || $in['weight'] < 0 || $in['weight'] > 100)) {
                return ['weight' => 'Weight must be a number from 0 to 100.'];
            }

            return null;
        });
        // M9-B11 goals: Goal type is relabelled, Cycle is the real review cycle; start/target/description exposed
        $defs['employeeGoals']['fields'] = [
            'employee' => $defs['employeeGoals']['fields']['employee'],
            'goal' => $defs['employeeGoals']['fields']['goal'],
            'goalType' => F::ref('goal_types', 'goal_type_id'),
            'cycle' => F::ref('review_cycles', 'review_cycle_id', 'r.name', false),
            'startDate' => F::date('start_date'),
            'progress' => F::col('progress', 'int', ['min' => 0, 'max' => 100]),
            'due' => $defs['employeeGoals']['fields']['due'],
            'target' => F::col('target'),
            'description' => F::col('description'),
        ];
        self::add($defs, 'employeeGoals', 'optional', ['startDate']);
        self::rule($defs, 'employeeGoals', self::dateOrder('startDate', 'due', 'must not be before the start date'));

        // ---------------- Module 10 — training
        $defs['trainingPrograms']['fields'] = [                                          // M10-B2 / B7
            'name' => F::col('name'),
            'type' => F::ref('training_types', 'training_type_id'),
            'enrolled' => $defs['trainingPrograms']['fields']['enrolled'],
            'capacity' => F::col('capacity', 'int', ['min' => 1]),
            'duration' => F::col('duration', 'int'),
            'cost' => F::num('cost'),
            'mandatory' => F::bool('is_mandatory'),
            'selfEnrol' => F::bool('is_self_enrollment'),
            'startDate' => $defs['trainingPrograms']['fields']['startDate'],
            'description' => F::col('description'),
            'prerequisites' => F::col('prerequisites'),
        ];
        $defs['trainingSessions']['form'] = [                                            // M10-B3
            F::field('program', 'Program', 'text', ['required' => true, 'options' => self::tenantLabels('training_programs')]),
            F::field('name', 'Session name', 'text', ['required' => true]),
            F::field('date', 'Date', 'date', ['required' => true]),
            F::field('time', 'Start time', 'text', ['required' => true, 'placeholder' => '10:00']),
            F::field('hours', 'Duration (hours)', 'number', ['default' => '2']),
            F::field('venue', 'Venue / location', 'text'),
            F::field('status', 'Status', 'select', ['options' => ['Scheduled', 'In Progress', 'Completed', 'Cancelled'], 'default' => 'Scheduled']),
        ];
        $defs['trainingSessions']['unstoredOk'] = ['date', 'time', 'hours'];
        self::add($defs, 'trainingSessions', 'required', ['name']);
        $defs['trainingSessions']['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id) {
            if (! empty($input['date']) || ! empty($input['time']) || ! empty($input['hours'])) {
                $cur = $id ? DB::table('training_sessions')->find($id) : null;
                $date = $input['date'] ?? ($cur ? substr($cur->start_date, 0, 10) : null);
                $time = $input['time'] ?? ($cur ? substr($cur->start_date, 11, 5) : null);
                $start = $date && $time ? strtotime("{$date} {$time}") : false;
                if ($start === false) {
                    throw ValidationException::withMessages(['time' => 'Enter a valid date and start time (e.g. 10:00).']);
                }
                $hours = is_numeric($input['hours'] ?? null) ? (float) $input['hours']
                    : ($cur ? max(0.5, (strtotime($cur->end_date) - strtotime($cur->start_date)) / 3600) : 2);
                if ($hours <= 0 || $hours > 24) {
                    throw ValidationException::withMessages(['hours' => 'Duration must be between 0 and 24 hours.']);
                }
                $row['start_date'] = date('Y-m-d H:i:s', $start);
                $row['end_date'] = date('Y-m-d H:i:s', $start + (int) round($hours * 3600));
            }

            return $row;
        };
        $defs['trainingSessions']['fields']['hours'] = F::expr('round(extract(epoch from (t.end_date - t.start_date)) / 3600.0, 1)', 'number');
        self::after($defs, 'employeeTrainings', function (array $row) {                // M10-B10
            if (($row['status'] ?? null) === 'completed') {
                $row['completion_date'] ??= now()->toDateString();
                $row['is_passed'] ??= true;
            }

            return $row;
        });
        // M10-B9 training assessments: record results against an enrolment
        $defs['trainingAssessments']['actions'] = ['read', 'create', 'update', 'delete'];
        $defs['trainingAssessments']['fields']['assessment'] = F::expr('(select a.name from training_assessments a where a.id = t.training_assessment_id)');
        $defs['trainingAssessments']['fields']['feedback'] = F::col('feedback');
        self::range($defs, 'trainingAssessments', 'score', 0, 100);
        $defs['trainingAssessments']['form'] = [
            F::field('employee', 'Employee', 'select', ['required' => true, 'options' => fn (ModuleEngine $e) => DB::table('users')->whereIn('id', $e->ctx->companyUserIds ?: [0])->whereNotIn('type', ['company', 'superadmin'])->orderBy('name')->pluck('name')->all()]),
            F::field('program', 'Program', 'select', ['required' => true, 'options' => self::tenantLabels('training_programs')]),
            F::field('assessment', 'Assessment', 'text', ['required' => true, 'placeholder' => 'Final quiz']),
            F::field('score', 'Score (0–100)', 'number', ['required' => true]),
            F::field('takenOn', 'Date', 'date', ['required' => true]),
            F::field('feedback', 'Feedback', 'textarea'),
        ];
        $defs['trainingAssessments']['create'] = function (array $input, ModuleEngine $e): int {
            $employee = $e->resolveUser((string) ($input['employee'] ?? ''), 'employee');
            $program = $e->resolveRef(F::ref('training_programs', 'training_program_id', 'r.name', false), (string) ($input['program'] ?? ''), 'program');
            $enrolment = DB::table('employee_trainings')->where('employee_id', $employee)->where('training_program_id', $program)->value('id');
            if (! $enrolment) {
                throw ValidationException::withMessages(['employee' => 'This employee is not enrolled in that program. Enrol them under Employee Trainings first.']);
            }
            $assessment = DB::table('training_assessments')->where('training_program_id', $program)->whereRaw('lower(name) = lower(?)', [trim((string) $input['assessment'])])->first();
            if (! $assessment) {
                $aid = DB::table('training_assessments')->insertGetId($e->autofill('training_assessments', [
                    'training_program_id' => $program, 'name' => trim((string) $input['assessment']), 'type' => 'quiz', 'passing_score' => 50,
                ]));
                $assessment = DB::table('training_assessments')->find($aid);
            }
            $score = $e->convert('employee_assessment_results', 'score', $input['score'] ?? null, 'score', ['min' => 0, 'max' => 100]);

            return (int) DB::table('employee_assessment_results')->insertGetId([
                'employee_training_id' => $enrolment, 'training_assessment_id' => $assessment->id, 'score' => $score,
                'is_passed' => $score >= (float) ($assessment->passing_score ?? 50), 'feedback' => $input['feedback'] ?? null,
                'assessment_date' => $e->convert('employee_assessment_results', 'assessment_date', $input['takenOn'] ?? null, 'takenOn'),
                'assessed_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $defs['trainingAssessments']['noAutoRequired'] = true;

        // ---------------- Module 11 — meetings
        $defs['meetings']['fields'] += [                                               // M11-W4/W5
            'recurrence' => F::col('recurrence'),
            'recurrenceUntil' => F::date('recurrence_end_date'),
            'agenda' => F::col('agenda'),
            'description' => F::col('description'),
        ];
        self::rule($defs, 'meetings', function (array $in) {                           // M11-W3
            $s = $in['time'] ?? null;
            $f = $in['endTime'] ?? null;
            if ($s && $f && strtotime((string) $f) !== false && strtotime((string) $s) !== false && strtotime((string) $f) <= strtotime((string) $s)) {
                return ['endTime' => 'End time must be after the start time.'];
            }

            return null;
        });
        self::rule($defs, 'meetings', self::dateOrder('date', 'recurrenceUntil', 'must not be before the meeting date'));
        $meetingIds = fn (ModuleEngine $e) => '(select m.id from meetings m where m.organizer_id = ' . (int) $e->ctx->user->id
            . ' union select a.meeting_id from meeting_attendees a where a.user_id = ' . (int) $e->ctx->user->id . ')';
        $defs['meetings']['employeeScope'] = fn ($q, ModuleEngine $e) => $q->whereRaw('t.id in ' . $meetingIds($e)); // M11-W11
        $defs['meetingAttendees']['employeeScope'] = fn ($q, ModuleEngine $e) => $q->whereRaw('t.meeting_id in ' . $meetingIds($e));
        $defs['meetingMinutes']['employeeScope'] = fn ($q, ModuleEngine $e) => $q->whereRaw('t.meeting_id in ' . $meetingIds($e));
        $defs['actionItems']['employeeScope'] = fn ($q, ModuleEngine $e) => $q->where(fn ($w) => $w->where('t.assigned_to', $e->ctx->user->id)->orWhereRaw('t.meeting_id in ' . $meetingIds($e)));
        $defs['meetingRooms']['fields'] += [                                           // M11-W9
            'type' => F::col('type'),
            'bookingUrl' => F::col('booking_url'),
        ];
        $defs['meetingMinutes']['fields']['type'] = F::col('type');                    // M11-W8
        $defs['meetingAttendees']['fields']['attendance'] = F::col('attendance_status'); // M11-W10
        $defs['meetingAttendees']['fields']['rsvpDate'] = F::col('rsvp_date', 'date');
        self::after($defs, 'meetingAttendees', function (array $row) {
            if (array_key_exists('rsvp_status', $row)) {
                $row['rsvp_date'] = now();
            }

            return $row;
        });
        $defs['actionItems']['fields']['progress'] = F::col('progress_percentage', 'int', ['min' => 0, 'max' => 100]); // M11-W12
        $defs['actionItems']['fields']['completedOn'] = F::date('completed_date');
        $defs['actionItems']['fields']['notes'] = F::col('notes');
        self::after($defs, 'actionItems', function (array $row) {
            if (($row['status'] ?? null) === 'Completed') {
                $row['completed_date'] ??= now()->toDateString();
                $row['progress_percentage'] = 100;
            }

            return $row;
        });
        // M11-W13: past-due open items read as Overdue
        $defs['actionItems']['status']['readSql'] = "case when t.status not in ('Completed', 'Overdue') and t.due_date < current_date then 'Overdue' else t.status end";
        $defs['actionItems']['selfService'] = true;                                    // M11-W16
        $defs['actionItems']['self'] = 'assigned_to';

        // ---------------- C6 employee visibility for modules without an employee column
        $defs['assets']['employeeScope'] = fn ($q, ModuleEngine $e) => $q->whereExists(fn ($x) => $x->from('asset_assignments as a')
            ->whereColumn('a.asset_id', 't.id')->whereNull('a.checkin_date')->where('a.employee_id', $e->ctx->user->id));
        foreach (['assetMaintenance', 'assetDepreciation', 'salaryComponents', 'payrollRuns', 'employeeSalaries', 'attendancePolicies', 'leavePolicies', 'webhooks'] as $m) {
            $defs[$m]['employee'] = 'hidden';
        }

        return $defs;
    }
}
