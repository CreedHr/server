<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\Lifecycle;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** GET /lifecycle/exit-analytics?months=12 — attrition, reasons, departments, months, tenure, retention. */
class LifecycleController extends Controller
{
    public function exitAnalytics(Request $request): JsonResponse
    {
        if (! Lifecycle::ready()) {
            throw new HttpException(503, 'Employee lifecycle is not installed yet. Run the database migrations.');
        }
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || $ctx->isEmployee()) {
            throw new HttpException(403, 'Exit analytics are for company administrators.');
        }
        (new ModuleEngine($ctx, 'separations', ModuleRegistry::get('separations')))->authorize('read');
        $months = max(1, min(36, (int) $request->query('months', 12)));

        return response()->json(Lifecycle::exitAnalytics($ctx, $months));
    }
}
