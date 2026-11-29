<?php

namespace Modules\Recruitment\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;

abstract class RecruitmentController extends Controller
{
    protected function ensureTenantAccess(?Model $model): ?RedirectResponse
    {
        if (! $model) {
            return redirect()->back()->with('error', __('Record not found.'));
        }

        $belongs = false;

        if ($model->company_id && companyId()) {
            $belongs = (int) $model->company_id === (int) companyId();
        } elseif ($model->created_by) {
            $belongs = in_array($model->created_by, getCompanyAndUsersId());
        }

        if (! $belongs) {
            return redirect()->back()->with('error', __('You do not have permission to access this record.'));
        }

        return null;
    }

    protected function filtersFromRequest(\Illuminate\Http\Request $request, array $extra = []): array
    {
        return array_merge($request->only([
            'search', 'status', 'priority', 'per_page', 'sort_by', 'sort_dir',
            'job_posting_id', 'pipeline_id', 'current_stage_id', 'source_id',
            'is_published', 'work_mode', 'department_id', 'candidate_id', 'scheduled_date',
        ]), $extra);
    }
}
