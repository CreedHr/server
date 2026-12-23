<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\ChangeHistory;
use App\Api\ModuleEngine;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Change history: one record's timeline, and the company-wide feed of data changes. */
class HistoryController extends Controller
{
    /** GET /modules/{module}/{id}/history — anyone who can open the record; hidden fields left out */
    public function record(Request $request, string $module, int $id): JsonResponse
    {
        $engine = ModuleEngine::make(new ApiContext($request->user()), $module);
        $engine->authorize('read');

        return response()->json(['items' => ChangeHistory::forRecord($engine, $id)]);
    }

    /** GET /audit-logs/changes — company admin or "view audit logs" permission */
    public function feed(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || ! $ctx->companyId || ! ($ctx->tier === 'company' || ($ctx->isStaff() && $ctx->can('view-audit-logs')))) {
            throw new HttpException(403, 'You are not allowed to view the change history.');
        }

        return response()->json(ChangeHistory::feed($ctx, $request->only(['page', 'pageSize', 'table', 'userId', 'op', 'dateFrom', 'dateTo', 'search'])));
    }
}
