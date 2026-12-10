<?php

namespace App\Api;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Business Intelligence (requirements Section I): role dashboards, KPI scorecards with company
 * targets, drill-through to the records behind every number, and flat datasets for Power BI /
 * Excel (see BiController::feed). Everything is limited to the caller's company and, for HR /
 * managers, to the people their access scope covers (Attendance::scopeUsers). No AI / prediction.
 *
 * Board payload: {kpis: [{key,label,value,unit,prev,delta,better,target,status,drill}],
 *                 charts: [{key,type,title,labels,series:[{label,data}],drill?}],
 *                 tables: [{key,title,columns:[{key,label,type}],rows}]}
 */
class Bi
{
    /** board => [title, description, module the caller must be able to read] */
    public const BOARDS = [
        'executive' => ['Executive scorecard', 'Company KPIs against your targets: people, cost, hiring and compliance.', 'employees'],
        'workforce' => ['Real-time workforce', 'Who is in, on leave, late or not clocked in right now.', 'attendance'],
        'hr' => ['HR', 'Headcount, joiners and exits, attrition, tenure, probation and demographics.', 'employees'],
        'payroll' => ['Payroll', 'Gross, net and employer cost, statutory deductions and cost by department.', 'payrollRuns'],
        'recruitment' => ['Recruitment', 'Open jobs, candidate funnel, sources, offers and time to hire.', 'recruitment'],
        'compliance' => ['Compliance', 'PF / ESIC / PT / TDS dues, expiring documents and overdue probation.', 'complianceItems'],
        'cost' => ['Cost', 'People cost: payroll and expenses by month and department, cost per head.', 'payrollRuns'],
        'department' => ['Departments', 'Every department side by side: people, attendance, leave, cost and exits.', 'employees'],
    ];

    /** KPIs that can carry a company target, with the direction that is good. */
    public const TARGETS = [
        'headcount' => ['Headcount', 'up'], 'attrition' => ['Attrition % (annualised)', 'down'], 'attendance' => ['Attendance %', 'up'],
        'payrollCost' => ['Payroll cost (period)', 'down'], 'costPerHead' => ['Cost per employee / month', 'down'],
        'timeToHire' => ['Time to hire (days)', 'down'], 'offerAcceptance' => ['Offer acceptance %', 'up'],
        'complianceOverdue' => ['Overdue statutory items', 'down'], 'expenseSpend' => ['Expense spend (period)', 'down'],
    ];

    private array $ids;
    private array $monthKeys;
    private string $from;
    private string $to;
    private string $prevFrom;
    private string $prevTo;
    private array $deptNames;

