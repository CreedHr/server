<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\Privacy;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Privacy & data governance (Sections L, N): notice and consents, retention schedule, my data,
 * data quality and the data inventory. Requests are the `privacyRequests` module.
 */
class PrivacyController extends Controller
{
    private function member(Request $request): ApiContext
    {
        $ctx = new ApiContext($request->user());
        if (! $ctx->companyId || $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Privacy settings belong to a company account.');
        }

        return $ctx;
    }

    /** Company owner, or HR who can edit employees. */
    private function admin(Request $request): ApiContext
    {
        $ctx = $this->member($request);
        $ok = ! $ctx->isEmployee() && ($ctx->tier === 'company'
            || (new \App\Api\ModuleEngine($ctx, 'employees', \App\Api\ModuleRegistry::get('employees')))->allows('update'));
        if (! $ok) {
            throw new HttpException(403, 'Only the company admin or HR can manage privacy and data governance.');
        }

        return $ctx;
    }

    // ------------------------------------------------------------------ everyone

    /** GET /privacy/me — the notice, whether I acknowledged the current version, my choices */
    public function me(Request $request): JsonResponse
    {
        $ctx = $this->member($request);
        $n = Privacy::notice($ctx->companyId);
        $c = Privacy::consentOf($ctx->companyId, $ctx->user->id);

        return response()->json([
            'notice' => $n['version'] ? $n : null,
            'accepted' => $c && (int) $c->notice_version === $n['version'],
            'acceptedAt' => $c->accepted_at ?? null,
            'acceptedVersion' => $c ? (int) $c->notice_version : null,
            'choices' => $c ? json_decode((string) $c->choices, true) : [],
            'requestTypes' => collect(Privacy::REQUEST_TYPES)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values(),
        ]);
    }

    /** POST /privacy/accept {choices} — acknowledge the current notice (and update choices) */
    public function accept(Request $request): JsonResponse
    {
        $ctx = $this->member($request);
        Privacy::accept($ctx->companyId, $ctx->user, (array) $request->input('choices', []), $request->ip());

        return response()->json(['message' => 'Thank you. Your choices are saved.']);
    }

    /** GET /privacy/my-data — zip of everything held about me */
    public function myData(Request $request): Response
    {
        $ctx = $this->member($request);
        \App\Api\SupportAccess::deny($ctx, 'download personal data');

        return response(Privacy::myData($ctx->user, $ctx->companyId), 200, [
            'Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="my-data-' . now()->format('Y-m-d') . '.zip"', 'Cache-Control' => 'no-store',
        ]);
    }

    // ------------------------------------------------------------------ admin

    /** GET /privacy/admin — overview for the Privacy & data page */
    public function overview(Request $request): JsonResponse
    {
        $ctx = $this->admin($request);
        $open = DB::table('privacy_requests')->where('company_id', $ctx->companyId)->whereIn('status', ['open', 'in_progress']);

        return response()->json([
            'notice' => Privacy::notice($ctx->companyId),
            'consents' => Privacy::consentReport($ctx),
            'retention' => Privacy::rules($ctx->companyId),
            'preview' => Privacy::preview($ctx->companyId),
            'requests' => ['open' => (clone $open)->count(), 'overdue' => (clone $open)->where('due_date', '<', now()->toDateString())->count()],
            'quality' => Privacy::quality($ctx),
            'inventory' => Privacy::inventory($ctx->companyId),
            'runs' => DB::table('retention_runs')->where('company_id', $ctx->companyId)->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    /** PUT /privacy/notice {text, consents, requestDays} */
    public function saveNotice(Request $request): JsonResponse
    {
        $ctx = $this->admin($request);
        $n = Privacy::publishNotice($ctx->companyId, (string) $request->input('text', ''), (array) $request->input('consents', []), (int) $request->input('requestDays', 30), $ctx->user);

        return response()->json(['message' => "Privacy notice version {$n['version']} published", 'notice' => $n]);
    }

    /** PUT /privacy/retention {rules: {key: {enabled, months}}} */
    public function saveRetention(Request $request): JsonResponse
    {
        $ctx = $this->admin($request);
        $rules = Privacy::saveRules($ctx->companyId, (array) $request->input('rules', []), $ctx->user);

        return response()->json(['message' => 'Retention schedule saved', 'retention' => $rules, 'preview' => Privacy::preview($ctx->companyId)]);
    }

    /** POST /privacy/retention/{rule}/run — run one enabled rule now */
    public function runRule(Request $request, string $rule): JsonResponse
    {
        $ctx = $this->admin($request);
        if (! isset(Privacy::RULES[$rule])) {
            throw new HttpException(404, 'Unknown rule.');
        }
        $enabled = collect(Privacy::rules($ctx->companyId))->firstWhere('key', $rule)['enabled'];
        if (! $enabled) {
            throw \Illuminate\Validation\ValidationException::withMessages(['_' => 'Switch the rule on and save before running it.']);
        }
        $done = Privacy::runRetention($ctx->companyId, $rule, $ctx->user->name);

        return response()->json(['message' => ($done[$rule] ?? 0) . ' records ' . Privacy::RULES[$rule][2], 'retention' => Privacy::rules($ctx->companyId), 'preview' => Privacy::preview($ctx->companyId)]);
    }

    /** GET /privacy/quality?check= */
    public function quality(Request $request): JsonResponse
    {
        return response()->json(Privacy::quality($this->admin($request), $request->query('check')));
    }

    // ------------------------------------------------------------------ health (public, for uptime monitors)

    /** GET /health — liveness and dependency checks, no data */
    public function health(): JsonResponse
    {
        $checks = [];
        $t = microtime(true);
        try {
            DB::select('select 1');
            $checks['database'] = ['ok' => true, 'ms' => round((microtime(true) - $t) * 1000, 1)];
        } catch (\Throwable) {
            $checks['database'] = ['ok' => false];
        }
        try {
            \Illuminate\Support\Facades\Cache::put('health-check', 1, 10);
            $checks['cache'] = ['ok' => \Illuminate\Support\Facades\Cache::get('health-check') === 1];
        } catch (\Throwable) {
            $checks['cache'] = ['ok' => false];
        }
        $checks['storage'] = ['ok' => is_writable(storage_path('app'))];
        $checks['queue'] = ['ok' => true, 'failedJobs' => \Illuminate\Support\Facades\Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null];
        $ok = collect($checks)->every(fn ($c) => $c['ok']);

        return response()->json(['status' => $ok ? 'ok' : 'degraded', 'time' => now()->toIso8601String(), 'checks' => $checks], $ok ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
