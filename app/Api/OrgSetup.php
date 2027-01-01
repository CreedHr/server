<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Organization Setup: company masters and the organisation structure.
 *
 * Applied after CompanyFeatures (see ModuleRegistry::build). Every block is skipped until the
 * organization-setup migration has run, so older databases keep the previous definitions.
 *
 *   legalEntities   legal entity / establishment with Indian statutory registrations
 *   branches        + code, legal entity, Indian state, PIN code
 *   businessUnits, departments (sub-departments, head, cost centre), designations (grade, level, family)
 *   grades, jobFamilies, jobLevels, employmentTypes, costCentres
 *   positions       position master with reports-to hierarchy, headcount and vacancies
 *   employmentRules probation / confirmation / notice-period rules
 *   employees       + reporting manager, functional (matrix) manager, position
 */
class OrgSetup
{
    public const ACTIVE = ['active', 'inactive'];

    public const ENTITY_TYPES = ['Private Limited', 'Public Limited', 'One Person Company', 'LLP', 'Partnership',
        'Proprietorship', 'Section 8 Company', 'Trust', 'Society', 'Government'];

    public const EMPLOYMENT_CATEGORIES = ['Permanent', 'Probation', 'Contract', 'Consultant', 'Intern', 'Apprentice', 'Part time', 'Temporary'];

    /** Org master module keys (Organization Setup page + employee-tier privacy). */
    public const MASTERS = ['legalEntities', 'branches', 'businessUnits', 'departments', 'designations', 'grades',
        'jobFamilies', 'jobLevels', 'employmentTypes', 'costCentres', 'positions', 'employmentRules'];

    public static function ready(): bool
    {
        return SchemaCache::hasTable('positions') && SchemaCache::hasColumn('employees', 'reporting_manager_id');
    }

    public static function apply(array $defs): array
    {
        if (! self::ready()) {
            return $defs;
        }
        $status = F::statusCol('status', self::ACTIVE);
        $states = fn () => IndiaStates::names();
        $count = fn (string $table, string $column) => F::expr("(select count(*) from {$table} x where x.{$column} = t.id)", 'int');
        $employees = fn (string $column) => F::expr("(select count(*) from employees x where x.{$column} = t.id)", 'int');
        $simple = function (string $title, string $table, array $fields, array $extra = []) use ($status) {
            return array_replace([
                'title' => $title, 'table' => $table, 'fields' => $fields,
                'unique' => [['name'], ['code']], 'status' => $status,
                'formConfig' => self::formConfig($fields),
            ], $extra);
        };

        // ------------------------------------------------------------ legal entities
        $defs['legalEntities'] = $simple('Legal Entities', 'legal_entities', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'legalName' => F::col('legal_name'),
            'entityType' => F::col('entity_type', null, ['values' => self::ENTITY_TYPES]),
            'pan' => F::col('pan'),
            'tan' => F::col('tan'),
            'gstin' => F::col('gstin'),
            'cin' => F::col('cin'),
            'pfCode' => F::col('pf_code'),
            'esicCode' => F::col('esic_code'),
            'ptNumber' => F::col('pt_number'),
            'lwfNumber' => F::col('lwf_number'),
            'incorporationDate' => F::date('incorporation_date'),
            'address' => F::col('address'),
            'city' => F::col('city'),
            'state' => F::col('state', null, ['options' => $states]),
            'pincode' => F::col('pincode'),
            'branches' => $count('branches', 'legal_entity_id'),
        ], [
            'derive' => fn (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) => self::validateEntity($row, $id),
            // Phase 2 #0009: business units belong to a legal entity too
            'protect' => ['branches' => 'legal_entity_id', 'business_units' => 'legal_entity_id'],
        ]);
        $defs['legalEntities']['formConfig']['labels'] = [
            'name' => 'Display name', 'code' => 'Code', 'legalName' => 'Registered legal name', 'entityType' => 'Entity type',
            'pan' => 'PAN', 'tan' => 'TAN', 'gstin' => 'GSTIN', 'cin' => 'CIN / LLPIN', 'pfCode' => 'EPFO establishment code',
            'esicCode' => 'ESIC code', 'ptNumber' => 'Professional Tax registration', 'lwfNumber' => 'LWF registration',
            'incorporationDate' => 'Date of incorporation', 'address' => 'Registered address', 'city' => 'City',
            'state' => 'State', 'pincode' => 'PIN code',
        ];

