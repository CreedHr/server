<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AssetManagement;
use App\Api\AuditLog;
use App\Api\SupportAccess;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Asset operations:
 *   GET /assets/dashboard        inventory by status / type, cost and book value, overdue returns, expiries, open requests
 *   GET /assets/reports/{type}   register, allocations, overdue, expiring, depreciation, damages, verification (CSV)
 */
class AssetController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        if (! AssetManagement::ready()) {
            throw new HttpException(503, 'Asset management is not installed yet. Run the database migrations.');
        }
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || ! $ctx->companyId) {
            throw new HttpException(403, 'Assets belong to the client. The platform cannot open them.');
        }
        if ($ctx->isEmployee() || ($ctx->isStaff() && ! $ctx->can(['view-assets', 'manage-any-assets', 'assign-assets']))) {
            throw new HttpException(403, 'This view is for the asset team.');
        }

        return $ctx;
    }

    public function dashboard(Request $request): JsonResponse
    {
        return response()->json(AssetManagement::dashboard($this->ctx($request)));
    }

    public function report(Request $request, string $type)
    {
        $ctx = $this->ctx($request);
        SupportAccess::deny($ctx, 'export asset reports');
        if (! in_array($type, AssetManagement::REPORTS, true)) {
            throw new HttpException(404, 'Unknown report.');
        }
        [$name, $csv] = AssetManagement::report($ctx, $type);
        AuditLog::record('export', 'assets', null, "Asset report {$type}", [], $ctx->user, $ctx->companyId);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }
}
