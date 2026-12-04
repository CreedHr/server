<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\IntegrationLog;
use App\Models\IntegrationProvider;
use App\Models\NotificationLog;
use App\Models\NotificationTemplate;
use App\Models\WebhookEndpoint;
use App\Models\WebhookLog;
use App\Services\Integrations\IntegrationManager;
use App\Services\Integrations\IntegrationRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Company-owned third-party integrations (Settings → Integrations).
 *
 *   GET    /integrations                    catalog + connections + plan limits + logs summary
 *   POST   /integrations                    {provider_slug, name?, status?, values:{}}
 *   PUT    /integrations/{id}               edit values / activate / deactivate
 *   DELETE /integrations/{id}               disconnect (soft delete)
 *   POST   /integrations/{id}/test          {to?} connection test, optional real test message
 *   GET    /integrations/logs               integration + notification delivery logs
 *   GET    /integrations/templates          notification templates (company overrides + defaults)
 *   PUT    /integrations/templates          upsert a company template
 *   DELETE /integrations/templates/{key}/{channel}
 *   GET    /integrations/webhooks           outbound signed webhooks + delivery logs
 *   POST   /integrations/webhooks           {name,url,events[],secret?}
 *   PUT    /integrations/webhooks/{id}      {status}
 *   DELETE /integrations/webhooks/{id}
 *   GET    /integrations/plans              super admin: plan → allowed categories / limits
 *   PUT    /integrations/plans/{plan}       super admin: update plan gating
 *
 * Secrets are write-only: reads return a mask, saving a mask keeps the stored value.
 */
class IntegrationController extends Controller
{
    private function ctx(Request $request): ApiContext
    {
        return new ApiContext($request->user());
    }

    /** Company owner / super admin always; HR or custom roles need the integrations permission. */
    private function authorizeAdmin(ApiContext $ctx, bool $write = false): void
    {
        if ($ctx->isEmployee()) {
            throw new HttpException(403, 'Only administrators can manage integrations.');
        }
        if ($ctx->tier === 'staff') {
            $needed = $write ? 'manage-integrations' : ['view-integrations', 'manage-integrations'];
            if (! $ctx->can($needed)) {
                throw new HttpException(403, 'You do not have permission to manage integrations.');
            }
        }
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx);
        $owner = IntegrationManager::ownerId($ctx);
        $allowed = IntegrationManager::allowedCategories($ctx);

        $categories = [];
        foreach (IntegrationRegistry::categories() as $key => $meta) {
            $providers = IntegrationRegistry::providers($key)->map(fn (IntegrationProvider $p) => [
                'slug' => $p->slug,
                'name' => $p->name,
                'vendor' => $p->vendor,
                'description' => $p->description,
                'capabilities' => $p->capabilities,
                'docs_url' => $p->docs_url,
                'fields' => $p->fields,
            ])->all();
            $categories[] = [
                'key' => $key,
                'label' => $meta['label'] ?? ucfirst($key),
                'description' => $meta['description'] ?? '',
                'channel' => $meta['channel'] ?? $key,
                'allowed' => in_array($key, $allowed, true),
                'providers' => $providers,
            ];
        }

        $connections = IntegrationManager::connections($ctx)->map(fn (Integration $i) => [
            'id' => $i->id,
            'provider_slug' => $i->provider?->slug,
            'provider_name' => $i->provider?->name,
            'category' => $i->provider?->category,
            'channel' => $i->provider ? IntegrationRegistry::channelOf($i->provider) : null,
            'name' => $i->name,
            'status' => $i->status,
            'is_platform' => (bool) $i->is_platform,
            'usage_count' => (int) $i->usage_count,
            'last_tested_at' => $i->last_tested_at?->toIso8601String(),
            'last_test_status' => $i->last_test_status,
            'last_error' => $i->last_error,
            'values' => IntegrationManager::maskedValues($i),
        ])->values()->all();

        $since = now()->subDays(7);
        $stats = [
            'notifications_sent' => NotificationLog::where('company_id', $owner)->where('status', 'sent')->where('created_at', '>=', $since)->count(),
            'notifications_failed' => NotificationLog::where('company_id', $owner)->where('status', 'failed')->where('created_at', '>=', $since)->count(),
            'notifications_skipped' => NotificationLog::where('company_id', $owner)->where('status', 'skipped')->where('created_at', '>=', $since)->count(),
            'retries_due' => NotificationLog::where('company_id', $owner)->where('status', 'failed')
                ->where('attempts', '<', 3)->whereNotNull('next_retry_at')->where('next_retry_at', '<=', now())->count(),
            'provider_calls_failed' => IntegrationLog::where('company_id', $owner)->where('status', 'failed')->where('created_at', '>=', $since)->count(),
        ];