        // ------------------------------------------------------------ branches / locations
        $defs['branches'] = $simple('Branches', 'branches', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'legalEntity' => F::ref('legal_entities', 'legal_entity_id', 'r.name', false),
            'address' => F::col('address'),
            'city' => F::col('city'),
            'state' => F::col('state', null, ['options' => $states]),
            'pincode' => F::col('zip_code'),
            'phone' => F::col('phone'),
            'email' => F::col('email'),
            'employees' => $employees('branch_id'),
            // legacy key of the old SPA form (address); kept so old clients keep working
            'description' => F::col('address'),
        ], [
            'derive' => function (array $row) {
                if (array_key_exists('state', $row)) {
                    $row['state'] = IndiaStates::state($row['state'], 'state');
                    if ($row['state']) {
                        $row['country'] = 'India';
                    }
                }
                if (array_key_exists('zip_code', $row)) {
                    $row['zip_code'] = IndiaStates::identifier('pincode', $row['zip_code'], 'pincode');
                }
                if (! empty($row['email']) && ! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages(['email' => 'Enter a valid email address.']);
                }

                return $row;
            },
            'protect' => ['employees' => 'branch_id', 'departments' => 'branch_id', 'positions' => 'branch_id'],
        ]);
        $defs['branches']['formConfig']['exclude'] = ['description'];

        // ------------------------------------------------------------ business units / cost centres / families
        $defs['businessUnits'] = $simple('Business Units', 'business_units', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            // Phase 2 #0009: the legal entity the unit belongs to (mandatory, see derive)
            'legalEntity' => F::ref('legal_entities', 'legal_entity_id', 'r.name', false),
            'head' => F::user('head_id'),
            // Phase 2 #0010: the branches the unit applies to (business_unit_branch)
            'branchList' => F::expr("(select string_agg(b.name, ', ' order by b.name) from business_unit_branch x join branches b on b.id = x.branch_id where x.business_unit_id = t.id)", null, true)
                + ['options' => self::labels('branches')],
            'departments' => $count('departments', 'business_unit_id'),
            // Phase 2 #0008: map departments from the unit's own form (departments.business_unit_id)
            'departmentList' => F::expr("(select string_agg(d.name, ', ' order by d.name) from departments d where d.business_unit_id = t.id)", null, true)
                + ['options' => self::labels('departments')],
            'description' => F::col('description'),
        ], [
            'protect' => ['departments' => 'business_unit_id'],
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                self::requireBusinessUnitEntity($row, $creating, $id);
                self::businessUnitDepartmentIds($input, $e); // unknown names → 422 before anything is written
                self::businessUnitBranchIds($row, $input, $e, $id); // unknown / other-entity branches → 422

                return $row;
            },
            'afterSave' => function (int $id, array $input, bool $creating, ModuleEngine $e) {
                $branchIds = self::businessUnitBranchIds([], $input, $e, $id, false);
                if ($branchIds !== null) { // field sent: the list becomes exactly the ticked branches
                    DB::table('business_unit_branch')->where('business_unit_id', $id)->whereNotIn('branch_id', $branchIds ?: [0])->delete();
                    $have = DB::table('business_unit_branch')->where('business_unit_id', $id)->pluck('branch_id')->map(fn ($v) => (int) $v)->all();
                    $now = now();
                    $new = array_map(fn ($b) => ['business_unit_id' => $id, 'branch_id' => $b, 'created_at' => $now, 'updated_at' => $now], array_values(array_diff($branchIds, $have)));
                    if ($new) {
                        DB::table('business_unit_branch')->insert($new);
                    }
                }
                $ids = self::businessUnitDepartmentIds($input, $e);
                if ($ids === null) {
                    return; // field not sent: leave the mapping alone
                }
                // a department belongs to one unit: unticked ones are released, ticked ones move here
                DB::table('departments')->where('business_unit_id', $id)->whereNotIn('id', $ids ?: [0])
                    ->update(['business_unit_id' => null, 'updated_at' => now()]);
                if ($ids) {
                    DB::table('departments')->whereIn('id', $ids)->update(['business_unit_id' => $id, 'updated_at' => now()]);
                }
            },
        ]);
        $defs['businessUnits']['formConfig']['labels']['departmentList'] = 'Departments';
        $defs['businessUnits']['formConfig']['labels']['branchList'] = 'Applicable branches';
        if (! SchemaCache::hasTable('business_unit_branch')) { // before the #0010 migration
            unset($defs['businessUnits']['fields']['branchList'], $defs['businessUnits']['formConfig']['labels']['branchList']);
        }
        if (SchemaCache::hasColumn('business_units', 'legal_entity_id')) {
            $defs['businessUnits']['formConfig']['labels']['legalEntity'] = 'Legal entity';
            // always shown and required; a company can't switch it off on Form Fields
            $defs['businessUnits']['formConfig']['locked'][] = 'legalEntity';
            $defs['businessUnits']['formConfig']['required'][] = 'legalEntity';
        } else { // before the #0009 migration
            unset($defs['businessUnits']['fields']['legalEntity'], $defs['businessUnits']['formConfig']['labels']['legalEntity']);
            $defs['legalEntities']['protect'] = ['branches' => 'legal_entity_id'];
        }

        $defs['costCentres'] = $simple('Cost Centres', 'cost_centers', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'departments' => $count('departments', 'cost_center_id'),
            'description' => F::col('description'),
        ], ['protect' => ['departments' => 'cost_center_id', 'positions' => 'cost_center_id']]);

        $defs['jobFamilies'] = $simple('Job Families', 'job_families', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'designations' => $count('designations', 'job_family_id'),
            'description' => F::col('description'),
        ], ['protect' => ['designations' => 'job_family_id']]);

        $defs['jobLevels'] = $simple('Job Levels', 'job_levels', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'rank' => F::ranged('rank', 1, 100, true),
            'designations' => $count('designations', 'job_level_id'),
            'description' => F::col('description'),
        ], ['protect' => ['designations' => 'job_level_id']]);

        $defs['grades'] = $simple('Grades', 'grades', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'rank' => F::ranged('rank', 1, 100, true),
            'minCtc' => F::ranged('min_ctc', 0, 999999999999),
            'maxCtc' => F::ranged('max_ctc', 0, 999999999999),
            'designations' => $count('designations', 'grade_id'),
            'description' => F::col('description'),
        ], [
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                $old = $id ? DB::table('grades')->find($id) : null;
                $min = array_key_exists('min_ctc', $row) ? $row['min_ctc'] : ($old->min_ctc ?? null);
                $max = array_key_exists('max_ctc', $row) ? $row['max_ctc'] : ($old->max_ctc ?? null);
                if ($min !== null && $max !== null && (float) $min > (float) $max) {
                    throw ValidationException::withMessages(['maxCtc' => 'Maximum CTC must be at least the minimum CTC.']);
                }

                return $row;
            },
            'protect' => ['designations' => 'grade_id', 'positions' => 'grade_id', 'employment_rules' => 'grade_id'],
        ]);
        $defs['grades']['formConfig']['labels']['minCtc'] = 'Minimum annual CTC (₹)';
        $defs['grades']['formConfig']['labels']['maxCtc'] = 'Maximum annual CTC (₹)';

        $defs['employmentTypes'] = $simple('Employment Types', 'employment_types', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'category' => F::col('category', null, ['values' => self::EMPLOYMENT_CATEGORIES]),
            'pfApplicable' => F::bool('pf_applicable'),
            'esicApplicable' => F::bool('esic_applicable'),
            'employees' => F::expr('(select count(*) from employees x where lower(x.employment_type) = lower(t.name) and x.created_by in (select u.id from users u where u.id = t.company_id or u.created_by = t.company_id))', 'int'),
            'description' => F::col('description'),
        ], ['protect' => ['employment_rules' => 'employment_type_id']]);
        $defs['employmentTypes']['formConfig']['labels']['pfApplicable'] = 'PF applicable';
        $defs['employmentTypes']['formConfig']['labels']['esicApplicable'] = 'ESIC applicable';

        // ------------------------------------------------------------ departments / designations
        $defs['departments'] = $simple('Departments', 'departments', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'parent' => F::ref('departments', 'parent_id', 'r.name', false),
            'branch' => F::ref('branches', 'branch_id', 'r.name', false),
            'businessUnit' => F::ref('business_units', 'business_unit_id', 'r.name', false),
            'head' => F::user('head_id'),
            'costCentre' => F::ref('cost_centers', 'cost_center_id', 'r.name', false),
            'employees' => $employees('department_id'),
            'description' => F::col('description'),
        ], [
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                if ($id && ! empty($row['parent_id'])) {
                    self::assertNoCycle('departments', 'parent_id', $id, (int) $row['parent_id'], 'parent', 'A department cannot sit under itself or one of its own sub-departments.');
                }

                return $row;
            },
            'protect' => ['employees' => 'department_id', 'designations' => 'department_id', 'positions' => 'department_id', 'departments' => 'parent_id'],
        ]);
        $defs['departments']['formConfig']['labels']['parent'] = 'Parent department';

        $defs['designations'] = $simple('Designations', 'designations', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'department' => F::ref('departments', 'department_id', 'r.name', false),
            'grade' => F::ref('grades', 'grade_id', 'r.name', false),
            'jobLevel' => F::ref('job_levels', 'job_level_id', 'r.name', false),
            'jobFamily' => F::ref('job_families', 'job_family_id', 'r.name', false),
            'employees' => $employees('designation_id'),
            'description' => F::col('description'),
        ], ['protect' => ['employees' => 'designation_id', 'positions' => 'designation_id']]);

        // ------------------------------------------------------------ positions
        $defs['positions'] = $simple('Positions', 'positions', [
            'name' => F::col('name'),
            'code' => F::col('code', null, ['upper' => true]),
            'designation' => F::ref('designations', 'designation_id', 'r.name', false),
            'department' => F::ref('departments', 'department_id', 'r.name', false),
            'branch' => F::ref('branches', 'branch_id', 'r.name', false),
            'grade' => F::ref('grades', 'grade_id', 'r.name', false),
            'costCentre' => F::ref('cost_centers', 'cost_center_id', 'r.name', false),
            'reportsTo' => F::ref('positions', 'reports_to_id', 'r.name', false),
            'headcount' => F::ranged('headcount', 1, 10000, true),
            'filled' => $employees('position_id'),
            'vacancies' => F::expr('greatest(t.headcount - (select count(*) from employees x where x.position_id = t.id), 0)', 'int'),
            'description' => F::col('description'),
        ], [
            'status' => F::statusCol('status', ['active', 'frozen', 'inactive']),
            'derive' => function (array $row, array $input, bool $creating, ModuleEngine $e, ?int $id = null) {
                if ($id && ! empty($row['reports_to_id'])) {
                    self::assertNoCycle('positions', 'reports_to_id', $id, (int) $row['reports_to_id'], 'reportsTo', 'A position cannot report to itself or to a position below it.');
                }
                if ($id && isset($row['headcount'])) {
                    $filled = DB::table('employees')->where('position_id', $id)->count();
                    if ((int) $row['headcount'] < $filled) {
                        throw ValidationException::withMessages(['headcount' => "Headcount cannot be below the {$filled} employee(s) already in this position."]);
                    }
                }

                return $row;
            },
            'protect' => ['employees' => 'position_id', 'positions' => 'reports_to_id'],
        ]);
        $defs['positions']['formConfig']['labels']['reportsTo'] = 'Reports to (position)';

        // ------------------------------------------------------------ probation / confirmation / notice rules
        $defs['employmentRules'] = $simple('Probation & Notice Rules', 'employment_rules', [
            'name' => F::col('name'),
            'employmentType' => F::ref('employment_types', 'employment_type_id', 'r.name', false),
            'grade' => F::ref('grades', 'grade_id', 'r.name', false),
            'probationDays' => F::ranged('probation_days', 0, 730, true),
            'maxExtensionDays' => F::ranged('max_extension_days', 0, 365, true),
            'noticeDaysProbation' => F::ranged('notice_days_probation', 0, 180, true),
            'noticeDaysConfirmed' => F::ranged('notice_days_confirmed', 0, 180, true),
            'confirmationReview' => F::bool('confirmation_review'),
            'noticeBuyout' => F::bool('notice_buyout'),
            'priority' => F::ranged('priority', 1, 999, true),
            'description' => F::col('description'),
        ], ['unique' => [['name'], ['employment_type_id', 'grade_id']]]);
        $defs['employmentRules']['formConfig']['labels'] = [
            'name' => 'Rule name', 'employmentType' => 'Employment type', 'grade' => 'Grade',
            'probationDays' => 'Probation period (days)', 'maxExtensionDays' => 'Maximum extension (days)',
            'noticeDaysProbation' => 'Notice during probation (days)', 'noticeDaysConfirmed' => 'Notice after confirmation (days)',
            'confirmationReview' => 'Confirmation needs a review', 'noticeBuyout' => 'Notice buy-out allowed',
            'priority' => 'Priority (lower applies first)', 'description' => 'Description',
        ];

        // admin setup tables: not for the employee tier
        foreach (['legalEntities', 'businessUnits', 'costCentres', 'jobFamilies', 'jobLevels', 'grades', 'employmentTypes', 'positions', 'employmentRules'] as $key) {
            $defs[$key]['employee'] = 'hidden';
        }

        return self::applyEmployees($defs);
    }

    /** Built-in configurable fields = every writable field, labelled from its key; name always required. */
    /**
     * Phase 2 #0009: a business unit must name its legal entity. Required on create, can't be
     * cleared on edit, and a unit saved before this rule (no entity) must get one on its next edit.
     */
    private static function requireBusinessUnitEntity(array $row, bool $creating, ?int $id): void
    {
        if (! SchemaCache::hasColumn('business_units', 'legal_entity_id')) {
            return; // migration not run yet
        }
        $message = 'Choose the legal entity this business unit belongs to.';
        if (array_key_exists('legal_entity_id', $row)) {
            if (empty($row['legal_entity_id'])) {
                throw ValidationException::withMessages(['legalEntity' => $message]);
            }

            return;
        }
        if ($creating || ($id && ! DB::table('business_units')->where('id', $id)->value('legal_entity_id'))) {
            throw ValidationException::withMessages(['legalEntity' => $message]);
        }
    }

    private static function formConfig(array $fields): array
    {
        $labels = [];
        foreach ($fields as $key => $spec) {
            if (in_array($spec['kind'], ['col', 'ref', 'user', 'bool'], true)) {
                $labels[$key] = ucfirst(strtolower(preg_replace('/(?<!^)[A-Z]/', ' $0', $key)));
            }
        }

        return ['labels' => $labels, 'locked' => ['name']];
    }

    /** Reporting manager, functional (matrix) manager and position on the employee master. */
    private static function applyEmployees(array $defs): array
    {
        $defs['employees']['fields']['manager'] = F::user('reporting_manager_id');
        $defs['employees']['fields']['functionalManager'] = F::user('functional_manager_id');
        $defs['employees']['fields']['position'] = F::ref('positions', 'position_id', 'r.name', false);

        $form = [];
        foreach ($defs['employees']['form'] ?? [] as $field) {
            $form[] = $field;
            if (($field['key'] ?? null) === 'location') {
                $form[] = F::field('position', 'Position', 'select', ['options' => self::labels('positions', true)]);
                $form[] = F::field('manager', 'Reporting manager', 'select', ['options' => self::people()]);
                $form[] = F::field('functionalManager', 'Functional manager (dotted line)', 'select', ['options' => self::people()]);
            }
            if (($field['key'] ?? null) === 'employmentType') {
                // company employment types when configured, otherwise the built-in list
                $fallback = $field['options'] ?? [];
                $form[array_key_last($form)]['options'] = function (ModuleEngine $e) use ($fallback) {
                    $own = self::labels('employment_types')($e);

                    return $own ?: $fallback;
                };
            }
        }
        $defs['employees']['form'] = $form;

        foreach (['create', 'update'] as $hook) {
            $inner = $defs['employees'][$hook] ?? null;
            if (! $inner) {
                continue;
            }
            $defs['employees'][$hook] = $hook === 'create'
                ? function (array $input, ModuleEngine $e) use ($inner) {
                    $structure = self::takeStructure($input);
                    $id = (int) $inner($input, $e);
                    self::saveStructure($id, $structure, $e);

                    return $id;
                }
            : function (int $id, array $input, ModuleEngine $e) use ($inner) {
                $structure = self::takeStructure($input);
                $inner($id, $input, $e);
                self::saveStructure($id, $structure, $e);
            };
        }

        return $defs;
    }

    private static function takeStructure(array &$input): array
    {
        $out = array_intersect_key($input, array_flip(['manager', 'functionalManager', 'position']));
        unset($input['manager'], $input['functionalManager'], $input['position']);

        return $out;
    }

    /** Validate and write the reporting lines / position of one employee row. */
    private static function saveStructure(int $employeeId, array $input, ModuleEngine $e): void
    {
        if (! $input) {
            return;
        }
        $employee = DB::table('employees')->find($employeeId);
        $row = [];
        foreach (['manager' => 'reporting_manager_id', 'functionalManager' => 'functional_manager_id'] as $key => $column) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            if ($e->blank($input[$key])) {
                $row[$column] = null;
                continue;
            }
            $userId = $e->resolveUser((string) $input[$key], $key);
            if ($userId === (int) $employee->user_id) {
                throw ValidationException::withMessages([$key => 'An employee cannot report to themselves.']);
            }
            if (! AccessScope::covers($e->ctx, $userId)) {
                throw ValidationException::withMessages([$key => 'That person is outside your access scope.']);
            }
            if ($column === 'reporting_manager_id') {
                // walk up the manager chain: the new manager must not report (indirectly) to this employee
                $seen = [];
                $cursor = $userId;
                while ($cursor && ! isset($seen[$cursor])) {
                    if ($cursor === (int) $employee->user_id) {
                        throw ValidationException::withMessages([$key => 'This would create a reporting loop: the manager already reports to this employee.']);
                    }
                    $seen[$cursor] = true;
                    $cursor = (int) DB::table('employees')->where('user_id', $cursor)->value('reporting_manager_id');
                }
            }
            $row[$column] = $userId;
        }
        if (array_key_exists('position', $input)) {
            if ($e->blank($input['position'])) {
                $row['position_id'] = null;
            } else {
                $positionId = $e->resolveRef(F::ref('positions', 'position_id', 'r.name', false), (string) $input['position'], 'position');
                if ($positionId !== (int) $employee->position_id) {
                    $position = DB::table('positions')->find($positionId);
                    if ($position->status !== 'active') {
                        throw ValidationException::withMessages(['position' => "Position {$position->name} is {$position->status}."]);
                    }
                    $filled = DB::table('employees')->where('position_id', $positionId)->count();
                    if ($filled >= (int) $position->headcount) {
                        throw ValidationException::withMessages(['position' => "Position {$position->name} has no vacancy ({$filled} of {$position->headcount} filled)."]);
                    }
                }
                $row['position_id'] = $positionId;
            }
        }
        if ($row) {
            DB::table('employees')->where('id', $employeeId)->update($row + ['updated_at' => now()]);
        }
    }

    /** Throw when making $parentId the parent of $id would create a loop in a self-referencing table. */
    private static function assertNoCycle(string $table, string $column, int $id, int $parentId, string $key, string $message): void
    {
        $seen = [];
        $cursor = $parentId;
        while ($cursor && ! isset($seen[$cursor])) {
            if ($cursor === $id) {
                throw ValidationException::withMessages([$key => $message]);
            }
            $seen[$cursor] = true;
            $cursor = (int) DB::table($table)->where('id', $cursor)->value($column);
        }
    }

    /** Statutory identifiers, state and GSTIN ↔ PAN / state consistency of a legal entity. */
    private static function validateEntity(array $row, ?int $id): array
    {
        foreach (['pan' => 'pan', 'tan' => 'tan', 'gstin' => 'gstin', 'cin' => 'cin', 'pf_code' => 'pf', 'esic_code' => 'esic', 'pincode' => 'pincode'] as $column => $type) {
            if (array_key_exists($column, $row)) {
                $key = ['pf_code' => 'pfCode', 'esic_code' => 'esicCode'][$column] ?? $column;
                $row[$column] = IndiaStates::identifier($type, $row[$column], $key);
            }
        }
        if (array_key_exists('state', $row)) {
            $row['state'] = IndiaStates::state($row['state'], 'state');
        }
        $old = $id ? DB::table('legal_entities')->find($id) : null;
        $gstin = array_key_exists('gstin', $row) ? $row['gstin'] : ($old->gstin ?? null);
        $pan = array_key_exists('pan', $row) ? $row['pan'] : ($old->pan ?? null);
        $state = array_key_exists('state', $row) ? $row['state'] : ($old->state ?? null);
        if ($gstin) {
            if ($pan && substr($gstin, 2, 10) !== $pan) {
                throw ValidationException::withMessages(['gstin' => 'GSTIN characters 3–12 must match the PAN.']);
            }
            if ($state && IndiaStates::gstCode($state) !== substr($gstin, 0, 2)) {
                throw ValidationException::withMessages(['gstin' => "GSTIN state code must be " . IndiaStates::gstCode($state) . " for {$state}."]);
            }
        }

        return $row;
    }

    /**
     * Phase 2 #0008: the Business Unit form's "Departments" multiselect (comma list of names) →
     * department ids of the caller's company. null when the field wasn't sent; 422 on unknown names.
     *
     * @return int[]|null
     */
    private static function businessUnitDepartmentIds(array $input, ModuleEngine $e): ?array
    {
        if (! array_key_exists('departmentList', $input)) {
            return null;
        }
        $names = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $input['departmentList'])), 'strlen')));
        if (! $names) {
            return [];
        }
        $q = DB::table('departments as r');
        $e->applyTenantScope($q, 'departments', 'r');
        $found = $q->whereIn(DB::raw('lower(r.name)'), array_map('mb_strtolower', $names))->get(['r.id', 'r.name']);
        $known = $found->map(fn ($d) => mb_strtolower($d->name))->all();
        $missing = array_filter($names, fn ($n) => ! in_array(mb_strtolower($n), $known, true));
        if ($missing) {
            throw ValidationException::withMessages(['departmentList' => 'Unknown department: ' . implode(', ', $missing) . '.']);
        }

        return $found->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
    }

    /**
     * Phase 2 #0010: branch ids for the unit's "Applicable branches" (null = field not sent).
     * Unknown names → 422. With $validate, every branch must belong to the unit's legal entity
     * (branches without a legal entity are accepted), and changing the unit's legal entity is
     * refused while branches of the old entity are still mapped.
     */
    private static function businessUnitBranchIds(array $row, array $input, ModuleEngine $e, ?int $id, bool $validate = true): ?array
    {
        if (! SchemaCache::hasTable('business_unit_branch')) {
            return null;
        }
        $sent = array_key_exists('branchList', $input);
        $ids = null;
        $branches = collect();
        if ($sent) {
            $names = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $input['branchList'])), 'strlen')));
            if ($names) {
                $q = DB::table('branches as r');
                $e->applyTenantScope($q, 'branches', 'r');
                $branches = $q->whereIn(DB::raw('lower(r.name)'), array_map('mb_strtolower', $names))->get(['r.id', 'r.name', 'r.legal_entity_id']);
                $known = $branches->map(fn ($b) => mb_strtolower($b->name))->all();
                $missing = array_filter($names, fn ($n) => ! in_array(mb_strtolower($n), $known, true));
                if ($missing) {
                    throw ValidationException::withMessages(['branchList' => 'Unknown branch: ' . implode(', ', $missing) . '.']);
                }
            }
            $ids = $branches->pluck('id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        }
        if (! $validate || ! SchemaCache::hasColumn('business_units', 'legal_entity_id')) {
            return $ids;
        }
        $entity = array_key_exists('legal_entity_id', $row) ? $row['legal_entity_id']
            : ($id ? DB::table('business_units')->where('id', $id)->value('legal_entity_id') : null);
        if (! $entity) {
            return $ids; // the legal entity rule (#0009) reports this
        }
        if (! $sent) {
            if (! $id || ! array_key_exists('legal_entity_id', $row)) {
                return null;
            }
            // legal entity changed: the branches already mapped must still fit
            $branches = DB::table('business_unit_branch as x')->join('branches as b', 'b.id', '=', 'x.branch_id')
                ->where('x.business_unit_id', $id)->get(['b.name', 'b.legal_entity_id']);
        }
        $wrong = $branches->filter(fn ($b) => $b->legal_entity_id && (int) $b->legal_entity_id !== (int) $entity)->pluck('name')->sort()->values()->all();
        if ($wrong) {
            $entityName = DB::table('legal_entities')->where('id', $entity)->value('name');
            throw ValidationException::withMessages(['branchList' => sprintf(
                '%s %s not under %s. Pick branches of the unit\'s legal entity.',
                implode(', ', $wrong), count($wrong) === 1 ? 'is' : 'are', $entityName
            )]);
        }

        return $ids;
    }

    /** Option labels of a tenant-scoped table (optionally only active rows). */
    private static function labels(string $table, bool $activeOnly = false): \Closure
    {
        return function (ModuleEngine $e) use ($table, $activeOnly) {
            $q = DB::table("{$table} as r");
            $e->applyTenantScope($q, $table, 'r');
            if ($activeOnly && SchemaCache::hasColumn($table, 'status')) {
                $q->where('r.status', 'active');
            }

            return $q->orderBy('r.name')->limit(500)->pluck('r.name')->filter()->unique()->values()->all();
        };
    }

    private static function people(): \Closure
    {
        return function (ModuleEngine $e) {
            $q = DB::table('users')->whereIn('id', $e->ctx->companyUserIds)->where('type', '!=', 'superadmin')
                ->where('status', 'active');
            if (($allowed = AccessScope::allowedUserIds($e->ctx)) !== null) {
                $q->whereIn('id', $allowed ?: [0]);
            }

            return $q->orderBy('name')->limit(500)->pluck('name')->all();
        };
    }
}
