<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\Bi;
use App\Api\Tenants;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Reports & BI (Section I): boards, drill-through, KPI targets and the Power BI / Excel feed.
 */
class BiController extends Controller
{
    private function filters(Request $request): array
    {
        return $request->only(['months', 'department', 'branch']);
    }

    /** Company owner, or staff who can edit employees, manage targets and the data feed. */
    private function canManage(ApiContext $ctx): bool
    {
        return $ctx->companyId && ! $ctx->isSuperAdmin() && ! $ctx->isEmployee()
            && ($ctx->tier === 'company' || (new \App\Api\ModuleEngine($ctx, 'employees', \App\Api\ModuleRegistry::get('employees')))->allows('update'));
    }

    /** GET /bi/boards */
    public function boards(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if (! $ctx->companyId || $ctx->isSuperAdmin() || $ctx->isEmployee()) {
            throw new HttpException(403, 'Reports & BI are for company admins, HR and managers.');
        }
        $opts = fn (string $table) => DB::table($table)->whereIn('created_by', $ctx->companyUserIds)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name])->all();

        return response()->json([
            'boards' => Bi::boards($ctx),
            'filters' => ['departments' => $opts('departments'), 'branches' => $opts('branches')],
            'targets' => Bi::targets($ctx->companyId),
            'targetDefs' => collect(Bi::TARGETS)->map(fn ($v, $k) => ['key' => $k, 'label' => $v[0], 'better' => $v[1]])->values(),
            'canManage' => $this->canManage($ctx),
        ]);
    }

    /** GET /bi/boards/{board} */
    public function board(Request $request, string $board): JsonResponse
    {
        return response()->json((new Bi(new ApiContext($request->user()), $this->filters($request)))->board($board));
    }

    /** GET /bi/drill/{metric} */
    public function drill(Request $request, string $metric): JsonResponse
    {
        return response()->json((new Bi(new ApiContext($request->user()), $this->filters($request)))
            ->drill($metric, $request->only(['month', 'department', 'departmentName', 'status'])));
    }

    /** PUT /bi/targets */
    public function saveTargets(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if (! $this->canManage($ctx)) {
            throw new HttpException(403, 'Only the company admin or HR can set KPI targets.');
        }

        return response()->json(['message' => 'KPI targets saved', 'targets' => Bi::saveTargets($ctx->companyId, (array) $request->input('targets', []))]);
    }

    // ------------------------------------------------------------------ Power BI / Excel feed

    private function feedInfo(int $companyId): array
    {
        $created = DB::table('settings')->where('user_id', $companyId)->where('key', 'bi_feed_created')->value('value');
        $base = rtrim(url('/api/v1/public/bi-feed'), '/');

        return [
            'enabled' => (bool) DB::table('settings')->where('user_id', $companyId)->where('key', 'bi_feed_token')->value('value'),
            'createdAt' => $created,
            'datasets' => collect(Bi::DATASETS)->filter(fn ($d) => \App\Api\Billing::planAllows($companyId, $d[1]))
                ->map(fn ($d, $k) => ['key' => $k, 'label' => $d[0], 'url' => "{$base}/{$k}", 'csv' => "{$base}/{$k}?format=csv"])->values()->all(),
        ];
    }

    /** GET /bi/feed */
    public function feed(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if (! $this->canManage($ctx)) {
            throw new HttpException(403, 'Only the company admin or HR can manage the data feed.');
        }

        return response()->json($this->feedInfo($ctx->companyId));
    }

    /** POST /bi/feed — creates or replaces the feed key; the key is shown only in this response. */
    public function rotateFeed(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if (! $this->canManage($ctx)) {
            throw new HttpException(403, 'Only the company admin or HR can manage the data feed.');
        }
        $token = 'ccbi_' . Str::random(40);
        foreach (['bi_feed_token' => hash('sha256', $token), 'bi_feed_created' => now()->toIso8601String()] as $key => $value) {
            DB::table('settings')->updateOrInsert(['user_id' => $ctx->companyId, 'key' => $key], ['value' => $value, 'updated_at' => now(), 'created_at' => now()]);
        }
        \App\Api\AuditLog::record('bi_feed_key', 'bi', $ctx->companyId, 'Power BI / Excel feed key created', [], $ctx->user, $ctx->companyId);

        return response()->json(['message' => 'Feed key created. Copy it now: it is not shown again.', 'token' => $token] + $this->feedInfo($ctx->companyId));
    }

    /** DELETE /bi/feed */
    public function revokeFeed(Request $request): JsonResponse
    {
        $ctx = new ApiContext($request->user());
        if (! $this->canManage($ctx)) {
            throw new HttpException(403, 'Only the company admin or HR can manage the data feed.');
        }
        DB::table('settings')->where('user_id', $ctx->companyId)->whereIn('key', ['bi_feed_token', 'bi_feed_created'])->delete();
        \App\Api\AuditLog::record('bi_feed_revoked', 'bi', $ctx->companyId, 'Power BI / Excel feed key revoked', [], $ctx->user, $ctx->companyId);

        return response()->json(['message' => 'Feed switched off. Reports using the old key stop refreshing.']);
    }

    /**
     * GET /public/bi-feed/{dataset}?key=… (or header "Authorization: Bearer …")
     * JSON `{"value": [...]}` for Power BI / Excel "From Web", or `?format=csv`.
     */
    public function publicFeed(Request $request, string $dataset): Response
    {
        $token = (string) ($request->bearerToken() ?: $request->query('key', ''));
        $companyId = $token !== '' && str_starts_with($token, 'ccbi_')
            ? DB::table('settings')->where('key', 'bi_feed_token')->where('value', hash('sha256', $token))->value('user_id') : null;
        $company = $companyId ? DB::table('users')->where('id', $companyId)->where('type', 'company')->first() : null;
        if (! $company) {
            return response()->json(['message' => 'Invalid or revoked feed key.'], 401);
        }
        if (Tenants::ready() && Tenants::state($company) !== 'active') {
            return response()->json(['message' => 'This company account is not active.'], 403);
        }
        if (\App\Api\Billing::expired($company)) {
            return response()->json(['message' => 'The company plan has expired.'], 402);
        }
        $rows = Bi::dataset((int) $companyId, $dataset);

        if ($request->query('format') === 'csv') {
            $out = fopen('php://temp', 'w+');
            fwrite($out, "\xEF\xBB\xBF");
            if ($rows) {
                fputcsv($out, array_keys($rows[0]), ',', '"', '');
                foreach ($rows as $r) {
                    fputcsv($out, array_map(fn ($v) => is_bool($v) ? ($v ? 'Yes' : 'No') : (is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v) ? "'" . $v : $v), array_values($r)), ',', '"', '');
                }
            }
            rewind($out);

            return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "inline; filename=\"{$dataset}.csv\"", 'Cache-Control' => 'no-store']);
        }

        return response()->json(['dataset' => $dataset, 'generatedAt' => now()->toIso8601String(), 'value' => $rows], 200, ['Cache-Control' => 'no-store']);
    }
}
