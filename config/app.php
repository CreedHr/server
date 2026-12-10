<?php

/*
 * Recreated by Claude (2026-11-10). The original was excluded by .gitignore and never shipped.
 * Laravel 12 merges this file over the framework's default config/app.php,
 * so only the app-specific keys need to be declared here.
 */

return [

    'name' => env('APP_NAME', 'CareerCreedHRMS'),

    'env' => env('APP_ENV', 'production'),

    'debug' => (bool) env('APP_DEBUG', false),

    'url' => env('APP_URL', 'http://localhost'),

    'timezone' => env('APP_TIMEZONE', 'UTC'),

    // ---- CareerCreedHRMS-specific ----

    // SaaS mode: plans, subscriptions, referrals, multi-company. Read via isSaas().
    'is_saas' => filter_var(env('IS_SAAS', true), FILTER_VALIDATE_BOOLEAN),

    // Demo mode: blocks destructive actions. Read via isDemo().
    'is_demo' => filter_var(env('IS_DEMO', false), FILTER_VALIDATE_BOOLEAN),

    // Allow /install and /update routes (only for first-time setup).
    'installer_enabled' => filter_var(env('INSTALLER_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

];
