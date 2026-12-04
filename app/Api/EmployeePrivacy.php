<?php

namespace App\Api;

/**
 * Employee-tier privacy rules, applied after every other definition hook.
 *
 * An employee may read a module unless it is `hidden`, and rows are only narrowed to their own
 * when the table links to users through `employee_id`. Without these rules an employee could read
 * company-wide assets, meeting rosters/minutes and the HR/recruitment setup tables.
 *
 *   - HIDDEN: admin configuration that has nothing to do with the employee's own work.
 *   - scopes: modules that are useful to employees but must only show their own rows.
 */
class EmployeePrivacy
{
    /** Admin-only setup tables: invisible to the employee tier. */
    private const HIDDEN = [
        'assetMaintenance', 'assetDepreciation', 'assetTypes',
        'contractTemplates', 'documentTemplates', 'offerTemplates',
        'jobCategories', 'jobTypes', 'jobLocations', 'candidateSources', 'pipelines', 'colleges',
        'interviewTypes', 'vendors', 'onboardingChecklists', 'checklistItems',
        'awardTypes', 'contractTypes', 'documentTypes', 'goalTypes', 'trainingTypes',
        'indicatorCategories', 'meetingTypes', 'meetingRooms', 'attendancePolicies',
    ];

    public static function apply(array $defs): array
    {
        foreach (self::HIDDEN as $key) {
            if (isset($defs[$key])) {
                $defs[$key]['employee'] = 'hidden';
            }
        }

        // assets: only what is currently assigned to the employee
        if (isset($defs['assets'])) {
            $defs['assets']['scope'] = self::employeeScope(function ($q, int $uid) {
                $q->whereExists(fn ($x) => $x->from('asset_assignments as aa')
                    ->whereColumn('aa.asset_id', 't.id')->where('aa.employee_id', $uid)->whereNull('aa.checkin_date'));
            });
        }

        // meeting rosters and minutes: only for meetings the employee organises or attends
        $inMyMeetings = function ($q, int $uid) {
            $q->whereExists(fn ($x) => $x->from('meetings as m')->whereColumn('m.id', 't.meeting_id')
                ->where(fn ($w) => $w->where('m.organizer_id', $uid)
                    ->orWhereExists(fn ($y) => $y->from('meeting_attendees as ma2')
                        ->whereColumn('ma2.meeting_id', 'm.id')->where('ma2.user_id', $uid))));
        };
        foreach (['meetingAttendees', 'meetingMinutes'] as $key) {
            if (isset($defs[$key])) {
                $defs[$key]['scope'] = self::employeeScope($inMyMeetings);
            }
        }

        return $defs;
    }

    /** Tenant scope for everyone, plus `$narrow` for the employee tier. */
    private static function employeeScope(\Closure $narrow): \Closure
    {
        return function ($q, ModuleEngine $e) use ($narrow) {
            $e->applyTenantScope($q, $e->table(), 't');
            if ($e->ctx->isEmployee()) {
                $narrow($q, (int) $e->ctx->user->id);
            }
        };
    }
}
