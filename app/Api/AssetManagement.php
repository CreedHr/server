<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Asset Management (applied after Performance; skipped until its migration has run).
 *
 *   assets               master with location (branch / department / cost centre), warranty, AMC, insurance and compliance
 *                        expiry, next service, live depreciation (straight line / WDV), disposal; actions: assign (due date),
 *                        return (damage report when damaged), transfer, relocate, verify, report damage, acknowledge, dispose
 *   assetRequests        employee requests a type → reporting manager approves → admin fulfils with an available asset
 *   assetDamages         assessment, responsibility, payroll recovery or waiver, repair / write-off
 *   assetTransfers, assetVerifications   history
 *   dashboard / reports / alerts         due returns, expiries, service due, unverified assets, compliance reports
 */
class AssetManagement
{
    public const STATUSES = ['available', 'assigned', 'under_maintenance', 'damaged', 'lost', 'disposed'];

    public const BOOK_VALUE = "case when t.purchase_cost is null then null
        when t.purchase_date is null or coalesce(t.useful_life_years, 0) <= 0 then t.purchase_cost
        when t.depreciation_method = 'wdv' and coalesce(t.salvage_value, 0) > 0 and t.purchase_cost > 0 then round(t.purchase_cost * power(power(t.salvage_value / t.purchase_cost, 1.0 / t.useful_life_years),
            least((current_date - t.purchase_date) / 365.25, t.useful_life_years)), 2)
        else round(greatest(coalesce(t.salvage_value, 0), t.purchase_cost - (t.purchase_cost - coalesce(t.salvage_value, 0)) * least((current_date - t.purchase_date) / 365.25, t.useful_life_years) / t.useful_life_years), 2) end";

    public static function ready(): bool
    {
        return SchemaCache::hasTable('asset_requests') && SchemaCache::hasColumn('assets', 'depreciation_method');
    }

    private static function admin(ModuleEngine $e): bool
    {
        return ! $e->ctx->support && ($e->ctx->tier === 'company' || ($e->ctx->isStaff() && $e->ctx->can(['assign-assets'])));
    }

    private static function openAssignment(int $assetId): ?object
    {
        return DB::table('asset_assignments')->where('asset_id', $assetId)->whereNull('checkin_date')->orderByDesc('id')->first();
    }

    private static function notify(int $userId, string $event, array $vars): void
    {
        try {
            app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser($userId, $event, $vars + ['url' => url('/assets')], ['email']);
        } catch (\Throwable $err) {
            report($err);
        }
    }

    private static function date(?string $value, string $key, bool $required = true): ?string
    {
        $value = trim((string) $value);
        if ($value === '' && ! $required) {
            return null;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || ! strtotime($value)) {
            throw ValidationException::withMessages([$key => 'Pick a valid date.']);
        }

        return $value;
    }

