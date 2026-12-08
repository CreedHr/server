<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Performance Management (applied after TravelExpense; skipped until its migration has run).
 *
 *   reviewCycles        quarterly / half-yearly / annual; phases draft → goal setting → review → calibration → closed;
 *                       launch creates an appraisal per eligible employee with manager / skip-level / HOD reviewers
 *   employeeGoals       individual / team / department / company goals, weights (100% per employee per cycle), SMART
 *                       target, cascading, goal library, approval by the manager, check-ins (continuous tracking)
 *   performance         appraisals: self → manager → skip-level → HOD → calibration (bell curve normalisation) →
 *                       published → acknowledged; scores from goal and competency ratings; potential; recommendations;
 *                       increment → draft salary revision (payroll)
 *   feedbackRequests    360° feedback; continuousFeedback; oneOnOnes; pipPlans; developmentPlans (IDP);
 *   successionPlans, goalLibrary, competencies
 */
class Performance
{
    public const DEFAULT_LABELS = '1:Unsatisfactory,2:Needs improvement,3:Meets expectations,4:Exceeds expectations,5:Outstanding';

    public const DEFAULT_DISTRIBUTION = '5:10,4:20,3:40,2:20,1:10';

    private const STAGES = ['goal_setting', 'self', 'manager', 'skip', 'hod', 'calibration', 'published', 'acknowledged'];

    public static function ready(): bool
    {
        return SchemaCache::hasTable('appraisal_ratings') && SchemaCache::hasColumn('review_cycles', 'phase');
    }

    // ================================================================== helpers

    public static function seed(int $companyId): void
    {
        if (DB::table('competencies')->where('company_id', $companyId)->exists()) {
            return;
        }
        $now = now();
        foreach ([
            ['Communication', 'core', 'Shares information clearly and listens actively.'],
            ['Teamwork', 'core', 'Works with others towards shared goals.'],
            ['Problem solving', 'core', 'Analyses issues and finds practical solutions.'],
            ['Customer focus', 'core', 'Understands and serves internal and external customers.'],
            ['Ownership', 'behavioural', 'Takes responsibility for outcomes and follows through.'],
            ['People leadership', 'leadership', 'Develops, motivates and guides the team.'],
        ] as [$name, $kind, $description]) {
            DB::table('competencies')->insert(['name' => $name, 'kind' => $kind, 'description' => $description, 'status' => 'active',
                'company_id' => $companyId, 'created_by' => $companyId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public static function emp(int $userId): ?object
    {
        return DB::table('employees')->where('user_id', $userId)->first();
    }

    /** @return array<int,string> rating => label */
    public static function labels(object $cycle): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', (string) ($cycle->rating_labels ?: self::DEFAULT_LABELS)))) as $pair) {
            [$k, $v] = array_pad(array_map('trim', explode(':', $pair, 2)), 2, '');
            if (is_numeric($k)) {
                $out[(int) $k] = $v;
            }
        }
        ksort($out);

        return $out;
    }

    /** @return array<int,float> rating => target % */
    public static function distribution(object $cycle): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', (string) ($cycle->distribution ?: self::DEFAULT_DISTRIBUTION)))) as $pair) {
            [$k, $v] = array_pad(array_map('trim', explode(':', $pair)), 2, 0);
            $out[(int) $k] = (float) $v;
        }
        krsort($out);

        return $out;
    }

    /** Reviewers for an employee: reporting manager, the manager's manager, the department head. */
    public static function reviewers(int $userId): array
    {
        $emp = self::emp($userId);
        $manager = $emp->reporting_manager_id ?? null;
        $skip = $manager ? DB::table('employees')->where('user_id', $manager)->value('reporting_manager_id') : null;
        $hod = $emp && $emp->department_id ? DB::table('departments')->where('id', $emp->department_id)->value('head_id') : null;

        return [
            'manager' => $manager ? (int) $manager : null,
            'skip' => $skip && (int) $skip !== $userId ? (int) $skip : null,
            'hod' => $hod && (int) $hod !== $userId && (int) $hod !== (int) $manager ? (int) $hod : null,
        ];
    }

    private static function isHr(ApiContext $ctx, array $permission = ['edit-employee-reviews']): bool
    {
        return ! $ctx->support && ($ctx->tier === 'company' || ($ctx->isStaff() && $ctx->can($permission)));
    }

    /** May the caller act as $role on this appraisal now? */
    public static function canAct(string $role, object $a, ApiContext $ctx): bool
    {
        $me = (int) $ctx->user->id;
        if ($ctx->support) {
            return false;
        }

        return match ($role) {
            'self' => (int) $a->employee_id === $me,
            'manager' => (int) $a->employee_id !== $me && ($a->reviewer_id ? (int) $a->reviewer_id === $me || $ctx->tier === 'company' : self::isHr($ctx)),
            'skip' => (int) $a->employee_id !== $me && ((int) $a->skip_id === $me || $ctx->tier === 'company'),
            'hod' => (int) $a->employee_id !== $me && ((int) $a->hod_id === $me || $ctx->tier === 'company'),
            default => false,
        };
    }

    /** Employees see their own records plus those they review / manage. */
    private static function teamScope(string $table, array $columns): \Closure
    {
        return function ($q, ModuleEngine $e) use ($table, $columns) {
            if ($e->ctx->companyId) {
                self::seed((int) $e->ctx->companyId);
            }
            $e->applyTenantScope($q, $table, 't');
            if ($e->ctx->isEmployee()) {
                $me = (int) $e->ctx->user->id;
                $q->where(function ($w) use ($columns, $me) {
                    foreach ($columns as [$col, $mode]) {
                        if ($mode === 'team') {
                            $w->orWhereIn("t.{$col}", fn ($s) => $s->from('employees')->select('user_id')->where('reporting_manager_id', $me));
                        } elseif ($mode === 'null') {
                            $w->orWhereNull("t.{$col}");
                        } else {
                            $w->orWhere("t.{$col}", $me);
                        }
                    }
                });
            }
        };
    }

    private static function reportsTo(int $employeeId, int $managerId): bool
    {
        return (int) DB::table('employees')->where('user_id', $employeeId)->value('reporting_manager_id') === $managerId;
    }

    private static function companyOf(ModuleEngine $e): int
    {
        return (int) $e->ctx->companyId;
    }

    // ================================================================== scoring

    /** Approved goals of the employee in the cycle (what the appraisal rates). */
    public static function goals(object $a): \Illuminate\Support\Collection
    {
        return DB::table('employee_goals')->where('employee_id', $a->employee_id)->where('review_cycle_id', $a->review_cycle_id)
            ->where('approval_status', 'approved')->orderBy('id')->get();
    }

    public static function competencies(int $companyId): \Illuminate\Support\Collection
    {
        self::seed($companyId);

        return DB::table('competencies')->where('company_id', $companyId)->where('status', 'active')->orderBy('kind')->orderBy('name')->get();
    }

    /** Recalculate goal, competency, 360 and overall scores of an appraisal. */
    public static function score(int $appraisalId): void
    {
        $a = DB::table('employee_reviews')->find($appraisalId);
        $cycle = DB::table('review_cycles')->find($a->review_cycle_id);
        $ratings = DB::table('appraisal_ratings')->where('appraisal_id', $appraisalId)->get();
        $pick = function (string $type, int $id) use ($ratings) {
            foreach (['hod', 'skip', 'manager', 'self'] as $role) {
                $r = $ratings->first(fn ($x) => $x->item_type === $type && (int) $x->item_id === $id && $x->rater_role === $role);
                if ($r) {
                    return (float) $r->rating;
                }
            }

            return null;
        };
        $sum = 0.0;
        $weights = 0.0;
        foreach (self::goals($a) as $g) {
            $r = $pick('goal', (int) $g->id);
            if ($r !== null) {
                $w = (float) ($g->weight ?: 1);
                $sum += $w * $r;
                $weights += $w;
            }
        }
        $goalScore = $weights > 0 ? round($sum / $weights, 2) : null;
        $comp = [];
        foreach (self::competencies((int) $a->company_id) as $c) {
            if (($r = $pick('competency', (int) $c->id)) !== null) {
                $comp[] = $r;
            }
        }
        $compScore = $comp ? round(array_sum($comp) / count($comp), 2) : null;
        $fb = DB::table('feedback_requests')->where('appraisal_id', $appraisalId)->where('status', 'submitted')->avg('rating');
        if ($goalScore !== null && $compScore !== null) {
            $overall = round(($goalScore * $cycle->goals_weight + $compScore * $cycle->competency_weight) / max(1, $cycle->goals_weight + $cycle->competency_weight), 2);
        } else {
            $overall = $goalScore ?? $compScore;
        }
        DB::table('employee_reviews')->where('id', $appraisalId)->update(['goal_score' => $goalScore, 'competency_score' => $compScore,
            'feedback_score' => $fb !== null ? round((float) $fb, 2) : null, 'overall_score' => $overall, 'updated_at' => now()]);
    }

    private static function nextStage(object $a, object $cycle, string $after): string
    {
        $order = ['self', 'manager', 'skip', 'hod', 'calibration'];
        $i = array_search($after, $order, true);
        foreach (array_slice($order, $i + 1) as $stage) {
            if ($stage === 'skip' && (! $cycle->skip_level || ! $a->skip_id)) {
                continue;
            }
            if ($stage === 'hod' && (! $cycle->hod_review || ! $a->hod_id)) {
                continue;
            }

            return $stage;
        }

        return 'calibration';
    }

