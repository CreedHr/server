<?php

use App\Services\Integrations\IntegrationRegistry;
use App\Services\Integrations\NotificationDispatcher;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Modules\Recruitment\Jobs\SendInterviewRemindersJob;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new SendInterviewRemindersJob)->dailyAt('09:00');

/** Re-sync the integration provider catalog after an upgrade. */
Artisan::command('integrations:sync', function () {
    $count = IntegrationRegistry::sync();
    $this->info("Integration catalog synced ({$count} providers).");
})->purpose('Sync the third-party integration provider catalog from config/integrations.php');

/** Retry failed SMS / WhatsApp / email notifications (queued by the dispatcher). */
Artisan::command('notifications:retry', function () {
    $result = app(NotificationDispatcher::class)->retryDue();
    $this->info("Retried {$result['retried']} notification(s); {$result['sent']} delivered.");
})->purpose('Retry failed notifications according to the configured backoff');

Schedule::command('notifications:retry')->everyTenMinutes()->withoutOverlapping();