    /** Allocate an available asset to an employee (shared by assign and request fulfilment). */
    public static function allocate(int $assetId, int $employeeId, string $date, ?string $due, string $condition, ?string $notes, ModuleEngine $e, ?int $requestId = null): void
    {
        $asset = DB::table('assets')->find($assetId);
        if ($asset->status !== 'available') {
            throw ValidationException::withMessages(['asset' => "{$asset->name} is not available (" . str_replace('_', ' ', $asset->status) . ').']);
        }
        if ($due && $due < $date) {
            throw ValidationException::withMessages(['expectedReturn' => 'The return date comes after the checkout date.']);
        }
        if (! DB::table('employees')->where('user_id', $employeeId)->whereIn('created_by', $e->ctx->companyUserIds)->exists()) {
            throw ValidationException::withMessages(['employee' => 'Pick an employee of this company.']);
        }
        DB::table('asset_assignments')->insert(['asset_id' => $assetId, 'employee_id' => $employeeId, 'checkout_date' => $date, 'expected_return_date' => $due,
            'checkout_condition' => strtolower($condition), 'notes' => $notes, 'assigned_by' => $e->ctx->user->id, 'request_id' => $requestId,
            'company_id' => $e->ctx->companyId, 'is_acknowledged' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('assets')->where('id', $assetId)->update(['status' => 'assigned', 'updated_at' => now()]);
        self::notify($employeeId, 'asset.assigned', ['asset' => $asset->name, 'serial' => (string) $asset->serial_number, 'due' => $due ? date('d M Y', strtotime($due)) : '']);
    }

    // ================================================================== apply

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $defs['assets'] = self::assetsDef($defs['assets']);
        $defs['assetRequests'] = self::requestsDef();
        $defs['assetDamages'] = self::damagesDef();
        $defs['assetTransfers'] = self::historyDef('Asset Transfers', 'asset_transfers', [
            'asset' => F::ref('assets', 'asset_id', 'r.name', false),
            'from' => F::expr("coalesce((select u.name from users u where u.id = t.from_employee_id), (select b.name from branches b where b.id = t.from_branch_id), t.from_location)"),
            'to' => F::expr("coalesce((select u.name from users u where u.id = t.to_employee_id), (select b.name from branches b where b.id = t.to_branch_id), t.to_location)"),
            'date' => F::date('transfer_date'), 'reason' => F::col('reason'),
            'by' => F::expr('(select u.name from users u where u.id = t.created_by)'),
        ]);
        $defs['assetVerifications'] = self::historyDef('Asset Verifications', 'asset_verifications', [
            'asset' => F::ref('assets', 'asset_id', 'r.name', false), 'date' => F::date('verified_on'),
            'result' => F::expr('initcap(t.result)'), 'location' => F::col('location'), 'note' => F::col('note'),
            'by' => F::expr('(select u.name from users u where u.id = t.created_by)'),
        ]);
        if (isset($defs['assetDepreciation'])) {
            $defs['assetDepreciation']['fields']['liveBookValue'] = F::expr('(select ' . str_replace('t.', 'a.', self::BOOK_VALUE) . ' from assets a where a.id = t.asset_id)', 'number');
        }

        return $defs;
    }

    private static function historyDef(string $title, string $table, array $fields): array
    {
        return [
            'title' => $title, 'table' => $table, 'employee' => 'hidden', 'actions' => ['read'],
            'scope' => function ($q, ModuleEngine $e) use ($table) {
                $e->applyTenantScope($q, $table, 't');
            },
            'fields' => $fields,
            'status' => F::statusConst('Recorded'),
        ];
    }

    // ================================================================== assets

    private static function assetsDef(array $def): array
    {
        $def['fields'] += [
            'code' => F::col('asset_code'),
            'branch' => F::ref('branches', 'branch_id', 'r.name', false),
            'department' => F::ref('departments', 'department_id', 'r.name', false),
            'costCenter' => F::ref('cost_centers', 'cost_center_id', 'r.name', false),
            'location' => F::col('location'),
            'condition' => F::col('condition', null, ['values' => ['new', 'good', 'fair', 'poor', 'damaged']]),
            'purchaseDate' => F::date('purchase_date'),
            'invoiceNumber' => F::col('invoice_number'),
            'supplier' => F::col('supplier'),
            'warrantyExpiry' => F::date('warranty_expiry_date'),
            'amcExpiry' => F::date('amc_expiry_date'),
            'insuranceExpiry' => F::date('insurance_expiry_date'),
            'complianceExpiry' => F::date('compliance_expiry_date'),
            'complianceNote' => F::col('compliance_note'),
            'nextService' => F::date('next_service_date'),
            'depreciationMethod' => F::col('depreciation_method', null, ['values' => ['straight_line', 'wdv']]),
            'usefulLife' => F::col('useful_life_years', 'int'),
            'salvageValue' => F::num('salvage_value'),
            'bookValue' => F::expr(self::BOOK_VALUE, 'number'),
            'dueBack' => F::expr('(select a.expected_return_date from asset_assignments a where a.asset_id = t.id and a.checkin_date is null order by a.id desc limit 1)', 'date'),
            'acknowledged' => F::expr("(select case when a.is_acknowledged then 'Yes' else 'No' end from asset_assignments a where a.asset_id = t.id and a.checkin_date is null order by a.id desc limit 1)"),
            'alerts' => F::expr("nullif(concat_ws('; ',
                case when exists (select 1 from asset_assignments a where a.asset_id = t.id and a.checkin_date is null and a.expected_return_date < current_date) then 'Return overdue' end,
                case when t.warranty_expiry_date between current_date and current_date + 30 then 'Warranty expiring' when t.warranty_expiry_date < current_date and t.status <> 'disposed' then null end,
                case when t.amc_expiry_date < current_date + 30 and t.status <> 'disposed' then case when t.amc_expiry_date < current_date then 'AMC expired' else 'AMC expiring' end end,
                case when t.insurance_expiry_date < current_date + 30 and t.status <> 'disposed' then case when t.insurance_expiry_date < current_date then 'Insurance expired' else 'Insurance expiring' end end,
                case when t.compliance_expiry_date < current_date + 30 and t.status <> 'disposed' then case when t.compliance_expiry_date < current_date then 'Compliance expired' else 'Compliance due' end end,
                case when t.next_service_date <= current_date + 7 and t.status <> 'disposed' then 'Service due' end), '')"),
            'lastVerified' => F::date('last_verified_at'),
            'disposal' => F::expr("nullif(concat_ws(' · ', initcap(t.disposal_method), to_char(t.disposal_date, 'DD Mon YYYY'), case when t.disposal_value is not null then '₹' || t.disposal_value end), '')"),
            'description' => F::col('description'),
        ];
        $def['status'] = F::statusCol('status', self::STATUSES);
        $def['statusLocked'] = true;
        $def['formConfig'] = ['labels' => ['asset' => 'Asset', 'type' => 'Type', 'serial' => 'Serial number', 'location' => 'Location', 'description' => 'Description'],
            'locked' => ['asset', 'type']];
        // employees see the assets they hold
        $def['scope'] = function ($q, ModuleEngine $e) {
            $e->applyTenantScope($q, 'assets', 't');
            if ($e->ctx->isEmployee()) {
                $q->whereExists(fn ($x) => $x->from('asset_assignments as aa')->whereColumn('aa.asset_id', 't.id')->whereNull('aa.checkin_date')
                    ->where('aa.employee_id', $e->ctx->user->id));
            }
        };
        $base = $def['derive'] ?? null;
        $def['derive'] = function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) use ($base) {
            $row = $base ? $base($row, $input, $creating, $e, $id) : $row;
            $cur = $id ? DB::table('assets')->find($id) : null;
            if ($cur && $cur->status === 'disposed') {
                throw ValidationException::withMessages(['_' => 'A disposed asset cannot be changed.']);
            }
            if (isset($row['purchase_cost']) && (float) $row['purchase_cost'] < 0) {
                throw ValidationException::withMessages(['value' => 'Cost cannot be negative.']);
            }
            $cost = (float) ($row['purchase_cost'] ?? $cur->purchase_cost ?? 0);
            $salvage = $row['salvage_value'] ?? $cur->salvage_value ?? null;
            if ($salvage !== null && ((float) $salvage < 0 || ($cost > 0 && (float) $salvage > $cost))) {
                throw ValidationException::withMessages(['salvageValue' => 'Salvage value must be between 0 and the cost.']);
            }
            $life = $row['useful_life_years'] ?? $cur->useful_life_years ?? null;
            if ($life !== null && ((int) $life < 1 || (int) $life > 50)) {
                throw ValidationException::withMessages(['usefulLife' => 'Useful life is 1 to 50 years.']);
            }
            if (($row['depreciation_method'] ?? null) === 'wdv' && (float) ($salvage ?? 0) <= 0) {
                throw ValidationException::withMessages(['salvageValue' => 'Written-down-value depreciation needs a salvage value above 0.']);
            }
            $purchase = $row['purchase_date'] ?? $cur->purchase_date ?? null;
            if ($purchase && $purchase > now()->toDateString()) {
                throw ValidationException::withMessages(['purchaseDate' => 'The purchase date cannot be in the future.']);
            }
            $code = trim((string) ($row['asset_code'] ?? ''));
            if ($code !== '') {
                $q = DB::table('assets as a')->whereRaw('lower(a.asset_code) = ?', [strtolower($code)])->when($id, fn ($x) => $x->where('a.id', '!=', $id));
                $e->applyTenantScope($q, 'assets', 'a');
                if ($q->exists()) {
                    throw ValidationException::withMessages(['code' => "Asset code {$code} is already used."]);
                }
            }
            if ($creating) {
                $row['company_id'] = $e->ctx->companyId;
                $row['status'] = 'available';
            }

            return $row;
        };
        $baseAfter = $def['afterSave'] ?? null;
        $def['afterSave'] = function (int $id, array $input, bool $creating, ModuleEngine $e) use ($baseAfter) {
            if ($creating && ! DB::table('assets')->where('id', $id)->value('asset_code')) {
                DB::table('assets')->where('id', $id)->update(['asset_code' => 'AST-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT)]);
            }
            if ($baseAfter && ! empty($input['assignee'])) {
                $baseAfter($id, $input, $creating, $e);   // older "assignee" field keeps working
            }
        };
        $def['delete'] = function (int $id) {
            $a = DB::table('assets')->find($id);
            if ($a->status === 'assigned' || DB::table('asset_assignments')->where('asset_id', $id)->exists()) {
                throw ValidationException::withMessages(['_' => 'An asset with allocation history cannot be deleted — dispose of it instead.']);
            }
            DB::table('assets')->where('id', $id)->delete();
        };
        $is = fn (string ...$s) => fn (array $r) => in_array($r['status'], $s, true);
        $assign = ['assign-assets'];
        $people = fn (ModuleEngine $e) => DB::table('employees as emp')->join('users as u', 'u.id', '=', 'emp.user_id')->whereIn('emp.created_by', $e->ctx->companyUserIds)
            ->where('u.status', 'active')->orderBy('u.name')->pluck('u.name')->all();
        $def['rowActions'] = [
            'assign' => ['label' => 'Assign', 'icon' => 'arrow-up-circle', 'tone' => 'primary', 'admin' => true, 'permission' => $assign, 'visible' => $is('Available'),
                'fields' => [F::field('employee', 'Employee', 'select', ['required' => true, 'options' => $people]), F::field('checkoutDate', 'Checkout date', 'date', ['required' => true]),
                    F::field('expectedReturn', 'Return due', 'date'), F::field('condition', 'Condition', 'select', ['options' => ['New', 'Good', 'Fair', 'Poor'], 'default' => 'Good']),
                    F::field('notes', 'Notes', 'textarea')],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $emp = $e->resolveUser((string) $input['employee'], 'employee');
                    $date = self::date($input['checkoutDate'] ?? null, 'checkoutDate');
                    self::allocate($id, $emp, $date, self::date($input['expectedReturn'] ?? null, 'expectedReturn', false), (string) ($input['condition'] ?? 'good'), $input['notes'] ?? null, $e);

                    return "Assigned to {$input['employee']} — they will be asked to acknowledge it";
                }],
            'acknowledge' => ['label' => 'Acknowledge receipt', 'icon' => 'check', 'tone' => 'primary', 'ability' => 'read',
                'visible' => fn (array $r) => $r['status'] === 'Assigned' && ($r['acknowledged'] ?? '') === 'No',
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $a = self::openAssignment($id);
                    if (! $a || (int) $a->employee_id !== (int) $e->ctx->user->id) {
                        throw new HttpException(403, 'Only the person holding the asset acknowledges it.');
                    }
                    DB::table('asset_assignments')->where('id', $a->id)->update(['is_acknowledged' => true, 'acknowledged_at' => now(), 'updated_at' => now()]);

                    return 'Thanks — receipt acknowledged';
                }],
            'return' => ['label' => 'Return', 'icon' => 'rotate-ccw', 'admin' => true, 'permission' => $assign, 'visible' => $is('Assigned'),
                'fields' => [F::field('checkinDate', 'Return date', 'date', ['required' => true]),
                    F::field('condition', 'Condition', 'select', ['options' => ['New', 'Good', 'Fair', 'Poor', 'Damaged'], 'default' => 'Good']),
                    F::field('damage', 'Damage details (when damaged)', 'textarea'), F::field('estimatedCost', 'Estimated repair cost (₹)', 'money'),
                    F::field('notes', 'Return notes', 'textarea')],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $a = self::openAssignment($id);
                    $date = self::date($input['checkinDate'] ?? null, 'checkinDate');
                    if ($a && $date < $a->checkout_date) {
                        throw ValidationException::withMessages(['checkinDate' => 'The return date is before the checkout date.']);
                    }
                    $condition = strtolower((string) ($input['condition'] ?? 'good'));
                    $damaged = $condition === 'damaged';
                    if ($damaged && trim((string) ($input['damage'] ?? '')) === '') {
                        throw ValidationException::withMessages(['damage' => 'Describe the damage.']);
                    }
                    if ($a) {
                        DB::table('asset_assignments')->where('id', $a->id)->update(['checkin_date' => $date, 'checkin_condition' => $condition,
                            'notes' => trim(($a->notes ?? '') . "\nReturn: " . ($input['notes'] ?? '')), 'received_by' => $e->ctx->user->id, 'updated_at' => now()]);
                    }
                    DB::table('assets')->where('id', $id)->update(['status' => $damaged ? 'damaged' : 'available', 'condition' => $condition, 'updated_at' => now()]);
                    if ($damaged) {
                        DB::table('asset_damages')->insert(['asset_id' => $id, 'assignment_id' => $a->id ?? null, 'employee_id' => $a->employee_id ?? null,
                            'reported_on' => $date, 'description' => $input['damage'], 'severity' => 'major',
                            'estimated_cost' => is_numeric($input['estimatedCost'] ?? null) ? (float) $input['estimatedCost'] : null, 'status' => 'reported',
                            'company_id' => $e->ctx->companyId, 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
                    }
                    // a separation clearance task for this assignment is cleared too
                    if ($a && SchemaCache::hasColumn('separation_tasks', 'asset_assignment_id')) {
                        DB::table('separation_tasks')->where('asset_assignment_id', $a->id)->where('status', 'pending')
                            ->update(['status' => 'cleared', 'note' => 'Asset returned' . ($damaged ? ' damaged' : ''), 'updated_at' => now()]);
                    }

                    return $damaged ? 'Asset returned damaged — a damage report was opened' : 'Asset returned';
                }],
            'transfer' => ['label' => 'Transfer to employee', 'icon' => 'repeat', 'admin' => true, 'permission' => $assign, 'visible' => $is('Assigned'),
                'fields' => [F::field('employee', 'New holder', 'select', ['required' => true, 'options' => $people]), F::field('date', 'Transfer date', 'date', ['required' => true]),
                    F::field('expectedReturn', 'Return due', 'date'), F::field('reason', 'Reason', 'textarea', ['required' => true])],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $a = self::openAssignment($id);
                    $to = $e->resolveUser((string) $input['employee'], 'employee');
                    $date = self::date($input['date'] ?? null, 'date');
                    if ($a && (int) $a->employee_id === $to) {
                        throw ValidationException::withMessages(['employee' => 'The asset is already with this person.']);
                    }
                    if ($a && $date < $a->checkout_date) {
                        throw ValidationException::withMessages(['date' => 'The transfer date is before the current checkout.']);
                    }
                    DB::transaction(function () use ($a, $id, $to, $date, $input, $e) {
                        if ($a) {
                            DB::table('asset_assignments')->where('id', $a->id)->update(['checkin_date' => $date, 'checkin_condition' => $a->checkout_condition,
                                'received_by' => $e->ctx->user->id, 'updated_at' => now()]);
                        }
                        DB::table('assets')->where('id', $id)->update(['status' => 'available']);
                        self::allocate($id, $to, $date, self::date($input['expectedReturn'] ?? null, 'expectedReturn', false), (string) ($a->checkout_condition ?? 'good'), 'Transferred: ' . $input['reason'], $e);
                        $new = self::openAssignment($id);
                        DB::table('asset_assignments')->where('id', $new->id)->update(['transferred_from_id' => $a->id ?? null]);
                        DB::table('asset_transfers')->insert(['asset_id' => $id, 'from_employee_id' => $a->employee_id ?? null, 'to_employee_id' => $to, 'transfer_date' => $date,
                            'reason' => $input['reason'], 'company_id' => $e->ctx->companyId, 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
                    });

                    return "Transferred to {$input['employee']}";
                }],
            'relocate' => ['label' => 'Move location', 'icon' => 'map-pin', 'admin' => true, 'permission' => $assign, 'visible' => fn (array $r) => $r['status'] !== 'Disposed',
                'fields' => [F::field('branch', 'Branch', 'select', ['options' => fn (ModuleEngine $e) => DB::table('branches')->whereIn('created_by', $e->ctx->companyUserIds)->orderBy('name')->pluck('name')->all()]),
                    F::field('location', 'Location (room, desk, store)', 'text'), F::field('date', 'Date', 'date', ['required' => true]), F::field('reason', 'Reason', 'textarea')],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $asset = DB::table('assets')->find($id);
                    $branch = ! empty($input['branch']) ? DB::table('branches')->whereIn('created_by', $e->ctx->companyUserIds)->where('name', $input['branch'])->value('id') : $asset->branch_id;
                    if (! empty($input['branch']) && ! $branch) {
                        throw ValidationException::withMessages(['branch' => 'Unknown branch.']);
                    }
                    $location = trim((string) ($input['location'] ?? '')) ?: $asset->location;
                    if ((int) $branch === (int) $asset->branch_id && $location === $asset->location) {
                        throw ValidationException::withMessages(['location' => 'Pick a new branch or location.']);
                    }
                    DB::table('asset_transfers')->insert(['asset_id' => $id, 'from_branch_id' => $asset->branch_id, 'to_branch_id' => $branch, 'from_location' => $asset->location,
                        'to_location' => $location, 'transfer_date' => self::date($input['date'] ?? null, 'date'), 'reason' => $input['reason'] ?? null,
                        'company_id' => $e->ctx->companyId, 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('assets')->where('id', $id)->update(['branch_id' => $branch, 'location' => $location, 'updated_at' => now()]);

                    return 'Location updated';
                }],
            'verify' => ['label' => 'Verify (audit)', 'icon' => 'clipboard-check', 'admin' => true, 'permission' => ['edit-assets', 'assign-assets'],
                'visible' => fn (array $r) => $r['status'] !== 'Disposed',
                'fields' => [F::field('result', 'Result', 'select', ['options' => ['Found', 'Missing', 'Damaged', 'Relocated'], 'required' => true]),
                    F::field('location', 'Seen at', 'text'), F::field('date', 'Date', 'date', ['required' => true]), F::field('note', 'Note', 'textarea')],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $result = strtolower((string) $input['result']);
                    if (! in_array($result, ['found', 'missing', 'damaged', 'relocated'], true)) {
                        throw ValidationException::withMessages(['result' => 'Pick the result.']);
                    }
                    $date = self::date($input['date'] ?? null, 'date');
                    if ($date > now()->toDateString()) {
                        throw ValidationException::withMessages(['date' => 'The verification date cannot be in the future.']);
                    }
                    DB::table('asset_verifications')->insert(['asset_id' => $id, 'verified_on' => $date, 'result' => $result, 'location' => $input['location'] ?? null,
                        'note' => $input['note'] ?? null, 'company_id' => $e->ctx->companyId, 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
                    $update = ['last_verified_at' => $date, 'updated_at' => now()];
                    if ($result === 'relocated' && ! empty($input['location'])) {
                        $update['location'] = $input['location'];
                    }
                    DB::table('assets')->where('id', $id)->update($update);
                    if (in_array($result, ['missing', 'damaged'], true)) {
                        $a = self::openAssignment($id);
                        DB::table('asset_damages')->insert(['asset_id' => $id, 'assignment_id' => $a->id ?? null, 'employee_id' => $a->employee_id ?? null,
                            'reported_on' => $date, 'description' => ($result === 'missing' ? 'Not found during verification' : 'Found damaged during verification') . ($input['note'] ? ': ' . $input['note'] : ''),
                            'severity' => $result === 'missing' ? 'total_loss' : 'major', 'status' => 'reported', 'company_id' => $e->ctx->companyId,
                            'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);

                        return 'Verification recorded — a ' . ($result === 'missing' ? 'loss' : 'damage') . ' report was opened';
                    }

                    return 'Verification recorded';
                }],
            'reportDamage' => ['label' => 'Report damage / loss', 'icon' => 'alert-triangle', 'ability' => 'read',
                'fields' => [F::field('description', 'What happened?', 'textarea', ['required' => true]),
                    F::field('severity', 'Severity', 'select', ['options' => ['Minor', 'Major', 'Total Loss'], 'required' => true]), F::field('estimatedCost', 'Estimated cost (₹)', 'money')],
                'visible' => fn (array $r) => in_array($r['status'], ['Assigned', 'Available', 'Under Maintenance'], true),
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $a = self::openAssignment($id);
                    $holder = $a && (int) $a->employee_id === (int) $e->ctx->user->id;
                    if (! $holder && ! self::admin($e) && ! ($e->ctx->isStaff() && $e->ctx->can(['edit-assets']))) {
                        throw new HttpException(403, 'Only the holder or the asset team can report damage.');
                    }
                    $severity = str_replace(' ', '_', strtolower((string) $input['severity']));
                    if (! in_array($severity, ['minor', 'major', 'total_loss'], true)) {
                        throw ValidationException::withMessages(['severity' => 'Pick the severity.']);
                    }
                    DB::table('asset_damages')->insert(['asset_id' => $id, 'assignment_id' => $a->id ?? null, 'employee_id' => $a->employee_id ?? null,
                        'reported_on' => now()->toDateString(), 'description' => $input['description'], 'severity' => $severity,
                        'estimated_cost' => is_numeric($input['estimatedCost'] ?? null) ? (float) $input['estimatedCost'] : null, 'status' => 'reported',
                        'company_id' => $e->ctx->companyId, 'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
                    if ($severity === 'total_loss') {
                        DB::table('assets')->where('id', $id)->update(['status' => 'lost', 'updated_at' => now()]);
                    }

                    return 'Damage reported to the asset team';
                }],
            'dispose' => ['label' => 'Dispose', 'icon' => 'trash', 'tone' => 'danger', 'admin' => true, 'permission' => ['delete-assets', 'edit-assets'],
                'visible' => $is('Available', 'Damaged', 'Lost', 'Under Maintenance'),
                'fields' => [F::field('method', 'Method', 'select', ['options' => ['Sold', 'Scrapped', 'Donated', 'Lost'], 'required' => true]),
                    F::field('date', 'Date', 'date', ['required' => true]), F::field('value', 'Amount realised (₹)', 'money'), F::field('note', 'Note', 'textarea')],
                'handle' => function (int $id, array $input, ModuleEngine $e) {
                    $method = strtolower((string) $input['method']);
                    if (! in_array($method, ['sold', 'scrapped', 'donated', 'lost'], true)) {
                        throw ValidationException::withMessages(['method' => 'Pick how the asset was disposed of.']);
                    }
                    $value = $input['value'] ?? null;
                    if ($value !== null && $value !== '' && (! is_numeric($value) || (float) $value < 0)) {
                        throw ValidationException::withMessages(['value' => 'Enter the amount in rupees.']);
                    }
                    $book = DB::table('assets as t')->where('t.id', $id)->value(DB::raw(self::BOOK_VALUE));
                    DB::table('assets')->where('id', $id)->update(['status' => 'disposed', 'disposal_method' => $method, 'disposal_date' => self::date($input['date'] ?? null, 'date'),
                        'disposal_value' => $value === '' ? null : $value, 'disposal_note' => $input['note'] ?? null, 'updated_at' => now()]);
                    $gain = $value !== null && $value !== '' && $book !== null ? round((float) $value - (float) $book, 2) : null;

                    return 'Asset disposed' . ($gain !== null ? ' — ' . ($gain >= 0 ? 'gain' : 'loss') . ' on disposal ₹' . number_format(abs($gain), 2) . ' against book value ₹' . number_format((float) $book, 2) : '');
                }],
            'maintenance' => $def['rowActions']['maintenance'] ?? null,
        ];
        $def['rowActions'] = array_filter($def['rowActions']);
        if (isset($def['rowActions']['maintenance'])) {
            $def['rowActions']['maintenance']['visible'] = fn (array $r) => ! in_array($r['status'], ['Disposed', 'Lost'], true);
        }

        return $def;
    }

    // ================================================================== requests

    private static function requestsDef(): array
    {
        return [
            'title' => 'Asset Requests', 'table' => 'asset_requests', 'selfService' => true, 'self' => null, 'lockAfterDecision' => true,
            'formConfig' => ['labels' => ['type' => 'Asset type', 'reason' => 'Reason', 'neededBy' => 'Needed by'], 'locked' => ['type', 'reason']],
            'scope' => function ($q, ModuleEngine $e) {
                $e->applyTenantScope($q, 'asset_requests', 't');
                if ($e->ctx->isEmployee()) {
                    $me = (int) $e->ctx->user->id;
                    $q->where(fn ($w) => $w->where('t.employee_id', $me)
                        ->orWhereIn('t.employee_id', fn ($s) => $s->from('employees')->select('user_id')->where('reporting_manager_id', $me)));
                }
            },
            'fields' => [
                'employee' => F::user('employee_id'),
                'type' => F::ref('asset_types', 'asset_type_id', 'r.name', false),
                'reason' => F::col('reason'),
                'neededBy' => F::date('needed_by'),
                'priority' => F::col('priority', null, ['values' => ['low', 'normal', 'high']]),
                'asset' => F::expr("(select a.name || coalesce(' · ' || a.asset_code, '') from assets a where a.id = t.asset_id)"),
                'decisionNote' => F::expr('t.decision_note'),
                'available' => F::expr("(select count(*) from assets a where a.asset_type_id = t.asset_type_id and a.status = 'available' and (a.company_id = t.company_id or a.company_id is null))", 'int'),
            ],
            'status' => F::statusCol('status', ['pending', 'approved', 'fulfilled', 'rejected', 'cancelled']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $cur = $id ? DB::table('asset_requests')->find($id) : null;
                if ($cur && $cur->status !== 'pending') {
                    throw ValidationException::withMessages(['_' => 'Only a pending request can be changed.']);
                }
                $me = (int) $e->ctx->user->id;
                $emp = $e->ctx->isEmployee() ? $me : (int) ($row['employee_id'] ?? $cur->employee_id ?? 0);
                if ($cur && $e->ctx->isEmployee() && (int) $cur->employee_id !== $me) {
                    throw new HttpException(403, 'You can only change your own requests.');
                }
                if (! $emp) {
                    throw ValidationException::withMessages(['employee' => 'Pick the employee.']);
                }
                $row['employee_id'] = $emp;
                if (empty($row['asset_type_id'] ?? $cur->asset_type_id ?? null)) {
                    throw ValidationException::withMessages(['type' => 'Pick the type of asset.']);
                }
                if (trim((string) ($row['reason'] ?? $cur->reason ?? '')) === '') {
                    throw ValidationException::withMessages(['reason' => 'Explain why it is needed.']);
                }
                $needed = $row['needed_by'] ?? null;
                if ($needed && $needed < now()->toDateString()) {
                    throw ValidationException::withMessages(['neededBy' => 'The date cannot be in the past.']);
                }
                if ($creating) {
                    if (DB::table('asset_requests')->where('employee_id', $emp)->where('asset_type_id', $row['asset_type_id'])->whereIn('status', ['pending', 'approved'])->exists()) {
                        throw ValidationException::withMessages(['type' => 'There is already an open request for this type.']);
                    }
                    $row['status'] = 'pending';
                    $row['company_id'] = $e->ctx->companyId;
                    $row['priority'] ??= 'normal';
                }

                return $row;
            },
            'rowActions' => [
                'approve' => ['label' => 'Approve', 'icon' => 'check', 'tone' => 'primary', 'ability' => 'read',
                    'fields' => [F::field('note', 'Comments', 'textarea')], 'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::decideRequest($id, $input, $e, true)],
                'reject' => ['label' => 'Reject', 'icon' => 'x', 'tone' => 'danger', 'ability' => 'read',
                    'fields' => [F::field('note', 'Reason', 'textarea', ['required' => true])], 'visible' => fn (array $r) => in_array($r['status'], ['Pending', 'Approved'], true),
                    'handle' => fn (int $id, array $input, ModuleEngine $e) => self::decideRequest($id, $input, $e, false)],
                'fulfil' => ['label' => 'Allocate asset', 'icon' => 'arrow-up-circle', 'tone' => 'primary', 'admin' => true, 'permission' => ['assign-assets'],
                    'fields' => [F::field('asset', 'Available asset', 'select', ['required' => true, 'options' => fn (ModuleEngine $e) => DB::table('assets as a')
                        ->where('a.status', 'available')->where(fn ($w) => $w->where('a.company_id', $e->ctx->companyId)->orWhere(fn ($x) => $x->whereNull('a.company_id')->whereIn('a.created_by', $e->ctx->companyUserIds)))
                        ->orderBy('a.name')->get(['a.name', 'a.asset_code'])->map(fn ($a) => $a->asset_code ?: $a->name)->all()]),
                        F::field('expectedReturn', 'Return due', 'date')],
                    'visible' => fn (array $r) => $r['status'] === 'Approved',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $req = DB::table('asset_requests')->find($id);
                        $q = DB::table('assets as a')->where(fn ($w) => $w->where('a.asset_code', $input['asset'])->orWhere('a.name', $input['asset']));
                        $e->applyTenantScope($q, 'assets', 'a');
                        $asset = $q->first(['a.id', 'a.asset_type_id', 'a.name']);
                        if (! $asset) {
                            throw ValidationException::withMessages(['asset' => 'Pick an available asset.']);
                        }
                        if ((int) $asset->asset_type_id !== (int) $req->asset_type_id) {
                            throw ValidationException::withMessages(['asset' => 'That asset is a different type from the one requested.']);
                        }
                        DB::transaction(function () use ($asset, $req, $id, $input, $e) {
                            self::allocate((int) $asset->id, (int) $req->employee_id, now()->toDateString(), self::date($input['expectedReturn'] ?? null, 'expectedReturn', false), 'good', 'Request #' . $id, $e, $id);
                            DB::table('asset_requests')->where('id', $id)->update(['status' => 'fulfilled', 'asset_id' => $asset->id, 'fulfilled_at' => now(), 'updated_at' => now()]);
                        });

                        return "{$asset->name} allocated";
                    }],
                'cancel' => ['label' => 'Cancel request', 'icon' => 'x', 'ability' => 'read', 'visible' => fn (array $r) => $r['status'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        if ((int) DB::table('asset_requests')->where('id', $id)->value('employee_id') !== (int) $e->ctx->user->id) {
                            throw new HttpException(403, 'Only the requester can cancel.');
                        }
                        DB::table('asset_requests')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);

                        return 'Request cancelled';
                    }],
            ],
        ];
    }

    private static function decideRequest(int $id, array $input, ModuleEngine $e, bool $approve): string
    {
        $req = DB::table('asset_requests')->find($id);
        $me = (int) $e->ctx->user->id;
        if ((int) $req->employee_id === $me) {
            throw new HttpException(403, 'You cannot decide your own request.');
        }
        $manager = DB::table('employees')->where('user_id', $req->employee_id)->value('reporting_manager_id');
        $allowed = $e->ctx->tier === 'company' || ($manager ? (int) $manager === $me : self::admin($e)) || ($req->status === 'approved' && self::admin($e));
        if (! $allowed) {
            throw new HttpException(403, "Requests are approved by the employee's reporting manager.");
        }
        DB::table('asset_requests')->where('id', $id)->update(['status' => $approve ? 'approved' : 'rejected', 'decision_note' => $input['note'] ?? null,
            'approved_by' => $me, 'approved_at' => now(), 'updated_at' => now()]);
        self::notify((int) $req->employee_id, $approve ? 'asset.request_approved' : 'asset.request_rejected',
            ['type' => (string) DB::table('asset_types')->where('id', $req->asset_type_id)->value('name')]);

        return $approve ? 'Request approved — the asset team will allocate an asset' : 'Request rejected';
    }

    // ================================================================== damages

    private static function damagesDef(): array
    {
        return [
            'title' => 'Asset Damage & Loss', 'table' => 'asset_damages', 'self' => null,
            'scope' => function ($q, ModuleEngine $e) {
                $e->applyTenantScope($q, 'asset_damages', 't');
                if ($e->ctx->isEmployee()) {
                    $q->where('t.employee_id', $e->ctx->user->id);
                }
            },
            'fields' => [
                'asset' => F::ref('assets', 'asset_id', 'r.name', false),
                'holder' => F::expr('(select u.name from users u where u.id = t.employee_id)'),
                'reportedOn' => F::date('reported_on'),
                'description' => F::col('description'),
                'severity' => F::col('severity', null, ['values' => ['minor', 'major', 'total_loss']]),
                'estimatedCost' => F::num('estimated_cost'),
                'responsibility' => F::expr('initcap(t.responsibility)'),
                'recoveryAmount' => F::expr('t.recovery_amount', 'number'),
                'recovery' => F::expr("initcap(t.recovery_status)"),
                'resolution' => F::expr('t.resolution_note'),
            ],
            'status' => F::statusCol('status', ['reported', 'assessed', 'repaired', 'written_off', 'closed']),
            'statusLocked' => true,
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                if ($e->ctx->isEmployee()) {
                    throw new HttpException(403, 'Report damage from the asset itself.');
                }
                if ($creating) {
                    $asset = DB::table('assets')->find($row['asset_id'] ?? 0);
                    if (! $asset) {
                        throw ValidationException::withMessages(['asset' => 'Pick the asset.']);
                    }
                    $a = self::openAssignment((int) $asset->id);
                    $row['assignment_id'] = $a->id ?? null;
                    $row['employee_id'] = $a->employee_id ?? null;
                    $row['reported_on'] ??= now()->toDateString();
                    $row['status'] = 'reported';
                    $row['company_id'] = $e->ctx->companyId;
                    if (trim((string) ($row['description'] ?? '')) === '') {
                        throw ValidationException::withMessages(['description' => 'Describe the damage.']);
                    }
                }

                return $row;
            },
            'rowActions' => [
                'assess' => ['label' => 'Assess', 'icon' => 'clipboard-check', 'tone' => 'primary', 'admin' => true, 'permission' => ['edit-assets', 'assign-assets'],
                    'fields' => [F::field('responsibility', 'Responsibility', 'select', ['options' => ['Company', 'Employee'], 'required' => true]),
                        F::field('recoveryAmount', 'Recover from employee (₹)', 'money'), F::field('note', 'Assessment', 'textarea', ['required' => true])],
                    'visible' => fn (array $r) => $r['status'] === 'Reported',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $d = DB::table('asset_damages')->find($id);
                        $resp = strtolower((string) $input['responsibility']);
                        $amount = (float) str_replace([',', '₹', ' '], '', (string) ($input['recoveryAmount'] ?? '0'));
                        if ($resp === 'employee' && ! $d->employee_id) {
                            throw ValidationException::withMessages(['responsibility' => 'Nobody held the asset when this happened.']);
                        }
                        if ($resp === 'employee' && $amount <= 0) {
                            throw ValidationException::withMessages(['recoveryAmount' => 'Enter the amount to recover.']);
                        }
                        if ($amount > 0 && $d->estimated_cost && $amount > (float) $d->estimated_cost) {
                            throw ValidationException::withMessages(['recoveryAmount' => 'Recovery cannot exceed the estimated cost.']);
                        }
                        DB::table('asset_damages')->where('id', $id)->update(['responsibility' => $resp, 'recovery_amount' => $resp === 'employee' ? $amount : null,
                            'recovery_status' => $resp === 'employee' ? 'pending' : 'none', 'status' => 'assessed', 'resolution_note' => $input['note'], 'updated_at' => now()]);

                        return $resp === 'employee' ? 'Assessed — ₹' . number_format($amount, 2) . ' to recover from the employee' : 'Assessed — company bears the cost';
                    }],
                'recover' => ['label' => 'Recover', 'icon' => 'wallet', 'admin' => true, 'permission' => ['edit-assets', 'assign-assets'],
                    'fields' => [F::field('mode', 'How', 'select', ['options' => ['Payroll', 'Paid directly', 'Waive'], 'required' => true]), F::field('note', 'Note', 'textarea')],
                    'visible' => fn (array $r) => $r['recovery'] === 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $d = DB::table('asset_damages')->find($id);
                        $mode = strtolower((string) $input['mode']);
                        $asset = DB::table('assets')->where('id', $d->asset_id)->value('name');
                        if ($mode === 'payroll') {
                            if (! Payroll::ready()) {
                                throw ValidationException::withMessages(['mode' => 'Payroll is not installed.']);
                            }
                            $period = TravelExpense::ready() ? TravelExpense::nextOpenPeriod($e->ctx) : now()->format('Y-m');
                            $adj = DB::table('payroll_adjustments')->insertGetId(['employee_id' => $d->employee_id, 'period' => $period, 'kind' => 'recovery',
                                'amount' => $d->recovery_amount, 'taxable' => false, 'pf_applicable' => false, 'note' => "Asset damage recovery — {$asset}", 'status' => 'approved',
                                'approved_by' => $e->ctx->user->id, 'approved_at' => now(), 'company_id' => $e->ctx->companyId, 'created_by' => $e->ctx->user->id,
                                'created_at' => now(), 'updated_at' => now()]);
                            DB::table('asset_damages')->where('id', $id)->update(['recovery_status' => 'recovered', 'payroll_adjustment_id' => $adj, 'updated_at' => now()]);

                            return '₹' . number_format((float) $d->recovery_amount, 2) . " will be recovered in payroll for {$period}";
                        }
                        DB::table('asset_damages')->where('id', $id)->update(['recovery_status' => $mode === 'waive' ? 'waived' : 'recovered',
                            'resolution_note' => trim(($d->resolution_note ? $d->resolution_note . "\n" : '') . ($input['note'] ?? '')), 'updated_at' => now()]);

                        return $mode === 'waive' ? 'Recovery waived' : 'Recovery marked as paid';
                    }],
                'resolve' => ['label' => 'Resolve', 'icon' => 'check', 'admin' => true, 'permission' => ['edit-assets', 'assign-assets'],
                    'fields' => [F::field('outcome', 'Outcome', 'select', ['options' => ['Repaired', 'Written Off'], 'required' => true]), F::field('note', 'Note', 'textarea')],
                    'visible' => fn (array $r) => $r['status'] === 'Assessed' && $r['recovery'] !== 'Pending',
                    'handle' => function (int $id, array $input, ModuleEngine $e) {
                        $d = DB::table('asset_damages')->find($id);
                        $outcome = str_replace(' ', '_', strtolower((string) $input['outcome']));
                        if (! in_array($outcome, ['repaired', 'written_off'], true)) {
                            throw ValidationException::withMessages(['outcome' => 'Pick the outcome.']);
                        }
                        DB::table('asset_damages')->where('id', $id)->update(['status' => $outcome,
                            'resolution_note' => trim(($d->resolution_note ? $d->resolution_note . "\n" : '') . ($input['note'] ?? '')), 'updated_at' => now()]);
                        $asset = DB::table('assets')->find($d->asset_id);
                        if ($outcome === 'repaired' && in_array($asset->status, ['damaged', 'under_maintenance'], true)) {
                            DB::table('assets')->where('id', $d->asset_id)->update(['status' => self::openAssignment((int) $d->asset_id) ? 'assigned' : 'available',
                                'condition' => 'good', 'updated_at' => now()]);
                        }

                        return $outcome === 'repaired' ? 'Marked repaired — the asset is back in service' : 'Written off — dispose of the asset to close its record';
                    }],
            ],
        ];
    }

    // ================================================================== dashboard, reports, alerts

    private static function assetsQuery(ApiContext $ctx)
    {
        return DB::table('assets as t')->leftJoin('asset_types as ty', 'ty.id', '=', 't.asset_type_id')
            ->where(fn ($q) => $q->where('t.company_id', $ctx->companyId)->orWhere(fn ($x) => $x->whereNull('t.company_id')->whereIn('t.created_by', $ctx->companyUserIds)));
    }

    public static function dashboard(ApiContext $ctx): array
    {
        $rows = self::assetsQuery($ctx)->get(['t.*', 'ty.name as type_name', DB::raw(self::BOOK_VALUE . ' as book')]);
        $today = now()->toDateString();
        $in30 = now()->addDays(30)->toDateString();
        $live = $rows->where('status', '!=', 'disposed');
        $expiring = [];
        foreach ($live as $a) {
            foreach (['warranty_expiry_date' => 'Warranty', 'amc_expiry_date' => 'AMC', 'insurance_expiry_date' => 'Insurance', 'compliance_expiry_date' => 'Compliance'] as $col => $label) {
                if ($a->{$col} && $a->{$col} <= $in30) {
                    $expiring[] = ['asset' => $a->name, 'code' => $a->asset_code, 'what' => $label, 'date' => $a->{$col}, 'expired' => $a->{$col} < $today];
                }
            }
            if ($a->next_service_date && $a->next_service_date <= now()->addDays(7)->toDateString()) {
                $expiring[] = ['asset' => $a->name, 'code' => $a->asset_code, 'what' => 'Service', 'date' => $a->next_service_date, 'expired' => $a->next_service_date < $today];
            }
        }
        usort($expiring, fn ($x, $y) => strcmp($x['date'], $y['date']));
        $overdue = DB::table('asset_assignments as aa')->join('assets as t', 't.id', '=', 'aa.asset_id')->join('users as u', 'u.id', '=', 'aa.employee_id')
            ->whereIn('t.id', $rows->pluck('id')->all() ?: [0])->whereNull('aa.checkin_date')->where('aa.expected_return_date', '<', $today)
            ->orderBy('aa.expected_return_date')->get(['t.name', 't.asset_code', 'u.name as holder', 'aa.expected_return_date']);
        $unverified = $live->filter(fn ($a) => ! $a->last_verified_at || $a->last_verified_at < now()->subYear()->toDateString())->count();

        return [
            'total' => $live->count(),
            'byStatus' => $rows->groupBy('status')->map->count(),
            'byType' => $live->groupBy(fn ($a) => $a->type_name ?: 'Other')->map->count(),
            'cost' => round((float) $live->sum('purchase_cost'), 2),
            'bookValue' => round((float) $live->sum('book'), 2),
            'unacknowledged' => DB::table('asset_assignments')->whereIn('asset_id', $rows->pluck('id')->all() ?: [0])->whereNull('checkin_date')->where('is_acknowledged', false)->count(),
            'openRequests' => DB::table('asset_requests')->where('company_id', $ctx->companyId)->whereIn('status', ['pending', 'approved'])->count(),
            'openDamages' => DB::table('asset_damages')->where('company_id', $ctx->companyId)->whereIn('status', ['reported', 'assessed'])->count(),
            'unverified' => $unverified,
            'overdue' => $overdue->map(fn ($o) => ['asset' => $o->name, 'code' => $o->asset_code, 'holder' => $o->holder, 'due' => $o->expected_return_date,
                'days' => (int) floor((strtotime($today) - strtotime($o->expected_return_date)) / 86400)])->values(),
            'expiring' => array_slice($expiring, 0, 20),
        ];
    }

    public const REPORTS = ['register', 'allocations', 'overdue', 'expiring', 'depreciation', 'damages', 'verification'];

    /** @return array{0:string,1:string} filename, csv */
    public static function report(ApiContext $ctx, string $type): array
    {
        $out = [];
        $today = now()->toDateString();
        $ids = self::assetsQuery($ctx)->pluck('t.id')->all() ?: [0];
        switch ($type) {
            case 'register':
                $out[] = ['Code', 'Asset', 'Type', 'Serial', 'Status', 'Condition', 'Holder', 'Branch', 'Location', 'Purchase date', 'Cost', 'Book value', 'Warranty', 'AMC', 'Insurance', 'Last verified'];
                foreach (self::assetsQuery($ctx)->leftJoin('branches as b', 'b.id', '=', 't.branch_id')->orderBy('t.asset_code')
                    ->get(['t.*', 'ty.name as type_name', 'b.name as branch', DB::raw(self::BOOK_VALUE . ' as book'),
                        DB::raw('(select u.name from asset_assignments a join users u on u.id = a.employee_id where a.asset_id = t.id and a.checkin_date is null order by a.id desc limit 1) as holder')]) as $a) {
                    $out[] = [$a->asset_code, $a->name, $a->type_name, $a->serial_number, $a->status, $a->condition, $a->holder, $a->branch, $a->location, $a->purchase_date,
                        $a->purchase_cost, $a->book, $a->warranty_expiry_date, $a->amc_expiry_date, $a->insurance_expiry_date, $a->last_verified_at];
                }
                break;
            case 'allocations':
            case 'overdue':
                $out[] = ['Asset', 'Code', 'Employee', 'Checked out', 'Return due', 'Returned', 'Condition out', 'Condition in', 'Acknowledged'];
                $q = DB::table('asset_assignments as aa')->join('assets as t', 't.id', '=', 'aa.asset_id')->join('users as u', 'u.id', '=', 'aa.employee_id')->whereIn('t.id', $ids);
                if ($type === 'overdue') {
                    $q->whereNull('aa.checkin_date')->where('aa.expected_return_date', '<', $today);
                }
                foreach ($q->orderByDesc('aa.checkout_date')->get(['t.name', 't.asset_code', 'u.name as emp', 'aa.*']) as $r) {
                    $out[] = [$r->name, $r->asset_code, $r->emp, $r->checkout_date, $r->expected_return_date, $r->checkin_date, $r->checkout_condition, $r->checkin_condition, $r->is_acknowledged ? 'Yes' : 'No'];
                }
                break;
            case 'expiring':
                $out[] = ['Asset', 'Code', 'What', 'Date', 'Status'];
                foreach (self::dashboard($ctx)['expiring'] as $x) {
                    $out[] = [$x['asset'], $x['code'], $x['what'], $x['date'], $x['expired'] ? 'Expired / overdue' : 'Due soon'];
                }
                break;
            case 'depreciation':
                $out[] = ['Code', 'Asset', 'Method', 'Purchase date', 'Cost', 'Useful life (years)', 'Salvage', 'Accumulated depreciation', 'Book value'];
                foreach (self::assetsQuery($ctx)->where('t.status', '!=', 'disposed')->orderBy('t.asset_code')->get(['t.*', DB::raw(self::BOOK_VALUE . ' as book')]) as $a) {
                    $out[] = [$a->asset_code, $a->name, $a->depreciation_method ?: 'none', $a->purchase_date, $a->purchase_cost, $a->useful_life_years, $a->salvage_value,
                        $a->purchase_cost !== null && $a->book !== null ? round((float) $a->purchase_cost - (float) $a->book, 2) : '', $a->book];
                }
                break;
            case 'damages':
                $out[] = ['Asset', 'Reported', 'Holder', 'Severity', 'Estimated cost', 'Responsibility', 'Recovery', 'Recovery status', 'Status', 'Description'];
                foreach (DB::table('asset_damages as d')->join('assets as t', 't.id', '=', 'd.asset_id')->leftJoin('users as u', 'u.id', '=', 'd.employee_id')
                    ->whereIn('t.id', $ids)->orderByDesc('d.reported_on')->get(['t.name', 'u.name as holder', 'd.*']) as $d) {
                    $out[] = [$d->name, $d->reported_on, $d->holder, $d->severity, $d->estimated_cost, $d->responsibility, $d->recovery_amount, $d->recovery_status, $d->status, $d->description];
                }
                break;
            case 'verification':
                $out[] = ['Code', 'Asset', 'Status', 'Last verified', 'Last result', 'Overdue for verification'];
                foreach (self::assetsQuery($ctx)->where('t.status', '!=', 'disposed')->orderBy('t.asset_code')
                    ->get(['t.asset_code', 't.name', 't.status', 't.last_verified_at', DB::raw('(select v.result from asset_verifications v where v.asset_id = t.id order by v.verified_on desc, v.id desc limit 1) as result')]) as $a) {
                    $out[] = [$a->asset_code, $a->name, $a->status, $a->last_verified_at, $a->result, (! $a->last_verified_at || $a->last_verified_at < now()->subYear()->toDateString()) ? 'Yes' : 'No'];
                }
                break;
            default:
                throw ValidationException::withMessages(['type' => 'Unknown report.']);
        }
        $fh = fopen('php://temp', 'r+');
        foreach ($out as $r) {
            fputcsv($fh, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $r));
        }
        rewind($fh);

        return ["assets-{$type}-{$today}.csv", stream_get_contents($fh)];
    }

    /** Daily: overdue returns (holder + company) and expiries 30 / 7 / 0 days ahead (company). */
    public static function alerts(): int
    {
        $sent = 0;
        $today = now()->toDateString();
        foreach (DB::table('asset_assignments as aa')->join('assets as t', 't.id', '=', 'aa.asset_id')->whereNull('aa.checkin_date')
            ->where('aa.expected_return_date', '<', $today)->get(['aa.employee_id', 'aa.expected_return_date', 't.name', 't.company_id', 't.created_by']) as $o) {
            $days = (int) floor((strtotime($today) - strtotime($o->expected_return_date)) / 86400);
            if ($days === 1 || $days % 7 === 0) {
                self::notify((int) $o->employee_id, 'asset.return_overdue', ['asset' => $o->name, 'due' => date('d M Y', strtotime($o->expected_return_date)), 'days' => (string) $days]);
                $sent++;
            }
        }
        $marks = [now()->addDays(30)->toDateString(), now()->addDays(7)->toDateString(), $today];
        foreach (['warranty_expiry_date' => 'Warranty', 'amc_expiry_date' => 'AMC', 'insurance_expiry_date' => 'Insurance', 'compliance_expiry_date' => 'Compliance', 'next_service_date' => 'Service'] as $col => $label) {
            foreach (DB::table('assets')->where('status', '!=', 'disposed')->whereIn($col, $marks)->get(['name', 'asset_code', 'company_id', 'created_by', $col]) as $a) {
                $company = (int) ($a->company_id ?: (companyId((int) $a->created_by) ?? $a->created_by));
                self::notify($company, 'asset.expiry', ['asset' => $a->name, 'code' => (string) $a->asset_code, 'what' => $label, 'date' => date('d M Y', strtotime($a->{$col}))]);
                $sent++;
            }
        }

        return $sent;
    }
}