    public function __construct(private ApiContext $ctx, private array $filters = [])
    {
        if (! $ctx->companyId || $ctx->isSuperAdmin() || $ctx->isEmployee()) {
            throw new HttpException(403, 'Reports & BI are for company admins, HR and managers.');
        }
        $months = in_array((int) ($filters['months'] ?? 6), [1, 3, 6, 12], true) ? (int) ($filters['months'] ?? 6) : 6;
        $this->monthKeys = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $this->monthKeys[] = now()->startOfMonth()->subMonthsNoOverflow($i)->format('Y-m');
        }
        $this->from = $this->monthKeys[0] . '-01';
        $this->to = now()->toDateString();
        $this->prevTo = Carbon::parse($this->from)->subDay()->toDateString();
        $this->prevFrom = Carbon::parse($this->from)->subMonthsNoOverflow($months)->toDateString();
        $this->ids = $this->people();
        $this->deptNames = DB::table('departments')->whereIn('created_by', $ctx->companyUserIds)->pluck('name', 'id')->map(fn ($v) => (string) $v)->all();
    }

    // ------------------------------------------------------------------ access

    public static function boards(ApiContext $ctx): array
    {
        $out = [];
        foreach (self::BOARDS as $key => [$title, $desc, $module]) {
            if (self::canRead($ctx, $module) && ($key !== 'executive' || self::canRead($ctx, 'payrollRuns') || $ctx->tier === 'company')) {
                $out[] = ['key' => $key, 'title' => $title, 'description' => $desc];
            }
        }

        return $out;
    }

    public static function canRead(ApiContext $ctx, string $module): bool
    {
        try {
            return (new ModuleEngine($ctx, $module, ModuleRegistry::get($module)))->allows('read');
        } catch (\Throwable) {
            return false;
        }
    }

    private function people(): array
    {
        $users = Attendance::scopeUsers($this->ctx);
        $dept = (int) ($this->filters['department'] ?? 0);
        $branch = (int) ($this->filters['branch'] ?? 0);
        if (! $dept && ! $branch) {
            return $users;
        }

        return DB::table('employees')->whereIn('user_id', $users ?: [0])
            ->when($dept, fn ($q) => $q->where('department_id', $dept))->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->pluck('user_id')->map(fn ($v) => (int) $v)->all();
    }

    private function ids(): array
    {
        return $this->ids ?: [0];
    }

    // ------------------------------------------------------------------ boards

    public function board(string $key): array
    {
        if (! array_key_exists($key, self::BOARDS) || ! in_array($key, array_column(self::boards($this->ctx), 'key'), true)) {
            throw new HttpException(403, 'You cannot open this board.');
        }
        $data = $this->{$key}();
        $targets = self::targets($this->ctx->companyId);
        foreach ($data['kpis'] as &$k) {
            $k += ['unit' => '', 'prev' => null, 'better' => self::TARGETS[$k['key']][1] ?? 'up', 'drill' => null];
            $k['delta'] = $k['prev'] !== null && (float) $k['prev'] != 0.0 && $k['value'] !== null
                ? round(((float) $k['value'] - (float) $k['prev']) / abs((float) $k['prev']) * 100, 1) : null;
            $k['target'] = $targets[$k['key']] ?? null;
            $k['status'] = self::rag($k['value'], $k['target'], $k['better']);
        }

        return ['board' => $key, 'title' => self::BOARDS[$key][0], 'period' => ['from' => $this->from, 'to' => $this->to, 'months' => count($this->monthKeys)],
            'labels' => array_map(fn ($m) => date('M y', strtotime($m . '-01')), $this->monthKeys), 'people' => count($this->ids),
            'generatedAt' => now()->toIso8601String()] + $data + ['charts' => [], 'tables' => []];
    }

    /** green / amber / red against the target (amber = within 10 %). */
    public static function rag($value, $target, string $better): ?string
    {
        if ($value === null || $target === null || $target === '') {
            return null;
        }
        $v = (float) $value;
        $t = (float) $target;
        $good = $better === 'up' ? $v >= $t : $v <= $t;
        if ($good) {
            return 'green';
        }
        $gap = $t == 0.0 ? 1 : abs($v - $t) / abs($t);

        return $gap <= 0.10 ? 'amber' : 'red';
    }

    private function executive(): array
    {
        $hr = $this->hrNumbers();
        $att = $this->attendanceRate($this->from, $this->to);
        $kpis = [
            ['key' => 'headcount', 'label' => 'Headcount', 'value' => count($this->ids), 'prev' => $this->headcountAt($this->prevTo), 'drill' => 'headcount'],
            ['key' => 'attrition', 'label' => 'Attrition (annualised)', 'value' => $hr['attrition'], 'unit' => '%', 'prev' => $hr['prevAttrition'], 'drill' => 'exits'],
            ['key' => 'attendance', 'label' => 'Attendance', 'value' => $att, 'unit' => '%', 'prev' => $this->attendanceRate($this->prevFrom, $this->prevTo), 'drill' => 'absentToday'],
        ];
        if (self::canRead($this->ctx, 'payrollRuns')) {
            $cost = $this->payrollTotals($this->from, $this->to);
            $prev = $this->payrollTotals($this->prevFrom, $this->prevTo);
            $kpis[] = ['key' => 'payrollCost', 'label' => 'Payroll cost', 'value' => $cost['cost'], 'unit' => '₹', 'prev' => $prev['cost']];
            $kpis[] = ['key' => 'costPerHead', 'label' => 'Cost per employee / month', 'value' => $cost['perHead'], 'unit' => '₹', 'prev' => $prev['perHead']];
        }
        if (self::canRead($this->ctx, 'recruitment')) {
            $r = $this->recruitNumbers($this->from, $this->to);
            $kpis[] = ['key' => 'openPositions', 'label' => 'Open positions', 'value' => $r['openings'], 'drill' => 'openJobs'];
            $kpis[] = ['key' => 'timeToHire', 'label' => 'Time to hire', 'value' => $r['timeToHire'], 'unit' => 'days', 'prev' => $this->recruitNumbers($this->prevFrom, $this->prevTo)['timeToHire']];
        }
        if (self::canRead($this->ctx, 'complianceItems')) {
            $kpis[] = ['key' => 'complianceOverdue', 'label' => 'Overdue statutory items', 'value' => $this->complianceCounts()['overdue'], 'drill' => 'complianceOverdue'];
        }
        if (self::canRead($this->ctx, 'expenseClaims')) {
            $kpis[] = ['key' => 'expenseSpend', 'label' => 'Expense spend', 'value' => $this->expenseTotal($this->from, $this->to), 'unit' => '₹', 'prev' => $this->expenseTotal($this->prevFrom, $this->prevTo)];
        }

        return ['kpis' => $kpis, 'charts' => [
            ['key' => 'headcountTrend', 'type' => 'line', 'title' => 'Headcount', 'labels' => $this->labels(), 'series' => [['label' => 'Headcount', 'data' => $hr['headcount']]], 'drill' => 'headcount'],
            ['key' => 'flow', 'type' => 'bar', 'title' => 'Joiners vs exits', 'labels' => $this->labels(), 'series' => [['label' => 'Joiners', 'data' => $hr['joiners']], ['label' => 'Exits', 'data' => $hr['exits']]], 'drill' => 'joiners'],
        ]];
    }

    private function workforce(): array
    {
        $t = $this->today();
        $byDept = [];
        foreach ($this->employeeMeta($this->ids) as $uid => $e) {
            $d = $e['department'] ?: 'No department';
            $byDept[$d] ??= ['total' => 0, 'present' => 0, 'leave' => 0];
            $byDept[$d]['total']++;
            $byDept[$d]['present'] += in_array($uid, $t['present'], true) ? 1 : 0;
            $byDept[$d]['leave'] += in_array($uid, $t['leave'], true) ? 1 : 0;
        }
        ksort($byDept);
        $hours = array_fill(6, 15, 0);   // 06:00 – 20:00
        foreach ($t['clockIns'] as $time) {
            $h = (int) date('G', strtotime((string) $time));
            if (isset($hours[$h])) {
                $hours[$h]++;
            }
        }
        $n = max(count($this->ids), 1);

        return [
            'kpis' => [
                ['key' => 'presentToday', 'label' => 'In today', 'value' => count($t['present']), 'drill' => 'presentToday'],
                ['key' => 'presentRate', 'label' => 'Present rate', 'value' => round(count($t['present']) / max($n - count($t['leave']), 1) * 100, 1), 'unit' => '%'],
                ['key' => 'onLeaveToday', 'label' => 'On leave', 'value' => count($t['leave']), 'drill' => 'onLeaveToday'],
                ['key' => 'lateToday', 'label' => 'Late', 'value' => count($t['late']), 'drill' => 'lateToday'],
                ['key' => 'notClocked', 'label' => 'Not clocked in', 'value' => count($t['missing']), 'drill' => 'absentToday'],
                ['key' => 'headcount', 'label' => 'Active employees', 'value' => count($this->ids), 'drill' => 'headcount'],
            ],
            'charts' => [
                ['key' => 'deptToday', 'type' => 'bar', 'title' => 'Present today by department', 'labels' => array_keys($byDept),
                    'series' => [['label' => 'Present', 'data' => array_column($byDept, 'present')], ['label' => 'On leave', 'data' => array_column($byDept, 'leave')], ['label' => 'Total', 'data' => array_column($byDept, 'total')]]],
                ['key' => 'clockIns', 'type' => 'bar', 'title' => 'Clock-ins by hour (today)', 'labels' => array_map(fn ($h) => sprintf('%02d:00', $h), array_keys($hours)),
                    'series' => [['label' => 'Clock-ins', 'data' => array_values($hours)]]],
            ],
            'live' => true,
        ];
    }

    private function hr(): array
    {
        $hr = $this->hrNumbers();
        $meta = $this->employeeMeta($this->ids);
        $tenure = ['< 1 yr' => 0, '1–3 yrs' => 0, '3–5 yrs' => 0, '5+ yrs' => 0];
        $gender = [];
        $type = [];
        foreach ($meta as $e) {
            if ($e['joined']) {
                $y = (time() - strtotime($e['joined'])) / (365.25 * 86400);
                $tenure[$y < 1 ? '< 1 yr' : ($y < 3 ? '1–3 yrs' : ($y < 5 ? '3–5 yrs' : '5+ yrs'))]++;
            }
            $g = $e['gender'] ? ucfirst(strtolower($e['gender'])) : 'Not stated';
            $gender[$g] = ($gender[$g] ?? 0) + 1;
            $et = $e['type'] ? ucwords(str_replace('_', ' ', $e['type'])) : 'Not set';
            $type[$et] = ($type[$et] ?? 0) + 1;
        }
        $exitByDept = [];
        foreach ($this->exitRows($this->from, $this->to) as $x) {
            $d = $meta[$x->employee_id]['department'] ?? null;
            $d = $d ?: 'No department';
            $exitByDept[$d] = ($exitByDept[$d] ?? 0) + 1;
        }
        arsort($exitByDept);

        return [
            'kpis' => [
                ['key' => 'headcount', 'label' => 'Headcount', 'value' => count($this->ids), 'prev' => $this->headcountAt($this->prevTo), 'drill' => 'headcount'],
                ['key' => 'joiners', 'label' => 'Joiners', 'value' => array_sum($hr['joiners']), 'drill' => 'joiners'],
                ['key' => 'exits', 'label' => 'Exits', 'value' => array_sum($hr['exits']), 'better' => 'down', 'drill' => 'exits'],
                ['key' => 'attrition', 'label' => 'Attrition (annualised)', 'value' => $hr['attrition'], 'unit' => '%', 'prev' => $hr['prevAttrition'], 'drill' => 'exits'],
                ['key' => 'probationDue', 'label' => 'Probation ending in 30 days', 'value' => count($this->probationDue()), 'drill' => 'probationDue'],
            ],
            'charts' => [
                ['key' => 'headcountTrend', 'type' => 'line', 'title' => 'Headcount', 'labels' => $this->labels(), 'series' => [['label' => 'Headcount', 'data' => $hr['headcount']]], 'drill' => 'headcount'],
                ['key' => 'flow', 'type' => 'bar', 'title' => 'Joiners vs exits', 'labels' => $this->labels(), 'series' => [['label' => 'Joiners', 'data' => $hr['joiners']], ['label' => 'Exits', 'data' => $hr['exits']]], 'drill' => 'joiners'],
                ['key' => 'exitByDept', 'type' => 'bar', 'title' => 'Exits by department', 'labels' => array_keys($exitByDept), 'series' => [['label' => 'Exits', 'data' => array_values($exitByDept)]], 'drill' => 'exits'],
                ['key' => 'tenure', 'type' => 'doughnut', 'title' => 'Tenure', 'labels' => array_keys($tenure), 'series' => [['label' => 'People', 'data' => array_values($tenure)]]],
                ['key' => 'gender', 'type' => 'doughnut', 'title' => 'Gender', 'labels' => array_keys($gender), 'series' => [['label' => 'People', 'data' => array_values($gender)]]],
                ['key' => 'empType', 'type' => 'doughnut', 'title' => 'Employment type', 'labels' => array_keys($type), 'series' => [['label' => 'People', 'data' => array_values($type)]]],
            ],
        ];
    }

    private function payroll(): array
    {
        $m = $this->payrollMonthly();
        $now = $this->payrollTotals($this->from, $this->to);
        $prev = $this->payrollTotals($this->prevFrom, $this->prevTo);
        $dept = $this->payrollByDepartment();

        return [
            'kpis' => [
                ['key' => 'payrollCost', 'label' => 'Employer cost', 'value' => $now['cost'], 'unit' => '₹', 'prev' => $prev['cost']],
                ['key' => 'gross', 'label' => 'Gross pay', 'value' => $now['gross'], 'unit' => '₹', 'prev' => $prev['gross']],
                ['key' => 'net', 'label' => 'Net pay', 'value' => $now['net'], 'unit' => '₹', 'prev' => $prev['net']],
                ['key' => 'statutory', 'label' => 'PF + ESIC + PT + TDS', 'value' => round(array_sum($now['statutory']), 2), 'unit' => '₹', 'prev' => round(array_sum($prev['statutory']), 2)],
                ['key' => 'costPerHead', 'label' => 'Cost per employee / month', 'value' => $now['perHead'], 'unit' => '₹', 'prev' => $prev['perHead']],
            ],
            'charts' => [
                ['key' => 'payTrend', 'type' => 'bar', 'title' => 'Pay by month', 'labels' => $this->labels(), 'series' => [['label' => 'Gross', 'data' => $m['gross']], ['label' => 'Net', 'data' => $m['net']], ['label' => 'Employer cost', 'data' => $m['cost']]]],
                ['key' => 'statutory', 'type' => 'doughnut', 'title' => 'Statutory deductions', 'labels' => array_keys($now['statutory']), 'series' => [['label' => '₹', 'data' => array_values($now['statutory'])]]],
                ['key' => 'deptCost', 'type' => 'bar', 'title' => 'Employer cost by department', 'labels' => array_keys($dept), 'series' => [['label' => 'Cost', 'data' => array_values(array_column($dept, 'cost'))]], 'drill' => 'departmentPeople'],
            ],
            'tables' => [[
                'key' => 'deptPay', 'title' => 'Payroll by department',
                'columns' => [['key' => 'department', 'label' => 'Department'], ['key' => 'people', 'label' => 'People paid', 'type' => 'number'], ['key' => 'gross', 'label' => 'Gross', 'type' => 'money'], ['key' => 'cost', 'label' => 'Employer cost', 'type' => 'money'], ['key' => 'avg', 'label' => 'Avg gross / payslip', 'type' => 'money']],
                'rows' => array_values(array_map(fn ($d, $name) => ['department' => $name] + $d, $dept, array_keys($dept))),
            ]],
        ];
    }

    private function recruitment(): array
    {
        $r = $this->recruitNumbers($this->from, $this->to);
        $prev = $this->recruitNumbers($this->prevFrom, $this->prevTo);
        $company = $this->ctx->companyId;
        $sources = DB::table('candidates as c')->leftJoin('candidate_sources as s', 's.id', '=', 'c.source_id')
            ->where(fn ($q) => $q->where('c.company_id', $company)->orWhereIn('c.created_by', $this->ctx->companyUserIds))->whereNull('c.deleted_at')
            ->whereBetween('c.created_at', [$this->from, $this->to . ' 23:59:59'])
            ->groupByRaw("coalesce(s.name, 'Direct')")->selectRaw("coalesce(s.name, 'Direct') as n, count(*) as c")->orderByDesc('c')->pluck('c', 'n')->all();
        $stages = ['New', 'Screening', 'Interview', 'Offer', 'Hired'];
        $funnel = [];
        $running = 0;
        foreach (array_reverse($stages) as $s) {
            $running += (int) ($r['byStatus'][$s] ?? 0) + ($s === 'New' ? (int) ($r['byStatus']['Applied'] ?? 0) : 0);
            $funnel[$s] = $running;
        }
        $funnel = array_reverse($funnel, true);

        return [
            'kpis' => [
                ['key' => 'openPositions', 'label' => 'Open positions', 'value' => $r['openings'], 'drill' => 'openJobs'],
                ['key' => 'applications', 'label' => 'Candidates', 'value' => $r['candidates'], 'prev' => $prev['candidates'], 'drill' => 'candidates'],
                ['key' => 'hires', 'label' => 'Hired', 'value' => (int) ($r['byStatus']['Hired'] ?? 0), 'prev' => (int) ($prev['byStatus']['Hired'] ?? 0), 'drill' => 'candidates'],
                ['key' => 'timeToHire', 'label' => 'Time to hire', 'value' => $r['timeToHire'], 'unit' => 'days', 'prev' => $prev['timeToHire']],
                ['key' => 'offerAcceptance', 'label' => 'Offer acceptance', 'value' => $r['offerAcceptance'], 'unit' => '%', 'prev' => $prev['offerAcceptance']],
            ],
            'charts' => [
                ['key' => 'funnel', 'type' => 'bar', 'title' => 'Candidate funnel', 'labels' => array_keys($funnel), 'series' => [['label' => 'Candidates', 'data' => array_values($funnel)]], 'drill' => 'candidates'],
                ['key' => 'sources', 'type' => 'doughnut', 'title' => 'Candidates by source', 'labels' => array_keys($sources), 'series' => [['label' => 'Candidates', 'data' => array_map('intval', array_values($sources))]]],
            ],
        ];
    }

    private function compliance(): array
    {
        $c = $this->complianceCounts();
        $docs = $this->docsExpiring();
        $byKind = DB::table('compliance_items')->where('company_id', $this->ctx->companyId)->where('status', 'pending')
            ->groupBy('kind')->selectRaw("upper(kind) as k, count(*) as c, coalesce(sum(amount),0) as a")->get();

        return [
            'kpis' => [
                ['key' => 'complianceOverdue', 'label' => 'Overdue statutory items', 'value' => $c['overdue'], 'better' => 'down', 'drill' => 'complianceOverdue'],
                ['key' => 'complianceDue', 'label' => 'Due in 7 days', 'value' => $c['dueSoon'], 'drill' => 'compliancePending'],
                ['key' => 'compliancePaid', 'label' => 'Paid / filed this period', 'value' => $c['done']],
                ['key' => 'pendingAmount', 'label' => 'Pending amount', 'value' => $c['amount'], 'unit' => '₹', 'drill' => 'compliancePending'],
                ['key' => 'docsExpiring', 'label' => 'Documents expiring (30 days)', 'value' => count($docs), 'drill' => 'docsExpiring'],
                ['key' => 'probationDue', 'label' => 'Probation ending (30 days)', 'value' => count($this->probationDue()), 'drill' => 'probationDue'],
            ],
            'charts' => [
                ['key' => 'pendingKind', 'type' => 'bar', 'title' => 'Pending items by type', 'labels' => $byKind->pluck('k')->all(), 'series' => [['label' => 'Items', 'data' => $byKind->pluck('c')->map(fn ($v) => (int) $v)->all()]], 'drill' => 'compliancePending'],
            ],
        ];
    }

    private function cost(): array
    {
        $pay = $this->payrollMonthly();
        $exp = $this->expenseMonthly();
        $dept = $this->payrollByDepartment();
        $expDept = $this->expenseByDepartment();
        $names = array_values(array_unique(array_merge(array_keys($dept), array_keys($expDept))));
        sort($names);
        $total = round(array_sum($pay['cost']) + array_sum($exp), 2);
        $slips = $this->payrollTotals($this->from, $this->to)['slips'];
        $rows = [];
        foreach ($names as $n) {
            $p = (float) ($dept[$n]['cost'] ?? 0);
            $x = (float) ($expDept[$n] ?? 0);
            $people = (int) ($dept[$n]['people'] ?? 0);
            $rows[] = ['department' => $n, 'payroll' => round($p, 2), 'expenses' => round($x, 2), 'total' => round($p + $x, 2),
                'share' => $total > 0 ? round(($p + $x) / $total * 100, 1) : 0];
        }
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total']);

        return [
            'kpis' => [
                ['key' => 'totalCost', 'label' => 'People cost (payroll + expenses)', 'value' => $total, 'unit' => '₹', 'better' => 'down'],
                ['key' => 'payrollCost', 'label' => 'Payroll cost', 'value' => round(array_sum($pay['cost']), 2), 'unit' => '₹'],
                ['key' => 'expenseSpend', 'label' => 'Expenses', 'value' => round(array_sum($exp), 2), 'unit' => '₹'],
                ['key' => 'costPerHead', 'label' => 'Cost per employee / month', 'value' => $slips ? round($total / $slips, 2) : null, 'unit' => '₹', 'better' => 'down', 'note' => 'payroll + expenses per payslip'],
            ],
            'charts' => [
                ['key' => 'costTrend', 'type' => 'bar', 'stacked' => true, 'title' => 'People cost by month', 'labels' => $this->labels(), 'series' => [['label' => 'Payroll', 'data' => $pay['cost']], ['label' => 'Expenses', 'data' => array_map(fn ($v) => round($v, 2), $exp)]]],
                ['key' => 'costDept', 'type' => 'bar', 'title' => 'Cost by department', 'labels' => array_column($rows, 'department'), 'series' => [['label' => 'Total', 'data' => array_column($rows, 'total')]], 'drill' => 'departmentPeople'],
            ],
            'tables' => [[
                'key' => 'costDept', 'title' => 'Cost by department',
                'columns' => [['key' => 'department', 'label' => 'Department'], ['key' => 'payroll', 'label' => 'Payroll', 'type' => 'money'], ['key' => 'expenses', 'label' => 'Expenses', 'type' => 'money'], ['key' => 'total', 'label' => 'Total', 'type' => 'money'], ['key' => 'share', 'label' => 'Share %', 'type' => 'number']],
                'rows' => $rows,
            ]],
        ];
    }

    private function department(): array
    {
        $meta = $this->employeeMeta($this->ids);
        $groups = [];
        foreach ($meta as $uid => $e) {
            $groups[$e['departmentId'] ?? 0][] = $uid;
        }
        $leave = DB::table('leave_applications')->whereIn('employee_id', $this->ids())->where('status', 'approved')
            ->whereBetween('start_date', [$this->from, $this->to])->groupBy('employee_id')->selectRaw('employee_id, sum(total_days) as d')->pluck('d', 'employee_id');
        $exits = collect($this->exitRows($this->from, $this->to))->countBy('employee_id');
        $pay = self::canRead($this->ctx, 'payrollRuns') ? $this->payrollByDepartment() : [];
        $rows = [];
        foreach ($groups as $deptId => $uids) {
            $name = $deptId ? ($this->deptNames[$deptId] ?? 'Department #' . $deptId) : 'No department';
            $rows[] = [
                'departmentId' => (int) $deptId, 'department' => $name, 'people' => count($uids),
                'attendance' => $this->attendanceRate($this->from, $this->to, $uids),
                'leaveDays' => round((float) collect($uids)->sum(fn ($u) => (float) ($leave[$u] ?? 0)), 1),
                'exits' => (int) collect($uids)->sum(fn ($u) => (int) ($exits[$u] ?? 0)),
                'cost' => $pay[$name]['cost'] ?? null,
            ];
        }
        usort($rows, fn ($a, $b) => $b['people'] <=> $a['people']);
        $columns = [['key' => 'department', 'label' => 'Department'], ['key' => 'people', 'label' => 'People', 'type' => 'number'],
            ['key' => 'attendance', 'label' => 'Attendance %', 'type' => 'number'], ['key' => 'leaveDays', 'label' => 'Leave days', 'type' => 'number'],
            ['key' => 'exits', 'label' => 'Exits', 'type' => 'number']];
        if ($pay) {
            $columns[] = ['key' => 'cost', 'label' => 'Employer cost', 'type' => 'money'];
        }

        return [
            'kpis' => [
                ['key' => 'departments', 'label' => 'Departments', 'value' => count(array_filter(array_keys($groups)))],
                ['key' => 'headcount', 'label' => 'People', 'value' => count($this->ids), 'drill' => 'headcount'],
                ['key' => 'largest', 'label' => 'Largest department', 'value' => $rows[0]['people'] ?? 0, 'note' => $rows[0]['department'] ?? null],
            ],
            'charts' => [
                ['key' => 'deptPeople', 'type' => 'bar', 'title' => 'People by department', 'labels' => array_column($rows, 'department'), 'series' => [['label' => 'People', 'data' => array_column($rows, 'people')]], 'drill' => 'departmentPeople'],
                ['key' => 'deptAttendance', 'type' => 'bar', 'title' => 'Attendance % by department', 'labels' => array_column($rows, 'department'), 'series' => [['label' => 'Attendance %', 'data' => array_column($rows, 'attendance')]]],
            ],
            'tables' => [['key' => 'departments', 'title' => 'Department comparison', 'columns' => $columns, 'rows' => $rows, 'drill' => 'departmentPeople']],
        ];
    }

    // ------------------------------------------------------------------ drill-through

    public const DRILLS = [
        'headcount' => 'Employees', 'joiners' => 'Joiners', 'exits' => 'Exits', 'presentToday' => 'In today',
        'absentToday' => 'Not clocked in today', 'onLeaveToday' => 'On leave today', 'lateToday' => 'Late today',
        'probationDue' => 'Probation ending in 30 days', 'docsExpiring' => 'Documents expiring in 30 days',
        'compliancePending' => 'Pending statutory items', 'complianceOverdue' => 'Overdue statutory items',
        'openJobs' => 'Open jobs', 'candidates' => 'Candidates', 'departmentPeople' => 'People in department',
    ];

    /** The records behind a number: {title, columns, rows} (max 1000 rows). */
    public function drill(string $metric, array $q = []): array
    {
        $needs = ['compliancePending' => 'complianceItems', 'complianceOverdue' => 'complianceItems', 'openJobs' => 'recruitment', 'candidates' => 'recruitment',
            'presentToday' => 'attendance', 'absentToday' => 'attendance', 'onLeaveToday' => 'attendance', 'lateToday' => 'attendance', 'docsExpiring' => 'employeeDocuments'];
        if (! isset(self::DRILLS[$metric]) || ! self::canRead($this->ctx, $needs[$metric] ?? 'employees')) {
            throw new HttpException(403, 'You cannot open these records.');
        }
        $person = [['key' => 'code', 'label' => 'Employee ID'], ['key' => 'name', 'label' => 'Name'], ['key' => 'department', 'label' => 'Department'],
            ['key' => 'designation', 'label' => 'Designation'], ['key' => 'branch', 'label' => 'Branch']];
        $people = fn (array $uids, array $extra = [], array $extraCols = []) => [
            'columns' => array_merge($person, $extraCols),
            'rows' => array_values(array_map(fn ($uid) => array_intersect_key($this->employeeMeta([$uid])[$uid] ?? [], array_flip(['code', 'name', 'department', 'designation', 'branch'])) + ($extra[$uid] ?? []),
                array_slice(array_values(array_filter($uids, fn ($u) => isset($this->employeeMeta($uids)[$u]))), 0, 1000))),
        ];
        $month = isset($q['month']) && preg_match('/^\d{4}-\d{2}$/', (string) $q['month']) ? (string) $q['month'] : null;
        [$from, $to] = $month ? [$month . '-01', date('Y-m-t', strtotime($month . '-01'))] : [$this->from, $this->to];

        $out = match ($metric) {
            'headcount' => $people($this->ids, [], []),
            'departmentPeople' => $people(array_keys(array_filter($this->employeeMeta($this->ids), fn ($e) => (string) ($e['departmentId'] ?? 0) === (string) ($q['department'] ?? '')
                || ($e['department'] ?? 'No department') === ($q['departmentName'] ?? null)))),
            'joiners' => (function () use ($people, $from, $to) {
                $j = DB::table('employees')->whereIn('user_id', $this->ids())->whereBetween('date_of_joining', [$from, $to])->pluck('date_of_joining', 'user_id');

                return $people(array_map('intval', array_keys($j->all())), $j->map(fn ($d) => ['joined' => substr((string) $d, 0, 10)])->all(), [['key' => 'joined', 'label' => 'Joined', 'type' => 'date']]);
            })(),
            'exits' => (function () use ($people, $from, $to) {
                $x = collect($this->exitRows($from, $to))->keyBy('employee_id');

                return $people(array_map('intval', $x->keys()->all()), $x->map(fn ($r) => ['lastDay' => substr((string) $r->last_working_day, 0, 10), 'reason' => $r->reason_category ? ucwords(str_replace('_', ' ', (string) $r->reason_category)) : null, 'type' => ucfirst((string) $r->separation_type)])->all(),
                    [['key' => 'lastDay', 'label' => 'Last working day', 'type' => 'date'], ['key' => 'type', 'label' => 'Type'], ['key' => 'reason', 'label' => 'Reason']]);
            })(),
            'presentToday' => $people($this->today()['present'], $this->today()['clockMap'], [['key' => 'clockIn', 'label' => 'Clock-in']]),
            'lateToday' => $people($this->today()['late'], $this->today()['clockMap'], [['key' => 'clockIn', 'label' => 'Clock-in']]),
            'absentToday' => $people($this->today()['missing']),
            'onLeaveToday' => $people($this->today()['leave'], $this->today()['leaveMap'], [['key' => 'leaveType', 'label' => 'Leave'], ['key' => 'until', 'label' => 'Until', 'type' => 'date']]),
            'probationDue' => $people(array_keys($this->probationDue()), array_map(fn ($d) => ['probationEnds' => $d], $this->probationDue()), [['key' => 'probationEnds', 'label' => 'Probation ends', 'type' => 'date']]),
            'docsExpiring' => (function () use ($people) {
                $docs = $this->docsExpiring();
                $rows = [];
                foreach ($docs as $d) {
                    $meta = $this->employeeMeta([(int) $d->employee_id])[(int) $d->employee_id] ?? null;
                    if ($meta) {
                        $rows[] = ['code' => $meta['code'], 'name' => $meta['name'], 'department' => $meta['department'], 'document' => $d->title ?: 'Document', 'expires' => substr((string) $d->expiry_date, 0, 10)];
                    }
                }

                return ['columns' => [['key' => 'code', 'label' => 'Employee ID'], ['key' => 'name', 'label' => 'Name'], ['key' => 'department', 'label' => 'Department'], ['key' => 'document', 'label' => 'Document'], ['key' => 'expires', 'label' => 'Expires', 'type' => 'date']], 'rows' => $rows];
            })(),
            'compliancePending', 'complianceOverdue' => [
                'columns' => [['key' => 'title', 'label' => 'Item'], ['key' => 'kind', 'label' => 'Type'], ['key' => 'period', 'label' => 'Period'], ['key' => 'due', 'label' => 'Due', 'type' => 'date'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'], ['key' => 'daysOverdue', 'label' => 'Days overdue', 'type' => 'number']],
                'rows' => DB::table('compliance_items')->where('company_id', $this->ctx->companyId)->where('status', 'pending')
                    ->when($metric === 'complianceOverdue', fn ($w) => $w->where('due_date', '<', $this->to))->orderBy('due_date')->limit(1000)->get()
                    ->map(fn ($r) => ['title' => $r->title, 'kind' => strtoupper((string) $r->kind), 'period' => $r->period, 'due' => substr((string) $r->due_date, 0, 10), 'amount' => $r->amount !== null ? (float) $r->amount : null,
                        'daysOverdue' => max(0, (int) Carbon::parse($r->due_date)->diffInDays(now()->startOfDay(), false))])->all(),
            ],
            'openJobs' => [
                'columns' => [['key' => 'title', 'label' => 'Job'], ['key' => 'department', 'label' => 'Department'], ['key' => 'openings', 'label' => 'Openings', 'type' => 'number'], ['key' => 'candidates', 'label' => 'Candidates', 'type' => 'number'], ['key' => 'published', 'label' => 'Published', 'type' => 'date']],
                'rows' => $this->openJobs()->map(fn ($j) => ['title' => $j->title, 'department' => $this->deptNames[$j->department_id] ?? null, 'openings' => (int) ($j->openings_count ?: 1),
                    'candidates' => DB::table('candidates')->where('job_id', $j->id)->whereNull('deleted_at')->count(), 'published' => $j->publish_date ? substr((string) $j->publish_date, 0, 10) : null])->all(),
            ],
            'candidates' => [
                'columns' => [['key' => 'name', 'label' => 'Candidate'], ['key' => 'job', 'label' => 'Job'], ['key' => 'status', 'label' => 'Stage'], ['key' => 'source', 'label' => 'Source'], ['key' => 'applied', 'label' => 'Applied', 'type' => 'date']],
                'rows' => DB::table('candidates as c')->leftJoin('job_postings as j', 'j.id', '=', 'c.job_id')->leftJoin('candidate_sources as s', 's.id', '=', 'c.source_id')
                    ->where(fn ($w) => $w->where('c.company_id', $this->ctx->companyId)->orWhereIn('c.created_by', $this->ctx->companyUserIds))->whereNull('c.deleted_at')
                    ->whereBetween('c.created_at', [$from, $to . ' 23:59:59'])->when(! empty($q['status']), fn ($w) => $w->where('c.status', (string) $q['status']))
                    ->orderByDesc('c.created_at')->limit(1000)->get(['c.first_name', 'c.last_name', 'j.title', 'c.status', 's.name as source', 'c.created_at'])
                    ->map(fn ($r) => ['name' => trim($r->first_name . ' ' . $r->last_name), 'job' => $r->title, 'status' => $r->status, 'source' => $r->source ?: 'Direct', 'applied' => substr((string) $r->created_at, 0, 10)])->all(),
            ],
        };

        return ['metric' => $metric, 'title' => self::DRILLS[$metric] . ($month ? ' — ' . date('M Y', strtotime($from)) : ''), 'count' => count($out['rows'])] + $out;
    }

    // ------------------------------------------------------------------ building blocks

    private function labels(): array
    {
        return array_map(fn ($m) => date('M y', strtotime($m . '-01')), $this->monthKeys);
    }

    private ?array $metaCache = null;

    /** user id => code, name, department, designation, branch, joined, gender, type */
    private function employeeMeta(array $uids): array
    {
        if ($this->metaCache === null) {
            $this->metaCache = [];
            $rows = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')
                ->leftJoin('departments as d', 'd.id', '=', 'e.department_id')->leftJoin('designations as g', 'g.id', '=', 'e.designation_id')->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
                ->whereIn('e.created_by', $this->ctx->companyUserIds)
                ->get(['e.user_id', 'e.employee_id', 'u.name', 'd.name as department', 'e.department_id', 'g.name as designation', 'b.name as branch', 'e.date_of_joining', 'e.gender', 'e.employment_type']);
            foreach ($rows as $r) {
                $this->metaCache[(int) $r->user_id] = ['code' => $r->employee_id, 'name' => $r->name, 'department' => $r->department, 'departmentId' => $r->department_id ? (int) $r->department_id : null,
                    'designation' => $r->designation, 'branch' => $r->branch, 'joined' => $r->date_of_joining ? substr((string) $r->date_of_joining, 0, 10) : null,
                    'gender' => $r->gender, 'type' => $r->employment_type];
            }
        }

        return array_intersect_key($this->metaCache, array_flip($uids));
    }

    private function headcountAt(string $date): int
    {
        return DB::table('employees')->whereIn('user_id', $this->ids())
            ->where(fn ($w) => $w->where('date_of_joining', '<=', $date)->orWhere(fn ($x) => $x->whereNull('date_of_joining')->where('created_at', '<=', $date . ' 23:59:59')))->count();
    }

    /** Exits of people in scope (whole company's separations, narrowed by the filters). */
    private function exitRows(string $from, string $to): array
    {
        if (! SchemaCache::hasTable('separation_cases')) {
            return [];
        }
        $company = DB::table('employees')->whereIn('created_by', $this->ctx->companyUserIds)
            ->when((int) ($this->filters['department'] ?? 0), fn ($q) => $q->where('department_id', (int) $this->filters['department']))
            ->when((int) ($this->filters['branch'] ?? 0), fn ($q) => $q->where('branch_id', (int) $this->filters['branch']))
            ->when(($allowed = AccessScope::allowedUserIds($this->ctx)) !== null, fn ($q) => $q->whereIn('user_id', $allowed ?: [0]))
            ->pluck('user_id');

        return DB::table('separation_cases')->whereIn('employee_id', $company)->whereNotIn('status', ['withdrawn', 'retained'])
            ->whereBetween('last_working_day', [$from, $to])->get(['employee_id', 'last_working_day', 'reason_category', 'separation_type'])->all();
    }

    private function hrNumbers(): array
    {
        $joins = array_fill_keys($this->monthKeys, 0);
        foreach (DB::table('employees')->whereIn('user_id', $this->ids())->whereBetween('date_of_joining', [$this->from, $this->to])->pluck('date_of_joining') as $d) {
            $joins[substr((string) $d, 0, 7)]++;
        }
        $exits = array_fill_keys($this->monthKeys, 0);
        foreach ($this->exitRows($this->from, $this->to) as $x) {
            $k = substr((string) $x->last_working_day, 0, 7);
            if (isset($exits[$k])) {
                $exits[$k]++;
            }
        }
        $headcount = array_map(fn ($k) => $this->headcountAt(date('Y-m-t', strtotime($k . '-01'))), $this->monthKeys);
        $months = count($this->monthKeys);
        $avg = array_sum($headcount) / max($months, 1);
        $prevExits = count($this->exitRows($this->prevFrom, $this->prevTo));
        $prevHead = max($this->headcountAt($this->prevTo), 1);

        return ['joiners' => array_values($joins), 'exits' => array_values($exits), 'headcount' => $headcount,
            'attrition' => $avg > 0 ? round(array_sum($exits) / $avg * (12 / $months) * 100, 1) : 0.0,
            'prevAttrition' => round($prevExits / $prevHead * (12 / $months) * 100, 1)];
    }

    /** Present / working days (%) from attendance records. */
    private function attendanceRate(string $from, string $to, ?array $uids = null): ?float
    {
        $r = DB::table('attendance_records')->whereIn('employee_id', $uids ?: $this->ids())->whereBetween('date', [$from, $to])
            ->selectRaw("sum(case when status in ('present','half_day','on_duty','late') or clock_in is not null then 1 else 0 end) as p,
                sum(case when status in ('holiday','weekend','leave','on_leave') then 0 else 1 end) as w")->first();

        return $r && (int) $r->w > 0 ? round(min(100, (int) $r->p / (int) $r->w * 100), 1) : null;
    }

    private ?array $todayCache = null;

    private function today(): array
    {
        if ($this->todayCache === null) {
            $today = now()->toDateString();
            $recs = DB::table('attendance_records')->whereIn('employee_id', $this->ids())->where('date', $today)->get(['employee_id', 'clock_in', 'status', 'is_late']);
            $present = [];
            $late = [];
            $clock = [];
            $clockMap = [];
            foreach ($recs as $r) {
                if ($r->clock_in || in_array($r->status, ['present', 'half_day', 'on_duty', 'late'], true)) {
                    $present[] = (int) $r->employee_id;
                    if ($r->clock_in) {
                        $clock[] = $r->clock_in;
                        $clockMap[(int) $r->employee_id] = ['clockIn' => substr((string) $r->clock_in, 0, 5)];
                    }
                }
                if ($r->is_late) {
                    $late[] = (int) $r->employee_id;
                }
            }
            $leaves = DB::table('leave_applications as l')->leftJoin('leave_types as t', 't.id', '=', 'l.leave_type_id')
                ->whereIn('l.employee_id', $this->ids())->where('l.status', 'approved')->where('l.start_date', '<=', $today)->where('l.end_date', '>=', $today)
                ->get(['l.employee_id', 't.name', 'l.end_date']);
            $leave = array_values(array_unique(array_map(fn ($l) => (int) $l->employee_id, $leaves->all())));
            $leaveMap = [];
            foreach ($leaves as $l) {
                $leaveMap[(int) $l->employee_id] = ['leaveType' => $l->name, 'until' => substr((string) $l->end_date, 0, 10)];
            }
            $present = array_values(array_unique($present));
            $this->todayCache = ['present' => $present, 'late' => array_values(array_unique($late)), 'leave' => $leave, 'leaveMap' => $leaveMap,
                'missing' => array_values(array_diff($this->ids, $present, $leave)), 'clockIns' => $clock, 'clockMap' => $clockMap];
        }

        return $this->todayCache;
    }

    private function runIds(string $from, string $to): array
    {
        return DB::table('payroll_runs')->where(fn ($q) => $q->where('company_id', $this->ctx->companyId)->orWhere(fn ($x) => $x->whereNull('company_id')->whereIn('created_by', $this->ctx->companyUserIds)))
            ->where(fn ($q) => $q->where('run_type', 'regular')->orWhereNull('run_type'))->whereNotIn('status', ['draft', 'cancelled'])
            ->whereBetween('pay_period_start', [$from, $to])->pluck('pay_period_start', 'id')->all();
    }

    private function costExpr(): string
    {
        return SchemaCache::hasColumn('payroll_entries', 'employer_cost') ? 'case when coalesce(e.employer_cost, 0) > 0 then e.employer_cost else e.gross_pay end' : 'e.gross_pay';
    }

    private function payrollTotals(string $from, string $to): array
    {
        $runs = array_keys($this->runIds($from, $to));
        $v2 = SchemaCache::hasColumn('payroll_entries', 'employer_cost');
        $s = DB::table('payroll_entries as e')->whereIn('e.payroll_run_id', $runs ?: [0])->whereIn('e.employee_id', $this->ids())
            ->selectRaw('count(*) as slips, coalesce(sum(e.gross_pay),0) as g, coalesce(sum(e.net_pay),0) as n, coalesce(sum(' . $this->costExpr() . '),0) as c'
                . ($v2 ? ', coalesce(sum(e.pf_employee + e.pf_employer_epf + e.pf_employer_eps),0) as pf, coalesce(sum(e.esic_employee + e.esic_employer),0) as esic, coalesce(sum(e.pt),0) as pt, coalesce(sum(e.tds),0) as tds' : ''))
            ->first();

        return ['gross' => round((float) $s->g, 2), 'net' => round((float) $s->n, 2), 'cost' => round((float) $s->c, 2), 'slips' => (int) $s->slips,
            'perHead' => (int) $s->slips > 0 ? round((float) $s->c / (int) $s->slips, 2) : null,
            'statutory' => $v2 ? ['PF' => round((float) $s->pf, 2), 'ESIC' => round((float) $s->esic, 2), 'PT' => round((float) $s->pt, 2), 'TDS' => round((float) $s->tds, 2)] : []];
    }

    private function payrollMonthly(): array
    {
        $out = ['gross' => array_fill_keys($this->monthKeys, 0.0), 'net' => array_fill_keys($this->monthKeys, 0.0), 'cost' => array_fill_keys($this->monthKeys, 0.0)];
        foreach ($this->runIds($this->from, $this->to) as $runId => $start) {
            $k = substr((string) $start, 0, 7);
            $s = DB::table('payroll_entries as e')->where('e.payroll_run_id', $runId)->whereIn('e.employee_id', $this->ids())
                ->selectRaw('coalesce(sum(e.gross_pay),0) as g, coalesce(sum(e.net_pay),0) as n, coalesce(sum(' . $this->costExpr() . '),0) as c')->first();
            if (isset($out['gross'][$k])) {
                $out['gross'][$k] += (float) $s->g;
                $out['net'][$k] += (float) $s->n;
                $out['cost'][$k] += (float) $s->c;
            }
        }

        return array_map(fn ($a) => array_map(fn ($v) => round($v, 2), array_values($a)), $out);
    }

    /** department name => [people, gross, cost, avg] (department as on the payslip, else the employee's). */
    private function payrollByDepartment(): array
    {
        $runs = array_keys($this->runIds($this->from, $this->to));
        $deptCol = SchemaCache::hasColumn('payroll_entries', 'department_id') ? 'coalesce(e.department_id, m.department_id)' : 'm.department_id';
        $rows = DB::table('payroll_entries as e')->leftJoin('employees as m', 'm.user_id', '=', 'e.employee_id')
            ->whereIn('e.payroll_run_id', $runs ?: [0])->whereIn('e.employee_id', $this->ids())
            ->groupByRaw($deptCol)->selectRaw("{$deptCol} as d, count(distinct e.employee_id) as p, count(*) as slips, coalesce(sum(e.gross_pay),0) as g, coalesce(sum(" . $this->costExpr() . '),0) as c')->get();
        $out = [];
        foreach ($rows as $r) {
            $name = $r->d ? ($this->deptNames[$r->d] ?? 'Department #' . $r->d) : 'No department';
            $out[$name] = ['people' => (int) $r->p, 'gross' => round((float) $r->g, 2), 'cost' => round((float) $r->c, 2), 'avg' => (int) $r->slips ? round((float) $r->g / (int) $r->slips, 2) : 0];
        }
        arsort($out);

        return $out;
    }

    private function expenseQuery(string $from, string $to)
    {
        return DB::table('trip_expenses as x')->join('expense_claims as c', 'c.id', '=', 'x.claim_id')
            ->whereIn('c.employee_id', $this->ids())->whereNotIn('c.status', ['draft', 'cancelled', 'rejected'])->whereBetween('x.expense_date', [$from, $to]);
    }

    private function expenseTotal(string $from, string $to): float
    {
        if (! SchemaCache::hasTable('trip_expenses')) {
            return 0.0;
        }

        return round((float) $this->expenseQuery($from, $to)->sum(DB::raw('coalesce(x.approved_amount, x.amount_inr, x.amount)')), 2);
    }

    private function expenseMonthly(): array
    {
        $out = array_fill_keys($this->monthKeys, 0.0);
        if (SchemaCache::hasTable('trip_expenses') && self::canRead($this->ctx, 'expenseClaims')) {
            foreach ($this->expenseQuery($this->from, $this->to)->get(['x.expense_date', DB::raw('coalesce(x.approved_amount, x.amount_inr, x.amount) as v')]) as $x) {
                $k = substr((string) $x->expense_date, 0, 7);
                if (isset($out[$k])) {
                    $out[$k] += (float) $x->v;
                }
            }
        }

        return array_values($out);
    }

    private function expenseByDepartment(): array
    {
        if (! SchemaCache::hasTable('trip_expenses') || ! self::canRead($this->ctx, 'expenseClaims')) {
            return [];
        }
        $out = [];
        foreach ($this->expenseQuery($this->from, $this->to)->leftJoin('employees as m', 'm.user_id', '=', 'c.employee_id')
            ->groupBy('m.department_id')->selectRaw('m.department_id as d, sum(coalesce(x.approved_amount, x.amount_inr, x.amount)) as v')->get() as $r) {
            $out[$r->d ? ($this->deptNames[$r->d] ?? 'Department #' . $r->d) : 'No department'] = round((float) $r->v, 2);
        }

        return $out;
    }

    private function openJobs()
    {
        return DB::table('job_postings')->where(fn ($q) => $q->where('company_id', $this->ctx->companyId)->orWhereIn('created_by', $this->ctx->companyUserIds))
            ->whereNull('deleted_at')->whereIn('status', ['Published', 'published', 'Open', 'open', 'active'])
            ->when((int) ($this->filters['department'] ?? 0), fn ($q) => $q->where('department_id', (int) $this->filters['department']))
            ->orderBy('title')->get(['id', 'title', 'department_id', 'openings_count', 'publish_date']);
    }

    private function recruitNumbers(string $from, string $to): array
    {
        $own = fn ($q, string $a = 'c') => $q->where(fn ($w) => $w->where("{$a}.company_id", $this->ctx->companyId)->orWhereIn("{$a}.created_by", $this->ctx->companyUserIds));
        $byStatus = $own(DB::table('candidates as c'))->whereNull('c.deleted_at')->whereBetween('c.created_at', [$from, $to . ' 23:59:59'])
            ->groupBy('c.status')->selectRaw('c.status, count(*) as n')->pluck('n', 'status')->map(fn ($v) => (int) $v)->all();
        // time to hire: candidate created → offer joining / start date of accepted offers in the period
        $tth = $own(DB::table('offers as o'), 'o')->join('candidates as c', 'c.id', '=', 'o.candidate_id')->whereNull('o.deleted_at')
            ->whereIn('o.status', ['accepted', 'Accepted', 'joined', 'Joined'])->whereBetween('o.updated_at', [$from, $to . ' 23:59:59'])
            ->whereRaw('coalesce(o.response_date::timestamp, o.updated_at) >= c.created_at')   // skip impossible (imported) dates
            ->selectRaw('avg(extract(epoch from (coalesce(o.response_date::timestamp, o.updated_at) - c.created_at)) / 86400) as d')->value('d');
        $offers = $own(DB::table('offers as o'), 'o')->whereNull('o.deleted_at')->whereBetween('o.created_at', [$from, $to . ' 23:59:59'])
            ->selectRaw("count(*) filter (where lower(o.status) in ('accepted','joined')) as a, count(*) filter (where lower(o.status) in ('accepted','joined','declined','rejected','expired')) as r")->first();

        return ['byStatus' => $byStatus, 'candidates' => array_sum($byStatus), 'openings' => (int) $this->openJobs()->sum(fn ($j) => max(1, (int) $j->openings_count)),
            'timeToHire' => $tth !== null ? round((float) $tth, 1) : null,
            'offerAcceptance' => $offers && (int) $offers->r > 0 ? round((int) $offers->a / (int) $offers->r * 100, 1) : null];
    }

    private function complianceCounts(): array
    {
        $base = fn () => DB::table('compliance_items')->where('company_id', $this->ctx->companyId);
        $today = $this->to;

        return [
            'overdue' => $base()->where('status', 'pending')->where('due_date', '<', $today)->count(),
            'dueSoon' => $base()->where('status', 'pending')->whereBetween('due_date', [$today, now()->addDays(7)->toDateString()])->count(),
            'done' => $base()->whereIn('status', ['paid', 'filed'])->whereBetween('due_date', [$this->from, $today])->count(),
            'amount' => round((float) $base()->where('status', 'pending')->sum('amount'), 2),
        ];
    }

    private function docsExpiring(): array
    {
        if (! SchemaCache::hasTable('employee_documents')) {
            return [];
        }

        return DB::table('employee_documents')->whereIn('employee_id', $this->ids())->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('is_current', true)->orWhereNull('is_current'))
            ->whereNotNull('expiry_date')->where('expiry_date', '<=', now()->addDays(30)->toDateString())
            ->orderBy('expiry_date')->limit(1000)->get(['employee_id', 'title', 'expiry_date'])->all();
    }

    /** user id => probation end date, for probations ending within 30 days (or overdue) and not confirmed. */
    private function probationDue(): array
    {
        return DB::table('employees')->whereIn('user_id', $this->ids())->whereNotNull('probation_end_date')
            ->where('probation_end_date', '<=', now()->addDays(30)->toDateString())
            ->where(fn ($q) => $q->whereNull('confirmation_status')->orWhereNotIn('confirmation_status', ['confirmed', 'Confirmed']))
            ->whereNull('confirmation_date')
            ->pluck('probation_end_date', 'user_id')->map(fn ($d) => substr((string) $d, 0, 10))->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all();
    }

    // ------------------------------------------------------------------ targets

    public static function targets(int $companyId): array
    {
        $raw = DB::table('settings')->where('user_id', $companyId)->where('key', 'bi_targets')->value('value');
        $t = $raw ? json_decode((string) $raw, true) : [];

        return is_array($t) ? array_intersect_key($t, self::TARGETS) : [];
    }

    public static function saveTargets(int $companyId, array $input): array
    {
        $clean = [];
        foreach (self::TARGETS as $key => $_) {
            $v = $input[$key] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            if (! is_numeric($v) || (float) $v < 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([$key => 'Enter a number of 0 or more.']);
            }
            $clean[$key] = (float) $v;
        }
        DB::table('settings')->updateOrInsert(['user_id' => $companyId, 'key' => 'bi_targets'], ['value' => json_encode($clean), 'updated_at' => now(), 'created_at' => now()]);

        return $clean;
    }

    // ------------------------------------------------------------------ Power BI / Excel datasets

    public const DATASETS = [
        'employees' => ['Employees', 'employees'], 'headcount' => ['Monthly headcount, joiners & exits', 'employees'],
        'attendance' => ['Daily attendance (last 90 days)', 'attendance'], 'leave' => ['Approved leave', 'leave'],
        'payroll' => ['Payroll by employee & month', 'payrollRuns'], 'recruitment' => ['Candidates', 'recruitment'],
        'expenses' => ['Expense lines', 'expenseClaims'], 'compliance' => ['Statutory calendar', 'complianceItems'],
    ];

    /**
     * Flat rows for one dataset, company-wide (the feed belongs to the company account).
     * Personal identifiers (PAN, Aadhaar, bank, phone, address) are never included.
     */
    public static function dataset(int $companyId, string $name): array
    {
        $owner = \App\Models\User::find($companyId);
        $ctx = new ApiContext($owner);
        if (! isset(self::DATASETS[$name]) || ! Billing::planAllows($companyId, self::DATASETS[$name][1])) {
            throw new HttpException(404, 'Unknown dataset.');
        }
        $bi = new self($ctx, ['months' => 12]);
        $ids = $bi->ids();
        $meta = $bi->employeeMeta($ids);
        $who = fn ($uid) => ['employee_id' => $meta[$uid]['code'] ?? null, 'employee_name' => $meta[$uid]['name'] ?? null, 'department' => $meta[$uid]['department'] ?? null];
        $from = now()->subMonthsNoOverflow(12)->startOfMonth()->toDateString();

        return match ($name) {
            'employees' => array_values(array_map(fn ($uid, $e) => ['employee_id' => $e['code'], 'employee_name' => $e['name'], 'department' => $e['department'], 'designation' => $e['designation'],
                'branch' => $e['branch'], 'date_of_joining' => $e['joined'], 'gender' => $e['gender'], 'employment_type' => $e['type']], array_keys($meta), $meta)),
            'headcount' => (function () use ($bi) {
                $h = $bi->hrNumbers();

                return array_map(fn ($i, $k) => ['month' => $k, 'headcount' => $h['headcount'][$i], 'joiners' => $h['joiners'][$i], 'exits' => $h['exits'][$i]], array_keys($bi->monthKeys), $bi->monthKeys);
            })(),
            'attendance' => DB::table('attendance_records')->whereIn('employee_id', $ids ?: [0])->where('date', '>=', now()->subDays(90)->toDateString())->orderBy('date')
                ->get(['employee_id', 'date', 'status', 'clock_in', 'clock_out', 'total_hours', 'is_late'])
                ->map(fn ($r) => $who((int) $r->employee_id) + ['date' => substr((string) $r->date, 0, 10), 'status' => $r->status, 'clock_in' => $r->clock_in, 'clock_out' => $r->clock_out,
                    'hours' => $r->total_hours !== null ? (float) $r->total_hours : null, 'late' => (bool) $r->is_late])->all(),
            'leave' => DB::table('leave_applications as l')->leftJoin('leave_types as t', 't.id', '=', 'l.leave_type_id')->whereIn('l.employee_id', $ids ?: [0])
                ->where('l.status', 'approved')->where('l.start_date', '>=', $from)->orderBy('l.start_date')->get(['l.employee_id', 't.name', 'l.start_date', 'l.end_date', 'l.total_days'])
                ->map(fn ($r) => $who((int) $r->employee_id) + ['leave_type' => $r->name, 'start_date' => substr((string) $r->start_date, 0, 10), 'end_date' => substr((string) $r->end_date, 0, 10), 'days' => (float) $r->total_days])->all(),
            'payroll' => DB::table('payroll_entries as e')->join('payroll_runs as r', 'r.id', '=', 'e.payroll_run_id')
                ->whereIn('e.payroll_run_id', array_keys($bi->runIds($from, now()->toDateString())) ?: [0])->whereIn('e.employee_id', $ids ?: [0])->orderBy('r.pay_period_start')
                ->get(['e.employee_id', 'r.pay_period_start', 'e.gross_pay', 'e.net_pay', 'e.total_deductions', DB::raw($bi->costExpr() . ' as cost')])
                ->map(fn ($r) => $who((int) $r->employee_id) + ['month' => substr((string) $r->pay_period_start, 0, 7), 'gross' => (float) $r->gross_pay, 'net' => (float) $r->net_pay,
                    'deductions' => (float) $r->total_deductions, 'employer_cost' => (float) $r->cost])->all(),
            'recruitment' => DB::table('candidates as c')->leftJoin('job_postings as j', 'j.id', '=', 'c.job_id')->leftJoin('candidate_sources as s', 's.id', '=', 'c.source_id')
                ->where(fn ($w) => $w->where('c.company_id', $companyId)->orWhereIn('c.created_by', $ctx->companyUserIds))->whereNull('c.deleted_at')->where('c.created_at', '>=', $from)
                ->get(['j.title', 'c.status', 's.name as source', 'c.created_at', 'c.experience_years'])
                ->map(fn ($r) => ['job' => $r->title, 'stage' => $r->status, 'source' => $r->source ?: 'Direct', 'applied_on' => substr((string) $r->created_at, 0, 10), 'experience_years' => $r->experience_years !== null ? (float) $r->experience_years : null])->all(),
            'expenses' => SchemaCache::hasTable('trip_expenses') ? DB::table('trip_expenses as x')->join('expense_claims as c', 'c.id', '=', 'x.claim_id')->leftJoin('expense_categories as k', 'k.id', '=', 'x.category_id')
                ->whereIn('c.employee_id', $ids ?: [0])->whereNotIn('c.status', ['draft', 'cancelled', 'rejected'])->where('x.expense_date', '>=', $from)
                ->get(['c.employee_id', 'x.expense_date', 'k.name', 'c.status', DB::raw('coalesce(x.approved_amount, x.amount_inr, x.amount) as v')])
                ->map(fn ($r) => $who((int) $r->employee_id) + ['date' => substr((string) $r->expense_date, 0, 10), 'category' => $r->name ?: 'Other', 'claim_status' => $r->status, 'amount' => round((float) $r->v, 2)])->all() : [],
            'compliance' => DB::table('compliance_items')->where('company_id', $companyId)->where('due_date', '>=', $from)->orderBy('due_date')
                ->get(['kind', 'title', 'period', 'due_date', 'amount', 'status', 'paid_on'])
                ->map(fn ($r) => ['type' => strtoupper((string) $r->kind), 'item' => $r->title, 'period' => $r->period, 'due_date' => substr((string) $r->due_date, 0, 10), 'amount' => $r->amount !== null ? (float) $r->amount : null, 'status' => $r->status, 'paid_on' => $r->paid_on ? substr((string) $r->paid_on, 0, 10) : null])->all(),
        };
    }
}
