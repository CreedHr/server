<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 2, row 141 — employee-wise audit trail of requests.
 *
 * One history across the five request types (leave, attendance regularisation, on duty, WFH,
 * comp off): submission, edits (audit log), approval / rejection with approver and remarks, and
 * cancellation. Filterable by employee, date range, request type and status; exportable as CSV.
 *
 * Also keeps cancelled requests: `apply()` adds a "Cancel request" action to the five modules and
 * turns an employee's delete of their own pending request into a cancellation, so nothing an
 * employee submitted disappears from the history.
 */
class RequestHistory
{
    /** type key => table, module key (audit log), label, period columns */
    public const TYPES = [
        'leave' => ['table' => 'leave_applications', 'module' => 'leave', 'label' => 'Leave', 'from' => 'start_date', 'to' => 'end_date'],
        'regularization' => ['table' => 'attendance_regularizations', 'module' => 'attendanceRegularizations', 'label' => 'Attendance regularisation', 'from' => 'date', 'to' => 'date'],
        'onDuty' => ['table' => 'on_duty_requests', 'module' => 'onDuty', 'label' => 'On duty (OD)', 'from' => 'start_date', 'to' => 'end_date'],
        'wfh' => ['table' => 'wfh_application', 'module' => 'wfh', 'label' => 'Work from home', 'from' => 'start_date', 'to' => 'end_date'],
        'compOff' => ['table' => 'comp_off_requests', 'module' => 'compOffs', 'label' => 'Comp off', 'from' => 'worked_date', 'to' => 'worked_date'],
    ];