    /**
     * Save a reviewer's ratings (and move the appraisal on unless $draft).
     *
     * @param  array{ratings?:array,comments?:string,overallRating?:mixed,potential?:string,recommendation?:string,incrementPercent?:mixed,draft?:bool}  $input
     */
    public static function submit(int $id, string $role, array $input, ApiContext $ctx): string
    {
        $a = DB::table('employee_reviews')->find($id);
        $cycle = DB::table('review_cycles')->find($a->review_cycle_id);
        if (! in_array($role, ['self', 'manager', 'skip', 'hod'], true)) {
            throw ValidationException::withMessages(['role' => 'Unknown review step.']);
        }
        if ($cycle->phase !== 'review') {
            throw ValidationException::withMessages(['_' => 'Reviews can be written while the cycle is in its review phase.']);
        }
        if ($a->stage !== $role) {
            throw ValidationException::withMessages(['_' => 'This appraisal is at the ' . str_replace('_', ' ', (string) $a->stage) . ' step.']);
        }
        if (! self::canAct($role, $a, $ctx)) {
            throw new HttpException(403, 'You are not the ' . ($role === 'self' ? 'employee' : str_replace('skip', 'skip-level manager', $role)) . ' for this appraisal.');
        }
        $scale = (int) $cycle->rating_scale;
        $draft = ! empty($input['draft']);
        $items = ['goal' => self::goals($a)->pluck('id')->map(fn ($v) => (int) $v)->all(),
            'competency' => self::competencies((int) $a->company_id)->pluck('id')->map(fn ($v) => (int) $v)->all()];
        $given = [];
        foreach ((array) ($input['ratings'] ?? []) as $r) {
            $type = (string) ($r['type'] ?? '');
            $itemId = (int) ($r['id'] ?? 0);
            if (! isset($items[$type]) || ! in_array($itemId, $items[$type], true)) {
                throw ValidationException::withMessages(['ratings' => 'A rating refers to a goal or competency that is not part of this appraisal.']);
            }
            $value = $r['rating'] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_numeric($value) || (float) $value < 1 || (float) $value > $scale || fmod((float) $value * 2, 1) != 0) {
                throw ValidationException::withMessages(['ratings' => "Ratings go from 1 to {$scale} (half points allowed)."]);
            }
            $given[$type . ':' . $itemId] = true;
            DB::table('appraisal_ratings')->updateOrInsert(['appraisal_id' => $id, 'item_type' => $type, 'item_id' => $itemId, 'rater_role' => $role],
                ['rating' => (float) $value, 'comment' => isset($r['comment']) ? mb_substr((string) $r['comment'], 0, 2000) : null, 'rated_by' => $ctx->user->id,
                    'updated_at' => now(), 'created_at' => now()]);
        }
        $update = [];
        $comments = isset($input['comments']) ? mb_substr(trim((string) $input['comments']), 0, 5000) : null;
        $update[match ($role) { 'self' => 'self_comments', 'manager' => 'comments', 'skip' => 'skip_comments', 'hod' => 'hod_comments' }] = $comments;
        if ($role === 'manager') {
            if (isset($input['overallRating']) && $input['overallRating'] !== '') {
                $o = $input['overallRating'];
                if (! is_numeric($o) || (float) $o < 1 || (float) $o > $scale) {
                    throw ValidationException::withMessages(['overallRating' => "Overall rating goes from 1 to {$scale}."]);
                }
                $update['manager_rating'] = (float) $o;
            }
            if (isset($input['potential']) && $input['potential'] !== '') {
                if (! in_array(strtolower((string) $input['potential']), ['low', 'medium', 'high'], true)) {
                    throw ValidationException::withMessages(['potential' => 'Potential is low, medium or high.']);
                }
                $update['potential'] = strtolower((string) $input['potential']);
            }
            if (isset($input['recommendation']) && $input['recommendation'] !== '') {
                if (! in_array(strtolower((string) $input['recommendation']), ['none', 'increment', 'promotion', 'pip'], true)) {
                    throw ValidationException::withMessages(['recommendation' => 'Recommendation is none, increment, promotion or pip.']);
                }
                $update['recommendation'] = strtolower((string) $input['recommendation']);
            }
            if (isset($input['incrementPercent']) && $input['incrementPercent'] !== '') {
                $p = $input['incrementPercent'];
                if (! is_numeric($p) || (float) $p < 0 || (float) $p > 100) {
                    throw ValidationException::withMessages(['incrementPercent' => 'Increment is a percentage between 0 and 100.']);
                }
                $update['increment_percent'] = (float) $p;
            }
        }
        if (! $draft) {
            $existing = DB::table('appraisal_ratings')->where('appraisal_id', $id)->where('rater_role', $role)->get()
                ->map(fn ($r) => $r->item_type . ':' . $r->item_id)->flip();
            $missing = [];
            foreach ($items as $type => $ids) {
                foreach ($ids as $itemId) {
                    if (! isset($existing[$type . ':' . $itemId])) {
                        $missing[] = $type;
                    }
                }
            }
            if ($missing) {
                throw ValidationException::withMessages(['ratings' => 'Rate every goal and competency before submitting (' . count($missing) . ' missing).']);
            }
            if ($role === 'manager' && empty($update['potential']) && ! $a->potential) {
                throw ValidationException::withMessages(['potential' => 'Assess the potential (low, medium or high) for the talent grid.']);
            }
            $update[$role . '_submitted_at'] = now();
            $update['stage'] = self::nextStage($a, $cycle, $role);
            $update['status'] = 'in_progress';
        }
        DB::table('employee_reviews')->where('id', $id)->update($update + ['updated_at' => now()]);
        self::score($id);

        if ($draft) {
            return 'Saved as draft';
        }
        $next = $update['stage'];
        $notify = match ($next) { 'manager' => $a->reviewer_id, 'skip' => $a->skip_id, 'hod' => $a->hod_id, default => null };
        if ($notify) {
            try {
                app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser((int) $notify, 'performance.review_due', [
                    'employee' => DB::table('users')->where('id', $a->employee_id)->value('name'), 'cycle' => $cycle->name, 'url' => url('/performance'),
                ], ['email']);
            } catch (\Throwable $err) {
                report($err);
            }
        }