        return response()->json([
            'categories' => $categories,
            'connections' => $connections,
            'plan' => IntegrationManager::planSummary($ctx),
            'stats' => $stats,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx, true);
        $data = $request->validate([
            'provider_slug' => 'required|string|max:64',
            'name' => 'nullable|string|max:120',
            'status' => 'nullable|in:active,inactive',
            'values' => 'array',
        ]);

        $integration = IntegrationManager::save($ctx, $data);

        return response()->json([
            'message' => "{$integration->provider->name} saved.",
            'connection' => $this->connection($integration),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx, true);
        $integration = $this->find($ctx, $id);
        $data = $request->validate([
            'name' => 'nullable|string|max:120',
            'status' => 'nullable|in:active,inactive',
            'values' => 'array',
        ]);
        $integration = IntegrationManager::save($ctx, $data, $integration);

        return response()->json([
            'message' => "{$integration->provider->name} updated.",
            'connection' => $this->connection($integration),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx, true);
        $this->find($ctx, $id)->delete();

        return response()->json(null, 204);
    }

    public function test(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx, true);
        $integration = $this->find($ctx, $id);
        $data = $request->validate(['to' => 'nullable|string|max:255']);

        $result = IntegrationManager::test($ctx, $integration, $data['to'] ?? null);

        return response()->json([
            'ok' => (bool) $result['ok'],
            'message' => (string) $result['message'],
            'connection' => $this->connection($integration->fresh(['provider'])),
        ], $result['ok'] ? 200 : 422);
    }

    public function logs(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx);
        $owner = IntegrationManager::ownerId($ctx);

        $attempts = IntegrationLog::where('company_id', $owner)->orderByDesc('id')->limit(100)->get()
            ->map(fn (IntegrationLog $l) => [
                'id' => $l->id, 'category' => $l->category, 'provider' => $l->provider, 'channel' => $l->channel,
                'event' => $l->event, 'recipient' => $l->recipient, 'status' => $l->status,
                'attempt' => $l->attempt, 'http_status' => $l->http_status, 'error' => $l->error,
                'duration_ms' => $l->duration_ms, 'meta' => $l->meta, 'created_at' => $l->created_at?->toIso8601String(),
            ])->all();

        $notifications = NotificationLog::where('company_id', $owner)->orderByDesc('id')->limit(50)->get()
            ->map(fn (NotificationLog $n) => [
                'id' => $n->id, 'template' => $n->template_key, 'channel' => $n->channel, 'recipient' => $n->recipient,
                'subject' => $n->subject, 'status' => $n->status, 'attempts' => $n->attempts,
                'next_retry_at' => $n->next_retry_at?->toIso8601String(), 'error' => $n->error,
                'created_at' => $n->created_at?->toIso8601String(),
            ])->all();

        $webhooks = WebhookLog::where('company_id', $owner)->orderByDesc('id')->limit(50)->get()
            ->map(fn (WebhookLog $w) => [
                'id' => $w->id, 'endpoint_id' => $w->endpoint_id, 'event' => $w->event, 'status' => $w->status,
                'http_status' => $w->http_status, 'error' => $w->error, 'created_at' => $w->created_at?->toIso8601String(),
            ])->all();

        return response()->json(['attempts' => $attempts, 'notifications' => $notifications, 'webhooks' => $webhooks]);
    }

    public function templates(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx);
        $owner = IntegrationManager::ownerId($ctx);