    public const STATUSES = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'lapsed' => 'Lapsed'];

    /** staff permissions that open the report (limited to the role's access scope) */
    public const STAFF_PERMISSIONS = ['view-audit-logs', 'approve-leave-applications', 'approve-attendance-regularizations', 'approve-wfh-applications'];

    /** export safety cap */
    private const EXPORT_LIMIT = 50000;

    public static function ready(): bool
    {
        return SchemaCache::hasColumn('leave_applications', 'cancelled_at');
    }

    // ------------------------------------------------------------------ module overlay (cancel)

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        foreach (self::TYPES as $type) {
            $key = $type['module'];
            if (! isset($defs[$key])) {
                continue;
            }
            $table = $type['table'];
            // explicit status lists (On duty, Comp off) learn the new value; the others read the DB constraint
            if (is_array($defs[$key]['status']['values'] ?? null) && ! in_array('cancelled', $defs[$key]['status']['values'], true)) {
                $defs[$key]['status']['values'][] = 'cancelled';
            }
            $defs[$key]['fields'] += [
                'cancelledOn' => F::expr('t.cancelled_at', 'datetime'),
                'cancelReason' => F::expr('t.cancel_reason'),
            ];
            $defs[$key]['rowActions'] = ($defs[$key]['rowActions'] ?? []) + [
                'cancel' => [
                    'label' => 'Cancel request', 'icon' => 'x', 'tone' => 'danger',
                    'fields' => [F::field('reason', 'Reason for cancelling', 'textarea')],
                    'visible' => fn (array $r) => ($r['status'] ?? '') === 'Pending',
                    'handle' => function (int $id, array $input) use ($table) {
                        self::cancel($table, $id, (string) ($input['reason'] ?? ''));

                        return 'Request cancelled — it stays in the request history';
                    },
                ],
            ];
            // an employee "deleting" their own pending request cancels it instead
            $defs[$key]['cancelOnDelete'] = fn (int $id) => self::cancel($table, $id, 'Withdrawn by the employee');
        }

        return $defs;
    }

    public static function cancel(string $table, int $id, string $reason): void
    {
        $row = DB::table($table)->where('id', $id)->first(['status']);
        if (! $row) {
            throw new HttpException(404, 'Request not found.');
        }
        if (strtolower((string) $row->status) !== 'pending') {
            throw ValidationException::withMessages(['_' => "This request is already {$row->status} and can no longer be cancelled."]);
        }
        $reason = trim($reason);
        DB::table($table)->where('id', $id)->update([
            'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => auth()->id(),
            'cancel_reason' => $reason === '' ? null : mb_substr($reason, 0, 1000), 'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------ access

    /** 'company' (everyone), 'scope' (staff access scope) or 'self'; throws when not allowed */
    public static function access(ApiContext $ctx): string
    {
        if ($ctx->isSuperAdmin() || $ctx->companyId === null) {
            throw new HttpException(403, 'The request history belongs to a company account.');
        }
        if (! Features::groupEnabled($ctx->companyId, 'attendance')) {
            throw new HttpException(403, 'Attendance & Leave is switched off for this company.');
        }
        if ($ctx->tier === 'company') {
            return 'company';
        }
        if ($ctx->isStaff()) {
            if (! $ctx->can(self::STAFF_PERMISSIONS)) {
                throw new HttpException(403, 'You are not allowed to view the request history.');
            }

            return 'scope';
        }

        return 'self';
    }

    public static function pageAllowed(ApiContext $ctx): bool
    {
        try {
            self::access($ctx);

            return true;
        } catch (HttpException) {
            return false;
        }
    }

    /** @return int[] users.id values whose requests the caller may see */
    public static function visibleUserIds(ApiContext $ctx, string $access): array
    {
        if ($access === 'self') {
            return [(int) $ctx->user->id];
        }
        $ids = array_map('intval', array_merge([(int) $ctx->companyId], DB::table('users')->where('created_by', $ctx->companyId)->pluck('id')->all()));
        if ($access === 'scope') {
            $allowed = AccessScope::allowedUserIds($ctx);
            if ($allowed !== null) {
                $ids = array_values(array_intersect($ids, array_map('intval', $allowed)));
            }
        }

        return $ids;
    }

    // ------------------------------------------------------------------ report

    /**
     * @param  array{employee?:mixed,type?:mixed,status?:mixed,from?:mixed,to?:mixed,dateBasis?:mixed}  $filters
     * @return array<int, array<string, mixed>> newest submission first
     */
    public static function rows(ApiContext $ctx, array $filters, ?int $limit = null): array
    {
        $access = self::access($ctx);
        $users = self::visibleUserIds($ctx, $access);
        $employee = isset($filters['employee']) && ctype_digit((string) $filters['employee']) ? (int) $filters['employee'] : null;
        if ($employee !== null) {
            $users = in_array($employee, $users, true) ? [$employee] : [];
        }
        $types = self::pick($filters['type'] ?? null, array_keys(self::TYPES));
        $statuses = self::pick($filters['status'] ?? null, array_keys(self::STATUSES));
        $from = self::date($filters['from'] ?? null, 'from');
        $to = self::date($filters['to'] ?? null, 'to');
        if ($from && $to && $to < $from) {
            throw ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
        }
        $basis = ($filters['dateBasis'] ?? 'submitted') === 'period' ? 'period' : 'submitted';
        if (! $users) {
            return [];
        }

        $out = [];
        foreach ($types as $typeKey) {
            $type = self::TYPES[$typeKey];
            $q = DB::table($type['table'] . ' as t')->whereIn('t.employee_id', $users);
            if ($statuses) {
                $q->whereIn('t.status', $statuses);
            }
            if ($basis === 'submitted') {
                $from && $q->where('t.created_at', '>=', $from . ' 00:00:00');
                $to && $q->where('t.created_at', '<=', $to . ' 23:59:59');
            } else {
                $from && $q->where('t.' . $type['to'], '>=', $from);
                $to && $q->where('t.' . $type['from'], '<=', $to);
            }
            if ($typeKey === 'leave') {
                $q->leftJoin('leave_types as lt', 'lt.id', '=', 't.leave_type_id')->addSelect('lt.name as leave_type');
            }
            foreach ($q->addSelect('t.*')->orderByDesc('t.created_at')->limit(self::EXPORT_LIMIT)->get() as $r) {
                $out[] = self::shape($typeKey, $r);
            }
        }
        usort($out, fn ($a, $b) => [$b['submittedAt'], $b['id']] <=> [$a['submittedAt'], $a['id']]);
        if ($limit !== null) {
            $out = array_slice($out, 0, $limit);
        }

        return self::names($out);
    }

    /** list page: rows + totals per status / type for the same filters (status filter ignored) */
    public static function page(ApiContext $ctx, array $filters, int $page, int $pageSize): array
    {
        $all = self::rows($ctx, $filters);
        $byStatus = $byType = [];
        foreach (self::rows($ctx, array_diff_key($filters, ['status' => 1])) as $r) {
            $byStatus[$r['status']] = ($byStatus[$r['status']] ?? 0) + 1;
        }
        foreach ($all as $r) {
            $byType[$r['type']] = ($byType[$r['type']] ?? 0) + 1;
        }
        $access = self::access($ctx);

        return [
            'items' => array_slice($all, ($page - 1) * $pageSize, $pageSize),
            'total' => count($all), 'page' => $page, 'pageSize' => $pageSize,
            'byStatus' => $byStatus, 'byType' => $byType,
            'scope' => $access,
            'types' => array_map(fn ($k) => ['value' => $k, 'label' => self::TYPES[$k]['label']], array_keys(self::TYPES)),
            'statuses' => array_map(fn ($k) => ['value' => $k, 'label' => self::STATUSES[$k]], array_keys(self::STATUSES)),
            'employees' => $access === 'self' ? [] : self::employeeOptions(self::visibleUserIds($ctx, $access)),
        ];
    }

    /** one request with its full timeline */
    public static function detail(ApiContext $ctx, string $typeKey, int $id): array
    {
        $type = self::TYPES[$typeKey] ?? throw new HttpException(404, 'Unknown request type.');
        $users = self::visibleUserIds($ctx, self::access($ctx));
        $q = DB::table($type['table'] . ' as t')->where('t.id', $id)->whereIn('t.employee_id', $users ?: [0]);
        if ($typeKey === 'leave') {
            $q->leftJoin('leave_types as lt', 'lt.id', '=', 't.leave_type_id')->addSelect('lt.name as leave_type');
        }
        $r = $q->addSelect('t.*')->first();
        if (! $r) {
            throw new HttpException(404, 'Request not found.');
        }
        $row = self::names([self::shape($typeKey, $r)])[0];
        $timeline = self::timelines([$row], (int) $ctx->companyId)[$row['key']] ?? [];

        return ['item' => $row, 'timeline' => $timeline];
    }

    /** CSV of every matching request, with the status history in one column */
    public static function csv(ApiContext $ctx, array $filters): string
    {
        $rows = self::rows($ctx, $filters, self::EXPORT_LIMIT);
        $timelines = self::timelines($rows, (int) $ctx->companyId);
        $out = [[
            'Request type', 'Request no.', 'Employee', 'Employee ID', 'Department', 'From', 'To', 'Days', 'Details', 'Reason',
            'Status', 'Submitted on', 'Submitted by', 'Approved / rejected on', 'Approved / rejected by', 'Approver remarks',
            'Cancelled on', 'Cancelled by', 'Cancellation reason', 'Status history',
        ]];
        foreach ($rows as $r) {
            $history = implode(' | ', array_map(
                fn ($e) => trim("{$e['at']} {$e['label']}" . ($e['by'] ? " by {$e['by']}" : '') . ($e['note'] ? " — {$e['note']}" : '')),
                $timelines[$r['key']] ?? []
            ));
            $out[] = [
                $r['typeLabel'], $r['id'], $r['employee']['name'], $r['employee']['code'], $r['employee']['department'],
                $r['from'], $r['to'], $r['days'], $r['detail'], $r['reason'],
                $r['statusLabel'], $r['submittedAt'], $r['submittedBy'], $r['decidedAt'], $r['decidedBy'], $r['remarks'],
                $r['cancelledAt'], $r['cancelledBy'], $r['cancelReason'], $history,
            ];
        }
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF"); // BOM: Excel opens UTF-8 names correctly
        foreach ($out as $line) {
            // formula injection guard: values starting with = + - @ are prefixed
            fputcsv($fh, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $line));
        }
        rewind($fh);

        return (string) stream_get_contents($fh);
    }

    // ------------------------------------------------------------------ helpers

    private static function shape(string $typeKey, object $r): array
    {
        $type = self::TYPES[$typeKey];
        $from = self::day($r->{$type['from']} ?? null);
        $to = self::day($r->{$type['to']} ?? null);
        $status = strtolower((string) $r->status);
        [$days, $detail, $reason] = match ($typeKey) {
            'leave' => [
                $r->total_days !== null ? (float) $r->total_days : null,
                trim(($r->leave_type ?? 'Leave') . (in_array($r->day_type ?? null, [null, '', 'full', 'full_day'], true) ? '' : ' (' . str_replace('_', ' ', $r->day_type) . ')')),
                $r->reason,
            ],
            'regularization' => [
                null,
                'Requested ' . (self::hm($r->requested_clock_in) ?? '—') . ' – ' . (self::hm($r->requested_clock_out) ?? '—')
                    . ($r->original_clock_in || $r->original_clock_out ? ' (was ' . (self::hm($r->original_clock_in) ?? '—') . ' – ' . (self::hm($r->original_clock_out) ?? '—') . ')' : ''),
                $r->reason,
            ],
            'onDuty' => [
                $from && $to ? (float) ((strtotime($to) - strtotime($from)) / 86400 + 1) : null,
                $r->location ? 'At ' . $r->location : null,
                $r->purpose,
            ],
            'wfh' => [$r->total_days !== null ? (float) $r->total_days : null, null, $r->reason],
            'compOff' => [$r->days !== null ? (float) $r->days : null, $r->expires_on ? 'Expires ' . self::day($r->expires_on) : null, $r->reason],
        };
        $decided = in_array($status, ['approved', 'rejected'], true);

        return [
            'key' => "{$typeKey}-{$r->id}", 'type' => $typeKey, 'typeLabel' => $type['label'], 'module' => $type['module'], 'id' => (int) $r->id,
            'employeeId' => (int) $r->employee_id, 'employee' => null,
            'from' => $from, 'to' => $to, 'days' => $days, 'detail' => $detail, 'reason' => $reason,
            'status' => $status, 'statusLabel' => self::STATUSES[$status] ?? ucfirst($status),
            'submittedAt' => self::ts($r->created_at), '_submittedBy' => $r->created_by ? (int) $r->created_by : null, 'submittedBy' => null,
            'decidedAt' => $decided ? self::ts($r->approved_at) : null, '_decidedBy' => $decided && $r->approved_by ? (int) $r->approved_by : null, 'decidedBy' => null,
            'remarks' => $r->manager_comments,
            'cancelledAt' => self::ts($r->cancelled_at ?? null), '_cancelledBy' => isset($r->cancelled_by) ? (int) $r->cancelled_by : null, 'cancelledBy' => null,
            'cancelReason' => $r->cancel_reason ?? null,
            'expiresOn' => $typeKey === 'compOff' ? self::day($r->expires_on) : null,
        ];
    }

    /** fill employee / submitter / approver / canceller names in one go */
    private static function names(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            array_push($ids, $r['employeeId'], $r['_submittedBy'], $r['_decidedBy'], $r['_cancelledBy']);
        }
        $ids = array_values(array_unique(array_filter($ids)));
        $people = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $list = DB::table('users as u')->leftJoin('employees as e', 'e.user_id', '=', 'u.id')->leftJoin('departments as d', 'd.id', '=', 'e.department_id')
                ->whereIn('u.id', $chunk)->get(['u.id', 'u.name', 'e.employee_id as code', 'd.name as department']);
            foreach ($list as $p) {
                $people[(int) $p->id] = $p;
            }
        }
        $name = fn (?int $id) => $id ? ($people[$id]->name ?? 'Removed user') : null;
        foreach ($rows as &$r) {
            $p = $people[$r['employeeId']] ?? null;
            $r['employee'] = ['id' => $r['employeeId'], 'name' => $p->name ?? 'Removed user', 'code' => $p->code ?? null, 'department' => $p->department ?? null];
            $r['submittedBy'] = $name($r['_submittedBy']);
            $r['decidedBy'] = $name($r['_decidedBy']);
            $r['cancelledBy'] = $name($r['_cancelledBy']);
            unset($r['_submittedBy'], $r['_decidedBy'], $r['_cancelledBy']);
        }

        return $rows;
    }

    /**
     * Status history per request: submitted, edits (from the audit log), decision, cancellation, lapse.
     *
     * @return array<string, array<int, array{at:?string,event:string,label:string,by:?string,note:?string,changes:?array}>>
     */
    private static function timelines(array $rows, int $companyId): array
    {
        $edits = [];
        if (AuditLog::ready() && $rows) {
            $byModule = [];
            foreach ($rows as $r) {
                $byModule[$r['module']][] = (string) $r['id'];
            }
            foreach ($byModule as $module => $ids) {
                foreach (array_chunk($ids, 1000) as $chunk) {
                    $logs = DB::table('audit_logs')->where('company_id', $companyId)->where('module', $module)->where('event', 'updated')
                        ->whereIn('record_id', $chunk)->orderBy('created_at')->get(['record_id', 'created_at', 'user_name', 'changes']);
                    foreach ($logs as $l) {
                        $edits[$module . '#' . $l->record_id][] = $l;
                    }
                }
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $events = [['at' => $r['submittedAt'], 'event' => 'submitted', 'label' => 'Submitted',
                'by' => $r['submittedBy'], 'note' => $r['submittedBy'] && $r['submittedBy'] !== $r['employee']['name'] ? 'on behalf of ' . $r['employee']['name'] : null, 'changes' => null]];
            foreach ($edits[$r['module'] . '#' . $r['id']] ?? [] as $l) {
                $changes = json_decode((string) $l->changes, true) ?: null;
                $events[] = ['at' => self::ts($l->created_at), 'event' => 'edited', 'label' => 'Edited', 'by' => $l->user_name,
                    'note' => $changes ? implode(', ', array_keys($changes)) : null, 'changes' => $changes];
            }
            if ($r['decidedAt']) {
                $events[] = ['at' => $r['decidedAt'], 'event' => $r['status'], 'label' => $r['statusLabel'], 'by' => $r['decidedBy'], 'note' => $r['remarks'], 'changes' => null];
            }
            if ($r['status'] === 'cancelled' || $r['cancelledAt']) {
                $events[] = ['at' => $r['cancelledAt'], 'event' => 'cancelled', 'label' => 'Cancelled', 'by' => $r['cancelledBy'], 'note' => $r['cancelReason'], 'changes' => null];
            }
            if ($r['status'] === 'lapsed') {
                $events[] = ['at' => $r['expiresOn'], 'event' => 'lapsed', 'label' => 'Lapsed (not used before expiry)', 'by' => null, 'note' => null, 'changes' => null];
            }
            if ($r['status'] === 'pending') {
                $events[] = ['at' => null, 'event' => 'pending', 'label' => 'Waiting for approval', 'by' => null, 'note' => null, 'changes' => null];
            }
            $out[$r['key']] = $events;
        }

        return $out;
    }

    /** @return array<int, array{id:int,name:string,code:?string}> */
    private static function employeeOptions(array $userIds): array
    {
        if (! $userIds) {
            return [];
        }

        return DB::table('users as u')->join('employees as e', 'e.user_id', '=', 'u.id')->whereIn('u.id', $userIds)
            ->orderBy('u.name')->get(['u.id', 'u.name', 'e.employee_id as code'])
            ->map(fn ($p) => ['id' => (int) $p->id, 'name' => $p->name, 'code' => $p->code])->all();
    }

    /** @return string[] valid values out of a string / comma list / array; [] = all */
    private static function pick(mixed $value, array $allowed): array
    {
        if ($value === null || $value === '' || $value === []) {
            return $allowed === array_keys(self::STATUSES) ? [] : $allowed;
        }
        $list = is_array($value) ? $value : explode(',', (string) $value);
        $list = array_values(array_intersect($allowed, array_map('trim', array_map('strval', $list))));
        if (! $list) {
            throw ValidationException::withMessages(['_' => 'Unknown filter value.']);
        }

        return $list;
    }

    private static function date(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = (string) $value;
        $d = \DateTime::createFromFormat('!Y-m-d', $value);
        if (! $d || $d->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([$field => 'Use a date like 2026-12-31.']);
        }

        return $value;
    }

    private static function ts(mixed $v): ?string
    {
        return $v ? substr((string) $v, 0, 16) : null;
    }

    private static function day(mixed $v): ?string
    {
        return $v ? substr((string) $v, 0, 10) : null;
    }

    private static function hm(mixed $v): ?string
    {
        return $v ? substr((string) $v, 0, 5) : null;
    }
}