        return $next === 'calibration' ? 'Review submitted — ready for calibration' : 'Review submitted — next: ' . ['manager' => 'manager', 'skip' => 'skip-level manager', 'hod' => 'head of department'][$next];
    }

    /** Appraisal detail for the caller (ratings of others hidden from the employee until published). */
    public static function detail(int $id, ApiContext $ctx): array
    {
        $a = DB::table('employee_reviews')->find($id);
        $cycle = DB::table('review_cycles')->find($a->review_cycle_id);
        $isEmployee = (int) $a->employee_id === (int) $ctx->user->id;
        $published = in_array($a->stage, ['published', 'acknowledged'], true);
        $hr = self::isHr($ctx);
        $ratings = DB::table('appraisal_ratings')->where('appraisal_id', $id)->get();
        $visible = fn (string $role) => ! $isEmployee || $role === 'self' || $published;
        $ratingsFor = function (string $type, int $itemId) use ($ratings, $visible) {
            $out = [];
            foreach ($ratings as $r) {
                if ($r->item_type === $type && (int) $r->item_id === $itemId && $visible($r->rater_role)) {
                    $out[$r->rater_role] = ['rating' => (float) $r->rating, 'comment' => $r->comment];
                }
            }

            return $out;
        };
        $goals = self::goals($a)->map(fn ($g) => ['id' => (int) $g->id, 'title' => $g->title, 'kra' => $g->kra, 'weight' => (float) $g->weight,
            'metric' => $g->metric, 'target' => $g->target_value !== null ? (float) $g->target_value : $g->target, 'actual' => $g->actual_value !== null ? (float) $g->actual_value : null,
            'unit' => $g->unit, 'progress' => (int) $g->progress, 'ratings' => $ratingsFor('goal', (int) $g->id)])->values();
        $competencies = self::competencies((int) $a->company_id)->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'kind' => $c->kind,
            'description' => $c->description, 'ratings' => $ratingsFor('competency', (int) $c->id)])->values();
        $fb = DB::table('feedback_requests as f')->leftJoin('users as u', 'u.id', '=', 'f.reviewer_id')->where('f.appraisal_id', $id)->get(['f.*', 'u.name']);
        $feedback = [
            'requested' => $fb->count(), 'submitted' => $fb->where('status', 'submitted')->count(),
            'average' => $fb->where('status', 'submitted')->avg('rating') !== null ? round((float) $fb->where('status', 'submitted')->avg('rating'), 2) : null,
            'comments' => ($isEmployee && ! $published) ? [] : $fb->where('status', 'submitted')->map(fn ($f) => [
                'from' => $isEmployee ? ucfirst($f->relationship) : $f->name . ' (' . $f->relationship . ')',
                'strengths' => $f->strengths, 'improvements' => $f->improvements, 'rating' => $isEmployee ? null : (float) $f->rating])->values(),
        ];
        $can = [];
        foreach (['self', 'manager', 'skip', 'hod'] as $role) {
            if ($cycle->phase === 'review' && $a->stage === $role && self::canAct($role, $a, $ctx)) {
                $can[] = $role;
            }
        }
        $names = fn (?int $uid) => $uid ? DB::table('users')->where('id', $uid)->value('name') : null;
        $showScores = ! $isEmployee || $published;

        return [
            'id' => $id, 'employee' => $names((int) $a->employee_id), 'stage' => $a->stage,
            'cycle' => ['id' => (int) $cycle->id, 'name' => $cycle->name, 'phase' => $cycle->phase, 'scale' => (int) $cycle->rating_scale,
                'labels' => self::labels($cycle), 'goalsWeight' => (int) $cycle->goals_weight, 'competencyWeight' => (int) $cycle->competency_weight],
            'reviewers' => ['manager' => $names($a->reviewer_id), 'skip' => $names($a->skip_id), 'hod' => $names($a->hod_id)],
            'canSubmit' => $can,
            'goals' => $goals, 'competencies' => $competencies, 'feedback' => $feedback,
            'comments' => ['self' => $a->self_comments, 'manager' => $visible('manager') ? $a->comments : null,
                'skip' => $visible('skip') ? $a->skip_comments : null, 'hod' => $visible('hod') ? $a->hod_comments : null],
            'scores' => $showScores ? array_map(fn ($v) => $v === null ? null : (float) $v, ['goal' => $a->goal_score, 'competency' => $a->competency_score,
                'feedback' => $a->feedback_score, 'overall' => $a->overall_score, 'manager' => $a->manager_rating, 'final' => $a->final_rating]) : null,
            'potential' => $isEmployee ? null : $a->potential,
            'recommendation' => $isEmployee ? null : ['type' => $a->recommendation, 'increment' => $a->increment_percent !== null ? (float) $a->increment_percent : null],
            'calibrationNote' => ($isEmployee && ! $published) ? null : $a->calibration_note,
            'employeeComment' => $a->employee_comment, 'acknowledgedAt' => $a->acknowledged_at, 'hr' => $hr,
        ];
    }

    // ================================================================== cycle phases

    private static function launch(int $id, ModuleEngine $e): string
    {
        $cycle = DB::table('review_cycles')->find($id);
        $companyId = self::companyOf($e);
        $cutoff = $cycle->eligible_joined_before ?: ($cycle->start_date ?: now()->toDateString());
        $q = DB::table('employees as emp')->join('users as u', 'u.id', '=', 'emp.user_id')->whereIn('emp.created_by', $e->ctx->companyUserIds)
            ->whereNotIn('u.type', ['company', 'superadmin'])->where('u.status', 'active')
            ->where(fn ($w) => $w->whereNull('emp.date_of_joining')->orWhere('emp.date_of_joining', '<=', $cutoff));
        if ($cycle->department_id) {
            $q->where('emp.department_id', $cycle->department_id);
        }
        $made = 0;
        $noManager = 0;
        foreach ($q->pluck('emp.user_id') as $uid) {
            $uid = (int) $uid;
            if (DB::table('employee_reviews')->where('employee_id', $uid)->where('review_cycle_id', $id)->exists()) {
                continue;
            }
            $r = self::reviewers($uid);
            $noManager += $r['manager'] ? 0 : 1;
            DB::table('employee_reviews')->insert(['employee_id' => $uid, 'reviewer_id' => $r['manager'], 'skip_id' => $cycle->skip_level ? $r['skip'] : null,
                'hod_id' => $cycle->hod_review ? $r['hod'] : null, 'review_cycle_id' => $id, 'review_date' => $cycle->manager_review_until ?: ($cycle->end_date ?: now()->toDateString()),
                'status' => 'scheduled', 'stage' => 'goal_setting', 'company_id' => $companyId, 'created_by' => $e->ctx->user->id,
                'created_at' => now(), 'updated_at' => now()]);
            $made++;
        }
        DB::table('review_cycles')->where('id', $id)->update(['phase' => 'goal_setting', 'status' => 'active', 'updated_at' => now()]);

        return "Cycle launched: {$made} appraisal(s) created" . ($noManager ? " — {$noManager} without a reporting manager (HR reviews them)" : '') . '. Goal setting is open.';
    }

    private static function startReview(int $id, ModuleEngine $e): string
    {
        $cycle = DB::table('review_cycles')->find($id);
        $issues = DB::table('employee_reviews as a')->where('a.review_cycle_id', $id)
            ->selectRaw("a.employee_id, (select coalesce(sum(g.weight), 0) from employee_goals g where g.employee_id = a.employee_id and g.review_cycle_id = a.review_cycle_id and g.approval_status = 'approved') as w")
            ->get()->filter(fn ($r) => abs((float) $r->w - 100) > 0.01)->count();
        DB::table('employee_reviews')->where('review_cycle_id', $id)->where('stage', 'goal_setting')
            ->update(['stage' => $cycle->self_review ? 'self' : 'manager', 'status' => 'in_progress', 'updated_at' => now()]);
        DB::table('review_cycles')->where('id', $id)->update(['phase' => 'review', 'updated_at' => now()]);

        return 'Review phase started' . ($issues ? " — {$issues} employee(s) do not have approved goals adding up to 100%" : '');
    }

    private static function startCalibration(int $id): string
    {
        $pending = DB::table('employee_reviews')->where('review_cycle_id', $id)->whereIn('stage', ['self', 'manager', 'skip', 'hod'])->count();
        DB::table('review_cycles')->where('id', $id)->update(['phase' => 'calibration', 'updated_at' => now()]);

        return 'Calibration started' . ($pending ? " — {$pending} review(s) are still open and can be finished during calibration" : '');
    }

    /** Fit final ratings to the bell curve by ranking overall scores. */
    public static function normalize(int $id, ModuleEngine $e): string
    {
        $cycle = DB::table('review_cycles')->find($id);
        $rows = DB::table('employee_reviews')->where('review_cycle_id', $id)->where('stage', 'calibration')
            ->orderByRaw('coalesce(manager_rating, overall_score) desc nulls last')->orderByDesc('overall_score')->get();
        $n = $rows->count();
        if ($n === 0) {
            throw ValidationException::withMessages(['_' => 'No reviews are ready for calibration yet.']);
        }
        $slots = [];
        $assigned = 0;
        $dist = self::distribution($cycle);
        foreach ($dist as $rating => $pct) {
            $count = (int) round($n * $pct / 100);
            $slots[$rating] = $count;
            $assigned += $count;
        }
        // rounding differences go to the middle rating
        $middle = (int) ceil(max(array_keys($dist)) / 2);
        $slots[$middle] = max(0, ($slots[$middle] ?? 0) + $n - $assigned);
        $i = 0;
        foreach ($slots as $rating => $count) {
            for ($k = 0; $k < $count && $i < $n; $k++, $i++) {
                $r = $rows[$i];
                $before = $r->manager_rating ?? ($r->overall_score !== null ? round((float) $r->overall_score, 1) : null);
                DB::table('employee_reviews')->where('id', $r->id)->update(['final_rating' => $rating,
                    'calibration_note' => 'Normalised to the bell curve' . ($before !== null ? " (manager / score: {$before})" : ''), 'updated_at' => now()]);
            }
        }

        return "Final ratings fitted to the distribution for {$n} employee(s). Adjust individual ratings with Calibrate before closing.";
    }

    private static function close(int $id, ModuleEngine $e): string
    {
        $rows = DB::table('employee_reviews')->where('review_cycle_id', $id)->where('stage', 'calibration')->get();
        foreach ($rows as $r) {
            $final = $r->final_rating ?? $r->manager_rating ?? ($r->overall_score !== null ? round((float) $r->overall_score * 2) / 2 : null);
            DB::table('employee_reviews')->where('id', $r->id)->update(['final_rating' => $final, 'overall_rating' => $final, 'stage' => 'published',
                'status' => 'completed', 'published_at' => now(), 'completion_date' => now()->toDateString(), 'updated_at' => now()]);
            try {
                app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser((int) $r->employee_id, 'performance.published', ['url' => url('/performance')], ['email']);
            } catch (\Throwable $err) {
                report($err);
            }
        }
        $open = DB::table('employee_reviews')->where('review_cycle_id', $id)->whereIn('stage', ['goal_setting', 'self', 'manager', 'skip', 'hod'])->count();
        DB::table('review_cycles')->where('id', $id)->update(['phase' => 'closed', 'status' => 'inactive', 'updated_at' => now()]);

        return count($rows) . ' appraisal(s) published to employees' . ($open ? " — {$open} unfinished review(s) were not published" : '');
    }

    // ================================================================== apply

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $defs['reviewCycles'] = self::cyclesDef($defs['reviewCycles']);
        $defs['employeeGoals'] = self::goalsDef($defs['employeeGoals']);
        $defs['performance'] = self::appraisalsDef($defs['performance']);
        $defs['goalLibrary'] = self::libraryDef();
        $defs['competencies'] = self::competenciesDef();
        $defs['feedbackRequests'] = self::feedbackDef();
        $defs['continuousFeedback'] = self::continuousDef();
        $defs['oneOnOnes'] = self::oneOnOnesDef();
        $defs['pipPlans'] = self::pipDef();
        $defs['developmentPlans'] = self::idpDef();
        $defs['successionPlans'] = self::successionDef();

        return $defs;
    }

    private static function cyclesDef(array $def): array
    {
        $def['fields'] += [
            'cycleType' => F::col('cycle_type', null, ['values' => ['quarterly', 'half_yearly', 'annual']]),
            'phase' => F::expr("initcap(replace(t.phase, '_', ' '))"),
            'goalSettingUntil' => F::date('goal_setting_until'),
            'selfReviewUntil' => F::date('self_review_until'),
            'managerReviewUntil' => F::date('manager_review_until'),
            'calibrationUntil' => F::date('calibration_until'),
            'goalsWeight' => F::col('goals_weight', 'int'),
            'competencyWeight' => F::col('competency_weight', 'int'),
            'ratingScale' => F::col('rating_scale', 'int'),
            'ratingLabels' => F::col('rating_labels'),
            'selfReview' => F::bool('self_review'),
            'skipLevel' => F::bool('skip_level'),
            'hodReview' => F::bool('hod_review'),
            'peerFeedback' => F::col('peer_feedback', 'int'),
            'distribution' => F::col('distribution'),
            'department' => F::ref('departments', 'department_id', 'r.name', false),
            'eligibleJoinedBefore' => F::date('eligible_joined_before'),
            'completed' => F::expr("(select count(*) from employee_reviews r where r.review_cycle_id = t.id and r.stage in ('published', 'acknowledged'))", 'int'),
        ];
        $def['scope'] = function ($q, ModuleEngine $e) {
            $e->applyTenantScope($q, 'review_cycles', 't');
        };
        $base = $def['derive'] ?? null;
        $def['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($base) {
            $row = $base ? $base($row, $input, $creating, $e, $id) : $row;
            $cur = $id ? DB::table('review_cycles')->find($id) : null;
            if ($cur && ! in_array($cur->phase, ['draft', 'goal_setting'], true)) {
                $locked = array_intersect(array_keys($row), ['goals_weight', 'competency_weight', 'rating_scale', 'self_review', 'skip_level', 'hod_review', 'department_id', 'eligible_joined_before']);
                if ($locked) {
                    throw ValidationException::withMessages(['_' => 'Weights, scale, reviewers and eligibility are fixed once reviews start. Deadlines and the distribution can still change.']);
                }
            }
            $gw = (int) ($row['goals_weight'] ?? $cur->goals_weight ?? 70);
            $cw = (int) ($row['competency_weight'] ?? $cur->competency_weight ?? 30);
            if ($gw < 0 || $cw < 0 || $gw + $cw !== 100) {
                throw ValidationException::withMessages(['goalsWeight' => 'Goal and competency weights must add up to 100%.']);
            }
            $scale = (int) ($row['rating_scale'] ?? $cur->rating_scale ?? 5);
            if ($scale < 3 || $scale > 10) {
                throw ValidationException::withMessages(['ratingScale' => 'Use a rating scale from 3 to 10.']);
            }
            if (array_key_exists('distribution', $row) && trim((string) $row['distribution']) !== '') {
                $total = 0.0;
                foreach (array_filter(array_map('trim', explode(',', (string) $row['distribution']))) as $pair) {
                    [$k, $v] = array_pad(array_map('trim', explode(':', $pair)), 2, null);
                    if (! is_numeric($k) || ! is_numeric($v) || (int) $k < 1 || (int) $k > $scale || (float) $v < 0) {
                        throw ValidationException::withMessages(['distribution' => "Write the distribution as rating:percent pairs, e.g. 5:10,4:20,3:40,2:20,1:10 (ratings 1–{$scale})."]);
                    }
                    $total += (float) $v;
                }
                if (abs($total - 100) > 0.01) {
                    throw ValidationException::withMessages(['distribution' => 'The distribution must add up to 100%.']);
                }
            }
            if (array_key_exists('rating_labels', $row) && trim((string) $row['rating_labels']) !== '') {
                foreach (array_filter(array_map('trim', explode(',', (string) $row['rating_labels']))) as $pair) {
                    if (! preg_match('/^\d+\s*:\s*\S/', $pair)) {
                        throw ValidationException::withMessages(['ratingLabels' => 'Write labels as rating:label pairs, e.g. 1:Unsatisfactory,…,5:Outstanding.']);
                    }
                }
            }
            if (isset($row['peer_feedback']) && ((int) $row['peer_feedback'] < 0 || (int) $row['peer_feedback'] > 20)) {
                throw ValidationException::withMessages(['peerFeedback' => '360° reviewers: 0 to 20 per employee.']);
            }
            $type = $row['cycle_type'] ?? $cur->cycle_type ?? 'annual';
            if ($creating || array_key_exists('cycle_type', $row)) {
                $row['frequency'] = ['quarterly' => 'Quarterly', 'half_yearly' => 'Semi-Annual', 'annual' => 'Annual'][$type] ?? 'Annual';
            }
            $start = $row['start_date'] ?? $cur->start_date ?? null;
            $end = $row['end_date'] ?? $cur->end_date ?? null;
            $prev = $start;
            foreach (['goal_setting_until' => 'goalSettingUntil', 'self_review_until' => 'selfReviewUntil', 'manager_review_until' => 'managerReviewUntil', 'calibration_until' => 'calibrationUntil'] as $col => $key) {
                $d = $row[$col] ?? $cur->{$col} ?? null;
                if ($d && $prev && $d < $prev) {
                    throw ValidationException::withMessages([$key => 'Phase deadlines must follow each other in order.']);
                }
                $prev = $d ?: $prev;
            }
            if ($creating) {
                $row['phase'] = 'draft';
                $row['company_id'] = $e->ctx->companyId;
                $row['rating_labels'] ??= self::DEFAULT_LABELS;
                $row['distribution'] ??= self::DEFAULT_DISTRIBUTION;
            }

            return $row;
        };
        $perm = ['edit-review-cycles'];
        $phase = fn (string ...$p) => fn (array $r) => in_array($r['phase'], $p, true);
        $def['rowActions'] = [
            'launch' => ['label' => 'Launch cycle', 'icon' => 'arrow-up-circle', 'tone' => 'primary', 'admin' => true, 'permission' => $perm,
                'confirm' => 'Create an appraisal for every eligible employee and open goal setting?', 'visible' => $phase('Draft'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::launch($id, $e)],
            'startReview' => ['label' => 'Start reviews', 'icon' => 'arrow-up-circle', 'tone' => 'primary', 'admin' => true, 'permission' => $perm,
                'confirm' => 'Close goal setting and open self / manager reviews?', 'visible' => $phase('Goal Setting'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::startReview($id, $e)],
            'startCalibration' => ['label' => 'Start calibration', 'icon' => 'arrow-up-circle', 'admin' => true, 'permission' => $perm, 'visible' => $phase('Review'),
                'handle' => fn (int $id) => self::startCalibration($id)],
            'normalize' => ['label' => 'Fit to bell curve', 'icon' => 'bar-chart', 'admin' => true, 'permission' => $perm, 'visible' => $phase('Calibration'),
                'confirm' => 'Set final ratings by ranking scores against the target distribution?',
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::normalize($id, $e)],
            'close' => ['label' => 'Close & publish', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => $perm, 'visible' => $phase('Calibration'),
                'confirm' => 'Publish final ratings to employees and close the cycle?',
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::close($id, $e)],
        ];
        $def['protect'] = ['employee_reviews' => 'review_cycle_id', 'employee_goals' => 'review_cycle_id'];

        return $def;
    }

    // ================================================================== goals

    private static function defaultGoalType(ModuleEngine $e): int
    {
        $q = DB::table('goal_types as g');
        $e->applyTenantScope($q, 'goal_types', 'g');
        $id = $q->orderBy('g.id')->value('g.id');

        return (int) ($id ?: DB::table('goal_types')->insertGetId(['name' => 'Performance goal', 'created_by' => $e->ctx->companyId ?: $e->ctx->user->id,
            'created_at' => now(), 'updated_at' => now()] + (SchemaCache::hasColumn('goal_types', 'company_id') ? ['company_id' => $e->ctx->companyId] : [])));
    }

    private static function goalsDef(array $def): array
    {
        $def['self'] = null;
        $def['selfService'] = true;
        $def['formConfig'] = ['labels' => ['goal' => 'Goal', 'metric' => 'Metric', 'weight' => 'Weight', 'due' => 'Due date', 'description' => 'Description'],
            'locked' => ['goal']];
        $def['scope'] = self::teamScope('employee_goals', [['employee_id', 'own'], ['employee_id', 'team'], ['employee_id', 'null']]);
        $def['fields'] += [
            'reviewCycle' => F::ref('review_cycles', 'review_cycle_id', 'r.name', false),
            'kind' => F::col('kind', null, ['values' => ['individual', 'team', 'department', 'company']]),
            'kra' => F::col('kra'),
            'weight' => F::num('weight'),
            'metric' => F::col('metric'),
            'targetValue' => F::num('target_value'),
            'actualValue' => F::num('actual_value'),
            'unit' => F::col('unit'),
            'parentGoal' => F::ref('employee_goals', 'parent_goal_id', 'r.title', false),
            'department' => F::ref('departments', 'department_id', 'r.name', false),
            'fromLibrary' => F::ref('goal_library', 'library_id', 'r.title', false),
            'approvalStatus' => F::expr("initcap(t.approval_status)"),
            'reviewNote' => F::expr('t.review_note'),
            'checkins' => F::expr('(select count(*) from goal_checkins c where c.goal_id = t.id)', 'int'),
        ];
        $def['unique'] = [];
        $base = $def['derive'];
        $def['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($base) {
            $row = $base($row, $input, $creating, $e, $id);
            $cur = $id ? DB::table('employee_goals')->find($id) : null;
            $me = (int) $e->ctx->user->id;
            if ($e->ctx->isEmployee()) {
                if ($cur && (int) $cur->employee_id !== $me) {
                    throw new HttpException(403, 'Managers approve and check in on team goals; only the owner edits them.');
                }
                $row['employee_id'] = $me;
                $row['kind'] = 'individual';
            }
            if ($cur && $cur->approval_status === 'approved' && $e->ctx->isEmployee()
                && array_intersect(array_keys($row), ['title', 'weight', 'target_value', 'metric', 'end_date', 'review_cycle_id'])) {
                throw ValidationException::withMessages(['_' => 'The goal is approved. Ask your manager to change it, or record progress with a check-in.']);
            }
            if (! empty($row['library_id'])) {
                $lib = DB::table('goal_library')->find($row['library_id']);
                $row['title'] ??= $lib->title;
                $row['kra'] ??= $lib->kra;
                $row['metric'] ??= $lib->metric;
                $row['target_value'] ??= $lib->target_value;
                $row['unit'] ??= $lib->unit;
                $row['weight'] ??= $lib->weight;
                $row['description'] ??= $lib->description;
            }
            $kind = $row['kind'] ?? $cur->kind ?? 'individual';
            $emp = $row['employee_id'] ?? $cur->employee_id ?? null;
            if (in_array($kind, ['individual', 'team'], true) && ! $emp) {
                throw ValidationException::withMessages(['employee' => 'Pick the employee who owns the goal.']);
            }
            if ($kind === 'department' && ! ($row['department_id'] ?? $cur->department_id ?? null)) {
                throw ValidationException::withMessages(['department' => 'Pick the department of this goal.']);
            }
            if (in_array($kind, ['department', 'company'], true)) {
                if ($e->ctx->isEmployee()) {
                    throw new HttpException(403, 'Department and company goals are set by HR.');
                }
                $row['employee_id'] = null;
            }
            if (empty($row['title'] ?? $cur->title ?? null)) {
                throw ValidationException::withMessages(['goal' => 'Describe the goal.']);
            }
            $weight = $row['weight'] ?? $cur->weight ?? null;
            if ($weight !== null && ((float) $weight <= 0 || (float) $weight > 100)) {
                throw ValidationException::withMessages(['weight' => 'Weight is a percentage between 1 and 100.']);
            }
            // SMART: measurable and time-bound
            $metric = $row['metric'] ?? $cur->metric ?? null;
            $target = $row['target_value'] ?? $cur->target_value ?? ($row['target'] ?? $cur->target ?? null);
            if ($creating && in_array($kind, ['individual', 'team'], true) && ! $metric && ($target === null || $target === '')) {
                throw ValidationException::withMessages(['metric' => 'Make the goal measurable: give a metric or a target.']);
            }
            $cycleId = $row['review_cycle_id'] ?? $cur->review_cycle_id ?? null;
            if ($cycleId) {
                $cycle = DB::table('review_cycles')->find($cycleId);
                if (in_array($cycle->phase, ['calibration', 'closed'], true)) {
                    throw ValidationException::withMessages(['reviewCycle' => 'Goals of this cycle are closed.']);
                }
                $due = $row['end_date'] ?? $cur->end_date ?? null;
                if ($due && $cycle->end_date && $due > $cycle->end_date) {
                    throw ValidationException::withMessages(['due' => 'The due date must be within the cycle (by ' . date('d M Y', strtotime($cycle->end_date)) . ').']);
                }
            }
            $parent = $row['parent_goal_id'] ?? null;
            if ($parent) {
                $p = DB::table('employee_goals')->find($parent);
                if ($id && (int) $parent === $id) {
                    throw ValidationException::withMessages(['parentGoal' => 'A goal cannot cascade from itself.']);
                }
                if ($cycleId && $p->review_cycle_id && (int) $p->review_cycle_id !== (int) $cycleId) {
                    throw ValidationException::withMessages(['parentGoal' => 'The parent goal belongs to another cycle.']);
                }
            }
            $row['goal_type_id'] ??= $cur->goal_type_id ?? self::defaultGoalType($e);
            if ($creating) {
                $row['company_id'] = $e->ctx->companyId;
                $row['approval_status'] = ($emp && (int) $emp === $me) ? 'draft' : 'approved';
                if ($row['approval_status'] === 'approved') {
                    $row['approved_by'] = $me;
                    $row['approved_at'] = now();
                }
            } elseif ($cur && $cur->approval_status === 'rejected' && (int) $cur->employee_id === $me) {
                $row['approval_status'] = 'draft';
            }

            return $row;
        };
        $owner = fn (int $id) => DB::table('employee_goals')->find($id);
        $def['rowActions'] = [
            'submitGoals' => ['label' => 'Submit my goals', 'icon' => 'send', 'tone' => 'primary', 'ability' => 'read',
                'visible' => fn (array $r) => in_array($r['approvalStatus'], ['Draft', 'Rejected'], true),
                'handle' => function (int $id, array $input, ModuleEngine $e) use ($owner) {
                    $g = $owner($id);
                    if ((int) $g->employee_id !== (int) $e->ctx->user->id) {
                        throw new HttpException(403, 'Only the goal owner submits goals.');
                    }
                    $q = DB::table('employee_goals')->where('employee_id', $g->employee_id)->where('approval_status', '!=', 'rejected')
                        ->when($g->review_cycle_id, fn ($x) => $x->where('review_cycle_id', $g->review_cycle_id), fn ($x) => $x->whereNull('review_cycle_id'));
                    $total = (float) (clone $q)->sum('weight');
                    if ($g->review_cycle_id && abs($total - 100) > 0.01) {
                        throw ValidationException::withMessages(['weight' => 'Your goal weights for this cycle add up to ' . rtrim(rtrim(number_format($total, 2), '0'), '.') . '%. They must total 100%.']);
                    }
                    $n = (clone $q)->whereIn('approval_status', ['draft'])->update(['approval_status' => 'submitted', 'review_note' => null, 'updated_at' => now()]);

                    return "{$n} goal(s) sent to your manager for approval";
                }],
            'approve' => ['label' => 'Approve goal', 'icon' => 'check', 'tone' => 'primary', 'ability' => 'read',
                'fields' => [F::field('note', 'Comments', 'textarea')], 'visible' => fn (array $r) => $r['approvalStatus'] === 'Submitted',
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::decideGoal($id, $input, $e, true)],
            'reject' => ['label' => 'Send back', 'icon' => 'x', 'tone' => 'danger', 'ability' => 'read',
                'fields' => [F::field('note', 'What should change?', 'textarea', ['required' => true])], 'visible' => fn (array $r) => $r['approvalStatus'] === 'Submitted',
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::decideGoal($id, $input, $e, false)],
            'checkIn' => ['label' => 'Check in', 'icon' => 'trending-up', 'ability' => 'read',
                'fields' => [F::field('progress', 'Progress %', 'number', ['required' => true]), F::field('actualValue', 'Actual value', 'number'), F::field('note', 'Update', 'textarea')],
                'visible' => fn (array $r) => $r['approvalStatus'] === 'Approved' && $r['status'] !== 'Completed',
                'handle' => function (int $id, array $input, ModuleEngine $e) use ($owner) {
                    $g = $owner($id);
                    $me = (int) $e->ctx->user->id;
                    if ((int) $g->employee_id !== $me && ! ($g->employee_id && self::reportsTo((int) $g->employee_id, $me)) && ! self::isHr($e->ctx, ['edit-employee-goals'])) {
                        throw new HttpException(403, 'Only the owner, their manager or HR can check in.');
                    }
                    $p = $input['progress'];
                    if (! is_numeric($p) || (int) $p < 0 || (int) $p > 100) {
                        throw ValidationException::withMessages(['progress' => 'Progress goes from 0 to 100.']);
                    }
                    $actual = isset($input['actualValue']) && $input['actualValue'] !== '' ? (float) $input['actualValue'] : $g->actual_value;
                    DB::table('goal_checkins')->insert(['goal_id' => $id, 'progress' => (int) $p, 'actual_value' => $actual, 'note' => $input['note'] ?? null,
                        'user_id' => $me, 'created_at' => now()]);
                    DB::table('employee_goals')->where('id', $id)->update(['progress' => (int) $p, 'actual_value' => $actual,
                        'status' => (int) $p >= 100 ? 'completed' : ((int) $p > 0 ? 'in_progress' : 'not_started'), 'updated_at' => now()]);

                    return "Progress updated to {$p}%";
                }],
        ];

        return $def;
    }

    private static function decideGoal(int $id, array $input, ModuleEngine $e, bool $approve): string
    {
        $g = DB::table('employee_goals')->find($id);
        $me = (int) $e->ctx->user->id;
        if ((int) $g->employee_id === $me) {
            throw new HttpException(403, 'You cannot approve your own goals.');
        }
        $manager = DB::table('employees')->where('user_id', $g->employee_id)->value('reporting_manager_id');
        $allowed = $manager ? (int) $manager === $me || $e->ctx->tier === 'company' : self::isHr($e->ctx, ['edit-employee-goals']);
        if (! $allowed) {
            throw new HttpException(403, "Goals are approved by the employee's reporting manager.");
        }
        DB::table('employee_goals')->where('id', $id)->update(['approval_status' => $approve ? 'approved' : 'rejected', 'review_note' => $input['note'] ?? null,
            'approved_by' => $me, 'approved_at' => now(), 'updated_at' => now()]);

        return $approve ? 'Goal approved' : 'Goal sent back to the employee';
    }

    // ================================================================== appraisals

    private static function appraisalsDef(array $def): array
    {
        $def['self'] = null;
        $def['scope'] = self::teamScope('employee_reviews', [['employee_id', 'own'], ['reviewer_id', 'own'], ['skip_id', 'own'], ['hod_id', 'own']]);
        $published = "t.stage in ('published', 'acknowledged')";
        $def['fields'] = [
            'employee' => F::user('employee_id'),
            'cycle' => F::ref('review_cycles', 'review_cycle_id', 'r.name', false),
            'stage' => F::expr("initcap(replace(coalesce(t.stage, t.status), '_', ' '))"),
            'reviewer' => F::user('reviewer_id'),
            'skipLevel' => F::expr('(select u.name from users u where u.id = t.skip_id)'),
            'hod' => F::expr('(select u.name from users u where u.id = t.hod_id)'),
            'rating' => F::expr("case when {$published} or t.stage is null then t.overall_rating end", 'number'),
            'finalRating' => F::expr("case when {$published} then t.final_rating end", 'number'),
            'overallScore' => F::expr("case when {$published} then t.overall_score end", 'number'),
            'reviewDate' => F::date('review_date'),
            'completionDate' => F::date('completion_date'),
            'acknowledged' => F::expr("case when t.acknowledged_at is not null then 'Yes' end"),
            'comments' => F::col('comments'),
        ];
        // manager comments reach the employee only when the review is published
        $def['present'] = function (array $out, ModuleEngine $e) {
            $a = DB::table('employee_reviews')->where('id', $out['id'])->first(['employee_id', 'stage']);
            if ($a && $a->stage && ! in_array($a->stage, ['published', 'acknowledged'], true) && (int) $a->employee_id === (int) $e->ctx->user->id) {
                $out['comments'] = null;
            }

            return $out;
        };
        $def['status'] = F::statusCol('status', ['scheduled', 'in_progress', 'completed']);
        $def['statusLocked'] = true;
        $legacy = $def['derive'];
        $def['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($legacy) {
            $cur = $id ? DB::table('employee_reviews')->find($id) : null;
            if ($cur && $cur->stage) {
                throw ValidationException::withMessages(['_' => 'Cycle appraisals are written through the review form, not edited directly.']);
            }
            if ($e->ctx->isEmployee()) {
                throw new HttpException(403, 'Appraisals are created by launching a review cycle.');
            }

            return $legacy($row, $input, $creating);
        };
        $hr = ['edit-employee-reviews'];
        $def['rowActions'] = [
            'calibrate' => ['label' => 'Calibrate', 'icon' => 'sliders', 'admin' => true, 'permission' => $hr,
                'fields' => [F::field('finalRating', 'Final rating', 'number', ['required' => true]), F::field('note', 'Calibration note', 'textarea', ['required' => true])],
                'visible' => fn (array $r) => $r['stage'] === 'Calibration',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $a = DB::table('employee_reviews')->find($id);
                    if ((int) $a->employee_id === (int) $e->ctx->user->id) {
                        throw ValidationException::withMessages(['_' => 'You cannot calibrate your own rating.']);
                    }
                    $scale = (int) DB::table('review_cycles')->where('id', $a->review_cycle_id)->value('rating_scale');
                    $v = $input['finalRating'];
                    if (! is_numeric($v) || (float) $v < 1 || (float) $v > $scale) {
                        throw ValidationException::withMessages(['finalRating' => "Final rating goes from 1 to {$scale}."]);
                    }
                    DB::table('employee_reviews')->where('id', $id)->update(['final_rating' => (float) $v, 'calibration_note' => $input['note'], 'updated_at' => now()]);

                    return 'Final rating set to ' . (float) $v;
                }],
            'acknowledge' => ['label' => 'Acknowledge', 'icon' => 'check', 'tone' => 'primary', 'ability' => 'read',
                'fields' => [F::field('agree', 'Do you agree with the review?', 'select', ['options' => ['Agree', 'Disagree'], 'required' => true]),
                    F::field('comment', 'Comments', 'textarea')],
                'visible' => fn (array $r) => $r['stage'] === 'Published',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $a = DB::table('employee_reviews')->find($id);
                    if ((int) $a->employee_id !== (int) $e->ctx->user->id) {
                        throw new HttpException(403, 'Only the employee acknowledges the review.');
                    }
                    $disagree = strtolower((string) $input['agree']) === 'disagree';
                    if ($disagree && trim((string) ($input['comment'] ?? '')) === '') {
                        throw ValidationException::withMessages(['comment' => 'Explain what you disagree with.']);
                    }
                    DB::table('employee_reviews')->where('id', $id)->update(['stage' => 'acknowledged', 'acknowledged_at' => now(),
                        'employee_comment' => trim(($disagree ? 'Disagree: ' : 'Agree: ') . ($input['comment'] ?? '')), 'updated_at' => now()]);

                    return $disagree ? 'Acknowledged with disagreement — HR has been told' : 'Review acknowledged';
                }],
            'createRevision' => ['label' => 'Draft salary revision', 'icon' => 'trending-up', 'admin' => true, 'permission' => ['create-employee-salaries'],
                'fields' => [F::field('incrementPercent', 'Increment %', 'number', ['required' => true]), F::field('effectiveFrom', 'Effective from', 'date', ['required' => true])],
                'visible' => fn (array $r) => in_array($r['stage'], ['Calibration', 'Published', 'Acknowledged'], true),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::draftRevision($id, $input, $e)],
        ];
        $def['unique'] = [['employee_id', 'review_cycle_id']];

        return $def;
    }

    private static function draftRevision(int $id, array $input, ModuleEngine $e): string
    {
        if (! Payroll::ready()) {
            throw ValidationException::withMessages(['_' => 'Payroll is not installed.']);
        }
        $a = DB::table('employee_reviews')->find($id);
        if ($a->salary_revision_id && DB::table('salary_revisions')->where('id', $a->salary_revision_id)->whereIn('status', ['pending', 'approved'])->exists()) {
            throw ValidationException::withMessages(['_' => 'A salary revision was already drafted from this appraisal.']);
        }
        $pct = $input['incrementPercent'];
        if (! is_numeric($pct) || (float) $pct <= 0 || (float) $pct > 100) {
            throw ValidationException::withMessages(['incrementPercent' => 'Increment is a percentage between 0 and 100.']);
        }
        $from = (string) $input['effectiveFrom'];
        $current = PayrollEngine::revisionFor((int) $a->employee_id, $from);
        if (! $current || ! $current->structure_id) {
            throw ValidationException::withMessages(['_' => 'The employee has no approved salary revision to increase. Add one under Salary Revisions.']);
        }
        if ($from <= $current->effective_from) {
            throw ValidationException::withMessages(['effectiveFrom' => 'The new salary must start after ' . date('d M Y', strtotime($current->effective_from)) . '.']);
        }
        $ctc = round((float) $current->annual_ctc * (1 + (float) $pct / 100), -2);
        $structure = DB::table('salary_structures')->find($current->structure_id);
        $b = PayrollEngine::breakdown((int) $e->ctx->companyId, $structure, $ctc);
        $cycle = DB::table('review_cycles')->where('id', $a->review_cycle_id)->value('name');
        $revId = DB::table('salary_revisions')->insertGetId(['employee_id' => $a->employee_id, 'structure_id' => $structure->id, 'structure_version' => $structure->version,
            'annual_ctc' => $ctc, 'monthly_gross' => $b['gross'], 'previous_ctc' => $current->annual_ctc, 'breakdown' => json_encode($b['lines']),
            'effective_from' => $from, 'reason' => $a->recommendation === 'promotion' ? 'promotion' : 'annual', 'note' => "From appraisal: {$cycle} ({$pct}% increment)",
            'status' => 'pending', 'company_id' => $e->ctx->companyId, 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employee_reviews')->where('id', $id)->update(['salary_revision_id' => $revId, 'increment_percent' => (float) $pct, 'updated_at' => now()]);

        return 'Salary revision drafted: ₹' . number_format($ctc) . ' a year from ' . date('d M Y', strtotime($from)) . ' — waiting for approval under Salary Revisions';
    }

    // ================================================================== libraries

    private static function libraryDef(): array
    {
        return [
            'title' => 'Goal Library', 'table' => 'goal_library',
            'fields' => [
                'title' => F::col('title'), 'kra' => F::col('kra'), 'metric' => F::col('metric'), 'targetValue' => F::num('target_value'),
                'unit' => F::col('unit'), 'weight' => F::num('weight'), 'department' => F::ref('departments', 'department_id', 'r.name', false),
                'description' => F::col('description'),
            ],
            'status' => F::statusCol('status', ['active', 'inactive']),
            'unique' => ['title'],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                if (isset($row['weight']) && ((float) $row['weight'] <= 0 || (float) $row['weight'] > 100)) {
                    throw ValidationException::withMessages(['weight' => 'Weight is a percentage between 1 and 100.']);
                }
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
        ];
    }

    private static function competenciesDef(): array
    {
        return [
            'title' => 'Competencies', 'table' => 'competencies',
            'scope' => function ($q, ModuleEngine $e) {
                if ($e->ctx->companyId) {
                    self::seed((int) $e->ctx->companyId);
                }
                $e->applyTenantScope($q, 'competencies', 't');
            },
            'fields' => [
                'name' => F::col('name'), 'kind' => F::col('kind', null, ['values' => ['core', 'functional', 'behavioural', 'leadership']]),
                'description' => F::col('description'), 'indicators' => F::col('indicators'),
            ],
            'status' => F::statusCol('status', ['active', 'inactive']),
            'unique' => ['name'],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e) {
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
        ];
    }

    // ================================================================== feedback, 1:1, PIP, IDP, succession

    private static function feedbackDef(): array
    {
        return [
            'title' => '360° Feedback', 'table' => 'feedback_requests', 'selfService' => true, 'self' => null,
            'scope' => function ($q, ModuleEngine $e) {
                $e->applyTenantScope($q, 'feedback_requests', 't');
                if ($e->ctx->isEmployee()) {
                    $me = (int) $e->ctx->user->id;   // requests I must answer, about me, or about my team (content hidden below)
                    $q->where(fn ($w) => $w->where('t.reviewer_id', $me)->orWhereIn('t.appraisal_id', fn ($s) => $s->from('employee_reviews')->select('id')
                        ->where(fn ($x) => $x->where('employee_id', $me)->orWhere('reviewer_id', $me))));
                }
            },
            'present' => function (array $out, ModuleEngine $e) {
                $f = DB::table('feedback_requests as f')->join('employee_reviews as a', 'a.id', '=', 'f.appraisal_id')->where('f.id', $out['id'])
                    ->first(['f.reviewer_id', 'a.employee_id']);
                if ($f && (int) $f->employee_id === (int) $e->ctx->user->id && (int) $f->reviewer_id !== (int) $e->ctx->user->id) {
                    $out['rating'] = $out['strengths'] = $out['improvements'] = null;   // the appraisee sees status only
                }

                return $out;
            },
            'fields' => [
                'about' => F::expr('(select u.name from users u join employee_reviews a on a.employee_id = u.id where a.id = t.appraisal_id)'),
                'appraisal' => F::ref('employee_reviews', 'appraisal_id', "(select u.name from users u where u.id = r.employee_id) || ' — ' || (select c.name from review_cycles c where c.id = r.review_cycle_id)", false),
                'reviewer' => F::user('reviewer_id'),
                'relationship' => F::col('relationship', null, ['values' => ['peer', 'subordinate', 'manager', 'other']]),
                'rating' => F::expr('t.rating', 'number'),
                'strengths' => F::expr('t.strengths'),
                'improvements' => F::expr('t.improvements'),
                'submittedAt' => F::expr("to_char(t.submitted_at, 'DD Mon YYYY')"),
            ],
            'status' => F::statusCol('status', ['pending', 'submitted', 'declined']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                if (! $creating) {
                    throw ValidationException::withMessages(['_' => 'Use Give feedback or Decline.']);
                }
                $a = DB::table('employee_reviews')->find($row['appraisal_id'] ?? 0);
                if (! $a) {
                    throw ValidationException::withMessages(['appraisal' => 'Pick the appraisal.']);
                }
                $me = (int) $e->ctx->user->id;
                $mayNominate = (int) $a->employee_id === $me || (int) $a->reviewer_id === $me || self::isHr($e->ctx);
                if (! $mayNominate) {
                    throw new HttpException(403, 'Reviewers are nominated by the employee, their manager or HR.');
                }
                $cycle = DB::table('review_cycles')->find($a->review_cycle_id);
                if ((int) $cycle->peer_feedback <= 0) {
                    throw ValidationException::withMessages(['appraisal' => '360° feedback is switched off for this cycle.']);
                }
                if (! in_array($cycle->phase, ['goal_setting', 'review'], true)) {
                    throw ValidationException::withMessages(['appraisal' => 'Feedback can be requested during goal setting and reviews.']);
                }
                if (DB::table('feedback_requests')->where('appraisal_id', $a->id)->where('status', '!=', 'declined')->count() >= (int) $cycle->peer_feedback) {
                    throw ValidationException::withMessages(['reviewer' => "This cycle allows {$cycle->peer_feedback} 360° reviewer(s) per employee."]);
                }
                if ((int) ($row['reviewer_id'] ?? 0) === (int) $a->employee_id) {
                    throw ValidationException::withMessages(['reviewer' => 'Pick someone other than the employee.']);
                }
                if (DB::table('feedback_requests')->where('appraisal_id', $a->id)->where('reviewer_id', $row['reviewer_id'] ?? 0)->exists()) {
                    throw ValidationException::withMessages(['reviewer' => 'This person was already asked.']);
                }
                $row['status'] = 'pending';
                $row['company_id'] = $e->ctx->companyId;

                return $row;
            },
            'rowActions' => [
                'give' => ['label' => 'Give feedback', 'icon' => 'message-square', 'tone' => 'primary', 'ability' => 'read',
                    'fields' => [F::field('rating', 'Overall rating (1–5)', 'number', ['required' => true]), F::field('strengths', 'Strengths', 'textarea', ['required' => true]),
                        F::field('improvements', 'Areas to improve', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $f = DB::table('feedback_requests')->find($id);
                        if ((int) $f->reviewer_id !== (int) $e->ctx->user->id) {
                            throw new HttpException(403, 'Only the person asked can give this feedback.');
                        }
                        $scale = (int) DB::table('review_cycles')->join('employee_reviews', 'employee_reviews.review_cycle_id', '=', 'review_cycles.id')
                            ->where('employee_reviews.id', $f->appraisal_id)->value('review_cycles.rating_scale');
                        if (! is_numeric($input['rating']) || (float) $input['rating'] < 1 || (float) $input['rating'] > $scale) {
                            throw ValidationException::withMessages(['rating' => "Rating goes from 1 to {$scale}."]);
                        }
                        DB::table('feedback_requests')->where('id', $id)->update(['status' => 'submitted', 'rating' => (float) $input['rating'],
                            'strengths' => mb_substr((string) $input['strengths'], 0, 3000), 'improvements' => mb_substr((string) $input['improvements'], 0, 3000),
                            'submitted_at' => now(), 'updated_at' => now()]);
                        self::score((int) $f->appraisal_id);

                        return 'Thank you — feedback submitted';
                    }],
                'decline' => ['label' => 'Decline', 'icon' => 'x', 'ability' => 'read', 'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        if ((int) DB::table('feedback_requests')->where('id', $id)->value('reviewer_id') !== (int) $e->ctx->user->id) {
                            throw new HttpException(403, 'Only the person asked can decline.');
                        }
                        DB::table('feedback_requests')->where('id', $id)->update(['status' => 'declined', 'updated_at' => now()]);

                        return 'Request declined';
                    }],
            ],
        ];
    }

    private static function continuousDef(): array
    {
        return [
            'title' => 'Continuous Feedback', 'table' => 'continuous_feedback', 'selfService' => true, 'self' => null,
            'scope' => function ($q, ModuleEngine $e) {
                $e->applyTenantScope($q, 'continuous_feedback', 't');
                if ($e->ctx->isEmployee()) {
                    $me = (int) $e->ctx->user->id;
                    $q->where(fn ($w) => $w->where('t.from_id', $me)->orWhere('t.to_id', $me)->orWhere('t.visibility', 'public')
                        ->orWhereIn('t.to_id', fn ($s) => $s->from('employees')->select('user_id')->where('reporting_manager_id', $me)));
                }
            },
            'fields' => [
                'from' => F::user('from_id'), 'to' => F::user('to_id'),
                'kind' => F::col('kind', null, ['values' => ['praise', 'suggestion', 'concern']]),
                'message' => F::col('message'),
                'visibility' => F::col('visibility', null, ['values' => ['private', 'public']]),
                'competency' => F::ref('competencies', 'competency_id', 'r.name', false),
                'date' => F::expr("to_char(t.created_at, 'DD Mon YYYY')"),
            ],
            'status' => F::statusConst('Shared'),
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                if (! $creating) {
                    if ((int) DB::table('continuous_feedback')->where('id', $id)->value('from_id') !== (int) $e->ctx->user->id) {
                        throw new HttpException(403, 'Only the author can edit this feedback.');
                    }
                }
                $row['from_id'] = $creating ? (int) $e->ctx->user->id : DB::table('continuous_feedback')->where('id', $id)->value('from_id');
                if ($creating && empty($row['to_id'])) {
                    throw ValidationException::withMessages(['to' => 'Who is this feedback for?']);
                }
                if ((int) ($row['to_id'] ?? 0) === (int) $row['from_id']) {
                    throw ValidationException::withMessages(['to' => 'Feedback goes to someone else.']);
                }
                if ($creating && trim((string) ($row['message'] ?? '')) === '') {
                    throw ValidationException::withMessages(['message' => 'Write the feedback.']);
                }
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                    $row['kind'] ??= 'praise';
                    $row['visibility'] ??= 'private';
                }

                return $row;
            },
            'delete' => function (int $id, ModuleEngine $e) {
                if ((int) DB::table('continuous_feedback')->where('id', $id)->value('from_id') !== (int) $e->ctx->user->id && ! self::isHr($e->ctx)) {
                    throw new HttpException(403, 'Only the author or HR can delete feedback.');
                }
                DB::table('continuous_feedback')->where('id', $id)->delete();
            },
        ];
    }

    private static function managerOrHr(ModuleEngine $e, int $employeeId): void
    {
        $me = (int) $e->ctx->user->id;
        if ($employeeId === $me) {
            throw ValidationException::withMessages(['employee' => 'Pick a team member, not yourself.']);
        }
        if ($e->ctx->isEmployee() && ! self::reportsTo($employeeId, $me)) {
            throw new HttpException(403, 'You can only do this for people who report to you.');
        }
    }

    private static function oneOnOnesDef(): array
    {
        return [
            'title' => 'One-to-One Meetings', 'table' => 'one_on_ones', 'selfService' => true, 'self' => null,
            'formConfig' => ['labels' => ['agenda' => 'Agenda', 'notes' => 'Notes', 'actionItems' => 'Action items'], 'locked' => ['employee']],
            'scope' => self::teamScope('one_on_ones', [['employee_id', 'own'], ['manager_id', 'own']]),
            'fields' => [
                'employee' => F::user('employee_id'), 'manager' => F::user('manager_id'), 'date' => F::date('meeting_date'),
                'agenda' => F::col('agenda'), 'notes' => F::col('notes'), 'actionItems' => F::col('action_items'), 'nextDate' => F::date('next_date'),
            ],
            'status' => F::statusCol('status', ['scheduled', 'completed', 'cancelled']),
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('one_on_ones')->find($id) : null;
                $me = (int) $e->ctx->user->id;
                if ($cur && $e->ctx->isEmployee() && (int) $cur->manager_id !== $me && (int) $cur->employee_id !== $me) {
                    throw new HttpException(403, 'Not your meeting.');
                }
                if ($creating) {
                    $row['manager_id'] = ! empty($row['manager_id']) && ! $e->ctx->isEmployee() ? $row['manager_id'] : $me;
                    $emp = (int) ($row['employee_id'] ?? 0);
                    if (! $emp) {
                        throw ValidationException::withMessages(['employee' => 'Pick the team member.']);
                    }
                    if ((int) $row['manager_id'] === $me) {
                        self::managerOrHr($e, $emp);
                    }
                    $row['company_id'] = $e->ctx->companyId;
                    $row['meeting_date'] ??= now()->toDateString();
                }
                $date = $row['meeting_date'] ?? $cur->meeting_date ?? null;
                $next = $row['next_date'] ?? $cur->next_date ?? null;
                if ($next && $date && $next <= $date) {
                    throw ValidationException::withMessages(['nextDate' => 'The next meeting comes after this one.']);
                }

                return $row;
            },
        ];
    }

    private static function pipDef(): array
    {
        return [
            'title' => 'Performance Improvement Plans', 'table' => 'pip_plans', 'self' => null,
            'formConfig' => ['labels' => ['objectives' => 'Objectives', 'support' => 'Support offered'], 'locked' => ['employee', 'objectives']],
            'scope' => self::teamScope('pip_plans', [['employee_id', 'own'], ['manager_id', 'own']]),
            'fields' => [
                'employee' => F::user('employee_id'), 'manager' => F::user('manager_id'),
                'from' => F::date('start_date'), 'to' => F::date('end_date'),
                'objectives' => F::col('objectives'), 'support' => F::col('support'), 'reviewNotes' => F::expr('t.review_notes'),
                'outcome' => F::expr('t.outcome_note'), 'acknowledged' => F::expr("to_char(t.acknowledged_at, 'DD Mon YYYY')"),
            ],
            'status' => F::statusCol('status', ['active', 'extended', 'successful', 'unsuccessful', 'cancelled']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('pip_plans')->find($id) : null;
                if ($cur && ! in_array($cur->status, ['active', 'extended'], true)) {
                    throw ValidationException::withMessages(['_' => 'A closed plan cannot be changed.']);
                }
                $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? 0);
                if (! $emp) {
                    throw ValidationException::withMessages(['employee' => 'Pick the employee.']);
                }
                if ((int) $emp === (int) $e->ctx->user->id) {
                    throw ValidationException::withMessages(['employee' => 'You cannot put yourself on a plan.']);
                }
                $start = $row['start_date'] ?? $cur->start_date ?? now()->toDateString();
                $end = $row['end_date'] ?? $cur->end_date ?? null;
                if (! $end || $end <= $start) {
                    throw ValidationException::withMessages(['to' => 'The plan ends after it starts.']);
                }
                if ((strtotime($end) - strtotime($start)) / 86400 < 30 && $creating) {
                    throw ValidationException::withMessages(['to' => 'Give the employee at least 30 days to improve.']);
                }
                if ($creating && trim((string) ($row['objectives'] ?? '')) === '') {
                    throw ValidationException::withMessages(['objectives' => 'List the measurable objectives.']);
                }
                if ($creating && DB::table('pip_plans')->where('employee_id', $emp)->whereIn('status', ['active', 'extended'])->exists()) {
                    throw ValidationException::withMessages(['employee' => 'This employee already has an open plan.']);
                }
                $row['start_date'] = $start;
                if ($creating) {
                    $row['manager_id'] ??= DB::table('employees')->where('user_id', $emp)->value('reporting_manager_id');
                    $row['status'] = 'active';
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
            'rowActions' => [
                'review' => ['label' => 'Add review note', 'icon' => 'message-square', 'admin' => true, 'permission' => ['edit-employee-reviews'],
                    'fields' => [F::field('note', 'Progress review', 'textarea', ['required' => true])], 'visible' => fn (array $r) => in_array($r['status'], ['Active', 'Extended'], true),
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $p = DB::table('pip_plans')->find($id);
                        DB::table('pip_plans')->where('id', $id)->update(['review_notes' => trim(($p->review_notes ? $p->review_notes . "\n" : '') . now()->format('d M Y') . ' — ' . $e->ctx->user->name . ': ' . $input['note']), 'updated_at' => now()]);

                        return 'Review note added';
                    }],
                'extend' => ['label' => 'Extend', 'icon' => 'calendar', 'admin' => true, 'permission' => ['edit-employee-reviews'],
                    'fields' => [F::field('endDate', 'New end date', 'date', ['required' => true]), F::field('note', 'Reason', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => in_array($r['status'], ['Active', 'Extended'], true),
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $p = DB::table('pip_plans')->find($id);
                        if ($input['endDate'] <= $p->end_date) {
                            throw ValidationException::withMessages(['endDate' => 'Pick a date after the current end date.']);
                        }
                        DB::table('pip_plans')->where('id', $id)->update(['end_date' => $input['endDate'], 'status' => 'extended',
                            'review_notes' => trim(($p->review_notes ? $p->review_notes . "\n" : '') . now()->format('d M Y') . ' — extended to ' . $input['endDate'] . ': ' . $input['note']), 'updated_at' => now()]);

                        return 'Plan extended';
                    }],
                'closePlan' => ['label' => 'Close plan', 'icon' => 'check', 'admin' => true, 'permission' => ['edit-employee-reviews'],
                    'fields' => [F::field('outcome', 'Outcome', 'select', ['options' => ['Successful', 'Unsuccessful', 'Cancelled'], 'required' => true]),
                        F::field('note', 'Outcome note', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => in_array($r['status'], ['Active', 'Extended'], true),
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $outcome = strtolower((string) $input['outcome']);
                        if (! in_array($outcome, ['successful', 'unsuccessful', 'cancelled'], true)) {
                            throw ValidationException::withMessages(['outcome' => 'Pick the outcome.']);
                        }
                        DB::table('pip_plans')->where('id', $id)->update(['status' => $outcome, 'outcome_note' => $input['note'], 'updated_at' => now()]);

                        return 'Plan closed: ' . $outcome . ($outcome === 'unsuccessful' ? ' — next steps (e.g. separation) are handled in Lifecycle' : '');
                    }],
                'acknowledge' => ['label' => 'Acknowledge plan', 'icon' => 'check', 'ability' => 'read',
                    'visible' => fn (array $r) => in_array($r['status'], ['Active', 'Extended'], true) && empty($r['acknowledged']),
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        if ((int) DB::table('pip_plans')->where('id', $id)->value('employee_id') !== (int) $e->ctx->user->id) {
                            throw new HttpException(403, 'Only the employee acknowledges the plan.');
                        }
                        DB::table('pip_plans')->where('id', $id)->update(['acknowledged_at' => now(), 'updated_at' => now()]);

                        return 'Plan acknowledged';
                    }],
            ],
        ];
    }

    private static function idpDef(): array
    {
        return [
            'title' => 'Development Plans', 'table' => 'development_plans', 'selfService' => true, 'self' => null,
            'scope' => self::teamScope('development_plans', [['employee_id', 'own'], ['employee_id', 'team']]),
            'fields' => [
                'employee' => F::user('employee_id'), 'cycle' => F::ref('review_cycles', 'cycle_id', 'r.name', false),
                'competency' => F::ref('competencies', 'competency_id', 'r.name', false), 'goal' => F::col('goal'), 'actions' => F::col('actions'),
                'learning' => F::ref('training_programs', 'training_program_id', 'r.name', false), 'targetDate' => F::date('target_date'),
                'progress' => F::ranged('progress', 0, 100, true),
            ],
            'status' => F::statusCol('status', ['planned', 'in_progress', 'completed', 'cancelled']),
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('development_plans')->find($id) : null;
                $me = (int) $e->ctx->user->id;
                $emp = (int) ($row['employee_id'] ?? $cur->employee_id ?? ($e->ctx->isEmployee() ? $me : 0));
                if ($e->ctx->isEmployee() && $emp !== $me && ! self::reportsTo($emp, $me)) {
                    throw new HttpException(403, 'You can plan your own development or your team members\'.');
                }
                if (! $emp) {
                    throw ValidationException::withMessages(['employee' => 'Pick the employee.']);
                }
                $row['employee_id'] = $emp;
                if (empty($row['goal'] ?? $cur->goal ?? null)) {
                    throw ValidationException::withMessages(['goal' => 'Describe the development goal.']);
                }
                $progress = (int) ($row['progress'] ?? $cur->progress ?? 0);
                if (! isset($row['status'])) {
                    $row['status'] = $progress >= 100 ? 'completed' : ($progress > 0 ? 'in_progress' : ($cur->status ?? 'planned'));
                }
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
        ];
    }

    private static function successionDef(): array
    {
        return [
            'title' => 'Succession Plans', 'table' => 'succession_plans', 'employee' => 'hidden',
            'fields' => [
                'role' => F::col('role'), 'position' => F::ref('positions', 'position_id', 'r.name', false),
                'incumbent' => F::user('incumbent_id'), 'successor' => F::user('successor_id'),
                'readiness' => F::col('readiness', null, ['values' => ['ready_now', '1_2_years', '3_plus_years']]),
                'riskOfLoss' => F::col('risk_of_loss', null, ['values' => ['low', 'medium', 'high']]),
                'successorRating' => F::expr("(select a.final_rating from employee_reviews a where a.employee_id = t.successor_id and a.stage in ('published','acknowledged') order by a.published_at desc limit 1)", 'number'),
                'successorPotential' => F::expr("(select initcap(a.potential) from employee_reviews a where a.employee_id = t.successor_id and a.potential is not null order by a.id desc limit 1)"),
                'notes' => F::col('notes'),
            ],
            'status' => F::statusCol('status', ['active', 'inactive']),
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('succession_plans')->find($id) : null;
                $successor = $row['successor_id'] ?? $cur->successor_id ?? null;
                if (! $successor) {
                    throw ValidationException::withMessages(['successor' => 'Pick the successor.']);
                }
                if ($successor && (int) $successor === (int) ($row['incumbent_id'] ?? $cur->incumbent_id ?? 0)) {
                    throw ValidationException::withMessages(['successor' => 'The successor must be someone other than the incumbent.']);
                }
                if (empty($row['role'] ?? $cur->role ?? null)) {
                    $row['role'] = ! empty($row['position_id']) ? DB::table('positions')->where('id', $row['position_id'])->value('name') : null;
                    if (! $row['role']) {
                        throw ValidationException::withMessages(['role' => 'Name the key role.']);
                    }
                }
                if ($creating) {
                    $row['company_id'] = $e->ctx->companyId;
                }

                return $row;
            },
        ];
    }

    // ================================================================== dashboards

    /** Calibration view: distribution vs target, 9-box talent grid, by department, open steps. */
    public static function calibration(int $cycleId, ApiContext $ctx): array
    {
        $cycle = DB::table('review_cycles')->find($cycleId);
        $rows = DB::table('employee_reviews as a')->join('users as u', 'u.id', '=', 'a.employee_id')->leftJoin('employees as e', 'e.user_id', '=', 'a.employee_id')
            ->leftJoin('departments as d', 'd.id', '=', 'e.department_id')->where('a.review_cycle_id', $cycleId)
            ->get(['a.id', 'u.name', 'd.name as department', 'a.stage', 'a.overall_score', 'a.manager_rating', 'a.final_rating', 'a.potential', 'a.recommendation', 'a.increment_percent']);
        $scale = (int) $cycle->rating_scale;
        $rated = $rows->filter(fn ($r) => ($r->final_rating ?? $r->manager_rating ?? $r->overall_score) !== null);
        $value = fn ($r) => (float) ($r->final_rating ?? $r->manager_rating ?? $r->overall_score);
        $actual = [];
        foreach (self::distribution($cycle) as $rating => $pct) {
            $count = $rated->filter(fn ($r) => (int) round($value($r)) === $rating)->count();
            $actual[] = ['rating' => $rating, 'label' => self::labels($cycle)[$rating] ?? (string) $rating, 'target' => $pct,
                'count' => $count, 'actual' => $rated->count() ? round($count / $rated->count() * 100, 1) : 0.0];
        }
        $band = function (float $v) use ($scale) {
            $ratio = $v / $scale;

            return $ratio >= 0.8 ? 'high' : ($ratio >= 0.6 ? 'medium' : 'low');
        };
        $grid = [];
        foreach (['high', 'medium', 'low'] as $p) {
            foreach (['low', 'medium', 'high'] as $perf) {
                $grid["{$p}|{$perf}"] = ['potential' => $p, 'performance' => $perf, 'people' => []];
            }
        }
        foreach ($rated as $r) {
            if ($r->potential) {
                $grid[$r->potential . '|' . $band($value($r))]['people'][] = $r->name;
            }
        }
        $depts = $rated->groupBy(fn ($r) => $r->department ?: 'Unassigned')->map(fn ($g, $k) => ['department' => $k, 'count' => $g->count(),
            'average' => round($g->avg(fn ($r) => $value($r)), 2)])->values();

        return [
            'cycle' => ['id' => $cycleId, 'name' => $cycle->name, 'phase' => $cycle->phase, 'scale' => $scale],
            'stages' => $rows->groupBy('stage')->map->count(),
            'distribution' => $actual,
            'grid' => array_values($grid),
            'departments' => $depts,
            'recommendations' => $rows->whereNotNull('recommendation')->groupBy('recommendation')->map->count(),
            'people' => $rows->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'department' => $r->department, 'stage' => $r->stage,
                'score' => $r->overall_score !== null ? (float) $r->overall_score : null, 'manager' => $r->manager_rating !== null ? (float) $r->manager_rating : null,
                'final' => $r->final_rating !== null ? (float) $r->final_rating : null, 'potential' => $r->potential, 'recommendation' => $r->recommendation])->values(),
        ];
    }

    /** Workforce analytics for the caller's scope. */
    public static function workforce(ApiContext $ctx): array
    {
        $users = Attendance::scopeUsers($ctx);
        $emps = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->leftJoin('departments as d', 'd.id', '=', 'e.department_id')
            ->whereIn('e.user_id', $users ?: [0])->get(['e.user_id', 'e.gender', 'e.date_of_birth', 'e.date_of_joining', 'd.name as department']);
        $n = $emps->count();
        $today = now()->toDateString();
        $ages = ['Under 25' => 0, '25–34' => 0, '35–44' => 0, '45–54' => 0, '55+' => 0, 'Unknown' => 0];
        foreach ($emps as $e) {
            $age = $e->date_of_birth ? (int) floor((strtotime($today) - strtotime($e->date_of_birth)) / (365.25 * 86400)) : null;
            $key = $age === null ? 'Unknown' : ($age < 25 ? 'Under 25' : ($age < 35 ? '25–34' : ($age < 45 ? '35–44' : ($age < 55 ? '45–54' : '55+'))));
            $ages[$key]++;
        }
        $tenure = $emps->filter(fn ($e) => $e->date_of_joining)->avg(fn ($e) => (strtotime($today) - strtotime($e->date_of_joining)) / (365.25 * 86400));
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $months[] = date('Y-m', strtotime(now()->format('Y-m-01') . " -{$i} month"));
        }
        $company = DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->pluck('user_id');
        $joins = array_fill_keys($months, 0);
        foreach (DB::table('employees')->whereIn('user_id', $users ?: [0])->whereNotNull('date_of_joining')->where('date_of_joining', '>=', $months[0] . '-01')->pluck('date_of_joining') as $d) {
            $joins[substr((string) $d, 0, 7)] = ($joins[substr((string) $d, 0, 7)] ?? 0) + 1;
        }
        $exits = array_fill_keys($months, 0);
        if (SchemaCache::hasTable('separation_cases')) {
            foreach (DB::table('separation_cases')->whereIn('employee_id', $company)->whereNotIn('status', ['withdrawn', 'retained'])
                ->where('last_working_day', '>=', $months[0] . '-01')->where('last_working_day', '<=', $today)->pluck('last_working_day') as $d) {
                $exits[substr((string) $d, 0, 7)] = ($exits[substr((string) $d, 0, 7)] ?? 0) + 1;
            }
        }
        $exitsYear = array_sum($exits);
        $from30 = now()->subDays(30)->toDateString();
        $att = DB::table('attendance_records')->whereIn('employee_id', $users ?: [0])->whereBetween('date', [$from30, $today]);
        $workDays = (clone $att)->whereNotIn('status', ['holiday', 'weekend'])->count();
        $absent = (clone $att)->where('status', 'absent')->count() + 0.5 * (clone $att)->where('status', 'half_day')->count();
        $leaveTrend = array_fill_keys($months, 0.0);
        foreach (DB::table('leave_applications')->whereIn('employee_id', $users ?: [0])->where('status', 'approved')->where('start_date', '>=', $months[0] . '-01')
            ->get(['start_date', 'total_days']) as $l) {
            $leaveTrend[substr((string) $l->start_date, 0, 7)] = ($leaveTrend[substr((string) $l->start_date, 0, 7)] ?? 0) + (float) $l->total_days;
        }
        $liability = 0.0;
        if (SchemaCache::hasColumn('leave_policies', 'encashable')) {
            $basic = DB::table('employee_salaries')->whereIn('employee_id', $users ?: [0])->where('is_active', true)->pluck('basic_salary', 'employee_id');
            foreach (DB::table('leave_balances as b')->join('leave_policies as p', 'p.leave_type_id', '=', 'b.leave_type_id')->where('p.encashable', true)
                ->whereIn('b.employee_id', $users ?: [0])->where('b.year', (int) now()->year)->get(['b.employee_id', 'b.remaining_days']) as $b) {
                $liability += max(0, (float) $b->remaining_days) * (float) ($basic[$b->employee_id] ?? 0) / 30;
            }
        }
        $salary = null;
        $overtime = null;
        if (SchemaCache::hasColumn('payroll_entries', 'engine')) {
            $run = DB::table('payroll_runs')->where('run_type', 'regular')->whereNotIn('status', ['draft', 'cancelled'])
                ->where(fn ($q) => $q->where('company_id', $ctx->companyId)->orWhere(fn ($x) => $x->whereNull('company_id')->whereIn('created_by', $ctx->companyUserIds)))
                ->orderByDesc('pay_period_start')->first();
            if ($run) {
                $byDept = DB::table('payroll_entries as pe')->leftJoin('departments as d', 'd.id', '=', 'pe.department_id')->where('pe.payroll_run_id', $run->id)
                    ->whereIn('pe.employee_id', $users ?: [0])->groupBy('d.name')->selectRaw("coalesce(d.name, 'Unassigned') as department, sum(pe.gross_pay) as gross, sum(pe.employer_cost) as cost")->get();
                $salary = ['period' => $run->period ?: substr((string) $run->pay_period_start, 0, 7), 'gross' => round((float) $byDept->sum('gross'), 2),
                    'employerCost' => round((float) $byDept->sum('cost'), 2), 'byDepartment' => $byDept];
                $overtime = round((float) DB::table('payroll_entries')->where('payroll_run_id', $run->id)->whereIn('employee_id', $users ?: [0])
                    ->get(['lines'])->sum(fn ($e) => collect(json_decode((string) $e->lines, true) ?: [])->where('code', 'OT')->sum('amount')), 2);
            }
        }
        $timeToFill = null;
        if (SchemaCache::hasTable('job_postings') && SchemaCache::hasTable('offers') && SchemaCache::hasColumn('offers', 'status')) {
            try {
                $timeToFill = DB::table('offers as o')->join('candidates as c', 'c.id', '=', 'o.candidate_id')->join('job_postings as j', 'j.id', '=', 'c.job_id')
                    ->whereIn('j.created_by', $ctx->companyUserIds)->where('o.status', 'accepted')
                    ->avg(DB::raw('extract(day from (o.updated_at - j.created_at))'));
            } catch (\Throwable) {
                $timeToFill = null;
            }
        }

        return [
            'headcount' => $n,
            'byDepartment' => $emps->groupBy(fn ($e) => $e->department ?: 'Unassigned')->map->count(),
            'gender' => $emps->groupBy(fn ($e) => $e->gender ? ucfirst(strtolower((string) $e->gender)) : 'Not stated')->map->count(),
            'ageBands' => $ages,
            'averageTenureYears' => $tenure !== null ? round($tenure, 1) : null,
            'joiningTrend' => $joins, 'exitTrend' => $exits,
            'attritionRate' => $n > 0 ? round($exitsYear / max(1, $n + $exitsYear / 2) * 100, 1) : 0.0,
            'absenteeismRate' => $workDays > 0 ? round($absent / $workDays * 100, 1) : 0.0,
            'leaveTrend' => $leaveTrend,
            'leaveLiability' => round($liability, 2),
            'salary' => $salary,
            'overtimeCost' => $overtime,
            'timeToFillDays' => $timeToFill !== null ? round((float) $timeToFill, 1) : null,
        ];
    }
}
