<?php

namespace App\Services\Integrations\Contracts;

/**
 * Every provider adapter speaks this contract. Business modules never call a vendor directly:
 * they resolve a company integration and the dispatcher invokes the adapter.
 *
 * Result shape:
 *   ok          bool    the call succeeded
 *   message     string  human-readable outcome (safe to show; never contains secrets)
 *   response    ?string truncated provider response (redacted)
 *   http_status ?int
 *   message_id  ?string provider-side id (SMS sid, AI request id…)
 *   duration_ms int
 *   usage       ?int    tokens consumed, when reported
 */
interface IntegrationAdapter
{
    /** Verify the saved credentials without sending an employee-facing message. */
    public function test(array $config, array $context = []): array;

    /** Deliver a message: to, subject, body, prompt/messages for AI, event for webhooks. */
    public function send(array $config, array $message): array;
}
