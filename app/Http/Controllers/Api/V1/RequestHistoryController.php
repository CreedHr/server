<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\RequestHistory;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 2, row 141 — employee-wise request history (audit trail of requests):
 *   GET /reports/request-history                 list + totals; filters employee, type, status, from, to, dateBasis
 *   GET /reports/request-history/export          the complete filtered history as CSV
 *   GET /reports/request-history/{type}/{id}     one request with its status timeline
 */
class RequestHistoryController extends Controller
{
    private const FILTERS = ['employee', 'type', 'status', 'from', 'to', 'dateBasis'];

    private function ctx(Request $request): ApiContext
    {
        if (! RequestHistory::ready()) {
            throw new HttpException(503, 'The request history is not installed yet. Run the database migrations.');
        }

        return new ApiContext($request->user());
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $pageSize = min(100, max(5, (int) $request->input('pageSize', 25)));
        $page = max(1, (int) $request->input('page', 1));

        return response()->json(RequestHistory::page($ctx, $request->only(self::FILTERS), $page, $pageSize));
    }

    public function export(Request $request): Response
    {
        $ctx = $this->ctx($request);
        $csv = RequestHistory::csv($ctx, $request->only(self::FILTERS));
        AuditLog::record('export', 'requestHistory', null, 'Exported the request history', array_filter($request->only(self::FILTERS)), $ctx->user, $ctx->companyId);
        $name = 'request-history-' . now()->format('Y-m-d') . '.csv';

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }

    public function show(Request $request, string $type, int $id): JsonResponse
    {
        return response()->json(RequestHistory::detail($this->ctx($request), $type, $id));
    }
}