        $rows = NotificationTemplate::where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $owner))
            ->orderBy('key')->orderBy('channel')->get();

        $map = [];
        foreach ($rows as $row) {
            $k = $row->key . '|' . $row->channel;
            $isOverride = (int) $row->company_id === $owner && $row->company_id !== null;
            if (isset($map[$k]) && ! $isOverride) {
                continue;
            }
            $map[$k] = [
                'key' => $row->key, 'channel' => $row->channel, 'subject' => $row->subject,
                'body' => $row->body, 'is_override' => $isOverride, 'is_active' => (bool) $row->is_active,
            ];
        }

        return response()->json(['templates' => array_values($map), 'channels' => ['email', 'sms', 'whatsapp']]);
    }

    public function saveTemplate(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx, true);
        $data = $request->validate([
            'key' => 'required|string|max:80',
            'channel' => 'required|in:email,sms,whatsapp,in_app',
            'subject' => 'nullable|string|max:255',
            'body' => 'required|string|max:4000',
            'is_active' => 'boolean',
        ]);

        $template = NotificationTemplate::updateOrCreate(
            ['company_id' => IntegrationManager::ownerId($ctx), 'key' => $data['key'], 'channel' => $data['channel']],
            ['subject' => $data['subject'] ?? null, 'body' => $data['body'], 'is_active' => $data['is_active'] ?? true]
        );

        return response()->json(['message' => 'Template saved.', 'template' => $template]);
    }

    public function deleteTemplate(Request $request, string $key, string $channel): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx, true);
        NotificationTemplate::where('company_id', IntegrationManager::ownerId($ctx))
            ->where('key', $key)->where('channel', $channel)->delete();

        return response()->json(null, 204);
    }

    public function webhooks(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx);
        $owner = IntegrationManager::ownerId($ctx);

        $endpoints = WebhookEndpoint::where('company_id', $owner)->orderByDesc('id')->get()->map(fn (WebhookEndpoint $e) => [
            'id' => $e->id, 'name' => $e->name, 'url' => $e->url, 'events' => $e->events,
            'status' => $e->status, 'failure_count' => $e->failure_count,
            'last_called_at' => $e->last_called_at?->toIso8601String(), 'has_secret' => (bool) $e->secret,
        ]);

        return response()->json([
            'endpoints' => $endpoints,
            'events' => ['leave.approved', 'leave.rejected', 'payroll.payslip_ready', 'employee.created', '*'],
        ]);
    }

    public function storeWebhook(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx, true);
        $owner = IntegrationManager::ownerId($ctx);
        if (WebhookEndpoint::where('company_id', $owner)->count() >= 10) {
            throw ValidationException::withMessages(['name' => 'You can add up to 10 webhook endpoints.']);
        }
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'url' => 'required|url|max:500',
            'events' => 'array',
            'events.*' => 'string|max:80',
            'secret' => 'nullable|string|min:8|max:200',
        ]);

        $endpoint = new WebhookEndpoint([
            'company_id' => $owner, 'name' => $data['name'], 'url' => $data['url'],
            'events' => array_values($data['events'] ?? []), 'status' => 'active', 'failure_count' => 0,
        ]);
        $endpoint->putSecret($data['secret'] ?? null);
        $endpoint->save();

        return response()->json(['message' => 'Webhook endpoint added.', 'id' => $endpoint->id], 201);
    }

    public function updateWebhook(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx, true);
        $endpoint = WebhookEndpoint::where('company_id', IntegrationManager::ownerId($ctx))->findOrFail($id);
        $data = $request->validate([
            'name' => 'nullable|string|max:120',
            'url' => 'nullable|url|max:500',
            'events' => 'array',
            'status' => 'nullable|in:active,disabled',
            'secret' => 'nullable|string|min:8|max:200',
        ]);
        if (isset($data['name'])) {
            $endpoint->name = $data['name'];
        }
        if (isset($data['url'])) {
            $endpoint->url = $data['url'];
        }
        if (isset($data['events'])) {
            $endpoint->events = array_values($data['events']);
        }
        if (isset($data['status'])) {
            $endpoint->status = $data['status'];
            $endpoint->failure_count = 0;
        }
        if (! empty($data['secret'])) {
            $endpoint->putSecret($data['secret']);
        }
        $endpoint->save();

        return response()->json(['message' => 'Webhook endpoint updated.']);
    }

    public function destroyWebhook(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->authorizeAdmin($ctx, true);
        WebhookEndpoint::where('company_id', IntegrationManager::ownerId($ctx))->findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    public function plans(Request $request): JsonResponse
    {
        if (! $this->ctx($request)->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }

        $plans = DB::table('plans')->orderBy('price')->get(['id', 'name', 'price', 'enable_chatgpt', 'max_integrations', 'integration_categories'])
            ->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'price' => (float) $p->price,
                'enable_chatgpt' => $p->enable_chatgpt,
                'max_integrations' => (int) ($p->max_integrations ?? 0),
                'categories' => json_decode((string) ($p->integration_categories ?? ''), true),
            ]);

        return response()->json(['plans' => $plans, 'categories' => IntegrationRegistry::categories()]);
    }

    public function savePlan(Request $request, int $plan): JsonResponse
    {
        if (! $this->ctx($request)->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
        $data = $request->validate([
            'categories' => 'array',
            'categories.*' => 'string|max:32',
            'max_integrations' => 'integer|min:0|max:1000',
        ]);
        $categories = array_values(array_intersect($data['categories'] ?? [], IntegrationRegistry::categoryKeys()));
        DB::table('plans')->where('id', $plan)->update([
            'integration_categories' => json_encode($categories),
            'max_integrations' => (int) ($data['max_integrations'] ?? 0),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Plan integration access updated.']);
    }

    private function find(ApiContext $ctx, int $id): Integration
    {
        return Integration::with('provider')
            ->where('company_id', IntegrationManager::ownerId($ctx))
            ->where('is_platform', $ctx->isSuperAdmin())
            ->findOrFail($id);
    }

    private function connection(Integration $integration): array
    {
        return [
            'id' => $integration->id,
            'provider_slug' => $integration->provider?->slug,
            'provider_name' => $integration->provider?->name,
            'category' => $integration->provider?->category,
            'name' => $integration->name,
            'status' => $integration->status,
            'is_platform' => (bool) $integration->is_platform,
            'usage_count' => (int) $integration->usage_count,
            'last_tested_at' => $integration->last_tested_at?->toIso8601String(),
            'last_test_status' => $integration->last_test_status,
            'last_error' => $integration->last_error,
            'values' => IntegrationManager::maskedValues($integration),
        ];
    }
}
