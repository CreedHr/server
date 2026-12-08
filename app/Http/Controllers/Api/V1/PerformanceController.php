<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Api\Performance;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Performance operations:
 *   GET  /performance/appraisals/{id}          the review form: goals, competencies, ratings and comments the caller may see
 *   POST /performance/appraisals/{id}/review   {role: self|manager|skip|hod, ratings:[{type,id,rating,comment}], comments,
 *                                              overallRating, potential, recommendation, incrementPercent, draft}
 *   GET  /performance/calibration?cycle=       distribution vs bell curve, 9-box, departments (HR)
 *   GET  /analytics/workforce                  headcount, diversity, age, tenure, joining / exit trends, attrition,
 *                                              absenteeism, leave trend and liability, salary cost, overtime, time to fill
 */
class PerformanceController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        if (! Performance::ready()) {
            throw new HttpException(503, 'Performance management is not installed yet. Run the database migrations.');
        }
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || ! $ctx->companyId) {
            throw new HttpException(403, 'Performance data belongs to the client. The platform cannot open it.');
        }

        return $ctx;
    }

    private function appraisal(ApiContext $ctx, int $id): void
    {
        $engine = new ModuleEngine($ctx, 'performance', ModuleRegistry::get('performance'));
        $engine->authorize('read');
        $engine->find($id);   // tenant + reviewer scope, 404 otherwise
        if (! DB::table('employee_reviews')->where('id', $id)->whereNotNull('stage')->exists()) {
            throw new HttpException(404, 'This review was not created by a review cycle.');
        }
    }

    private function hr(ApiContext $ctx): void
    {
        if ($ctx->support || $ctx->isEmployee() || ($ctx->isStaff() && ! $ctx->can(['edit-employee-reviews', 'manage-any-employee-reviews', 'view-employee-reviews']))) {
            throw new HttpException(403, 'This view is for HR.');
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->appraisal($ctx, $id);

        return response()->json(Performance::detail($id, $ctx));
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->appraisal($ctx, $id);
        $role = (string) $request->input('role');
        $message = Performance::submit($id, $role, $request->only(['ratings', 'comments', 'overallRating', 'potential', 'recommendation', 'incrementPercent', 'draft']), $ctx);
        if (! $request->boolean('draft')) {
            AuditLog::record('action', 'performance', $id, "Appraisal #{$id}: {$role} review submitted", [], $ctx->user, $ctx->companyId);
        }

        return response()->json(['message' => $message, 'appraisal' => Performance::detail($id, $ctx)]);
    }

    public function calibration(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->hr($ctx);
        $engine = new ModuleEngine($ctx, 'reviewCycles', ModuleRegistry::get('reviewCycles'));
        $cycle = (int) $request->query('cycle', 0);
        if (! $cycle) {
            $q = $engine->baseQuery()->orderByRaw("case t.phase when 'calibration' then 0 when 'review' then 1 when 'goal_setting' then 2 else 3 end")->orderByDesc('t.id');
            $cycle = (int) $q->value('t.id');
        }
        if (! $cycle) {
            return response()->json(['cycle' => null]);
        }
        $engine->find($cycle);

        return response()->json(Performance::calibration($cycle, $ctx));
    }

    public function workforce(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if ($ctx->support || $ctx->isEmployee() || ($ctx->isStaff() && ! $ctx->can(['view-employees', 'manage-employees', 'manage-any-employees']))) {
            throw new HttpException(403, 'Workforce analytics are for HR and managers.');
        }

        return response()->json(Performance::workforce($ctx));
    }
}
