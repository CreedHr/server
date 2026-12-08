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

/** Effective-dated job changes: apply every scheduled change whose effective date has come. */
Artisan::command('employees:apply-job-changes', function () {
    [$applied, $failed] = \App\Api\EmployeeMaster::applyDue();
    $this->info("Applied {$applied} job change(s); {$failed} failed (see Job Changes).");
})->purpose('Apply scheduled employee job changes that are due');

Schedule::command('employees:apply-job-changes')->dailyAt('00:30')->withoutOverlapping();

/** Document expiry alerts: 30, 7 and 0 days before a document expires, to the employee and the uploader. */
Artisan::command('documents:expiry-alerts', function () {
    $sent = 0;
    foreach ([30, 7, 0] as $days) {
        $rows = \Illuminate\Support\Facades\DB::table('employee_documents')->whereNull('deleted_at')->where('is_current', true)
            ->whereDate('expiry_date', now()->addDays($days)->toDateString())->get(['employee_id', 'uploaded_by', 'title', 'expiry_date']);
        foreach ($rows as $doc) {
            foreach (array_unique(array_filter([(int) $doc->employee_id, (int) $doc->uploaded_by])) as $userId) {
                try {
                    app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser($userId, 'document.expiring',
                        ['document' => (string) $doc->title, 'expiry_date' => (string) $doc->expiry_date, 'days' => (string) $days]);
                    $sent++;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
    }
    $this->info("Queued {$sent} document expiry alert(s).");
})->purpose('Notify employees and HR about documents that expire in 30, 7 or 0 days');

Schedule::command('documents:expiry-alerts')->dailyAt('08:00')->withoutOverlapping();

/** Onboarding reminders: joiners with candidate tasks due within 3 days or overdue get their link again. */
Artisan::command('onboarding:reminders', function () {
    $sent = 0;
    $cases = \Illuminate\Support\Facades\DB::table('onboarding_cases')->whereIn('status', ['invited', 'in_progress', 'sent_back'])->whereNotNull('portal_token')->get();
    foreach ($cases as $case) {
        $due = \Illuminate\Support\Facades\DB::table('onboarding_tasks')->where('case_id', $case->id)->where('owner_role', 'candidate')->whereIn('status', ['pending', 'rejected'])
            ->where('due_date', '<=', now()->addDays(3)->toDateString())->pluck('title')->all();
        if (! $due) {
            continue;
        }
        try {
            $link = \App\Api\Onboarding::portalUrl(\Illuminate\Support\Facades\Crypt::decryptString($case->portal_token));
            \Illuminate\Support\Facades\Mail::raw("Dear {$case->first_name},\n\nA reminder to complete before joining on {$case->joining_date}:\n- " . implode("\n- ", $due) . "\n\n{$link}",
                fn ($m) => $m->to($case->email)->subject('Reminder: complete your joining formalities'));
            $sent++;
        } catch (\Throwable $e) {
            report($e);
        }
    }
    $this->info("Sent {$sent} onboarding reminder(s).");
})->purpose('Remind joiners about pending pre-boarding tasks');

Schedule::command('onboarding:reminders')->dailyAt('09:30')->withoutOverlapping();

/** Probation: open confirmation reviews 15 days ahead, or auto-confirm when the rule needs no review. */
Artisan::command('lifecycle:daily', function () {
    [$reviews, $confirmed] = \App\Api\Lifecycle::runProbation();
    $this->info("Opened {$reviews} confirmation review(s); auto-confirmed {$confirmed} employee(s).");
})->purpose('Probation confirmation reviews and auto-confirmation');

Schedule::command('lifecycle:daily')->dailyAt('07:00')->withoutOverlapping();

/** Attendance: process yesterday for every company (absent, weekend, holiday, half day, miss punch, overtime). */
Artisan::command('attendance:process {date?}', function (?string $date = null) {
    $date ??= now()->subDay()->toDateString();
    foreach (\Illuminate\Support\Facades\DB::table('users')->where('type', 'company')->pluck('id') as $companyId) {
        $counts = \App\Api\Attendance::processDay((int) $companyId, $date);
        $this->info("Company {$companyId} {$date}: " . json_encode($counts));
    }
})->purpose('Process attendance for a day (default: yesterday)');

/** Leave: credit monthly / quarterly / yearly accruals (each period once). */
Artisan::command('leave:accrue {date?}', function (?string $date = null) {
    $this->info('Leave accrual credits: ' . \App\Api\LeaveEngine::accrue($date));
})->purpose('Credit leave accruals for the current period');

/** Leave: carry forward and lapse balances of a finished year. */
Artisan::command('leave:year-end {year?}', function (?int $year = null) {
    [$carried, $lapsed] = \App\Api\LeaveEngine::yearEnd((int) ($year ?? now()->subYear()->year));
    $this->info("Carried forward {$carried} balance(s); lapsed {$lapsed}.");
})->purpose('Year-end carry forward and lapse of leave balances');

/** Leave: lapse comp offs that were not used before their expiry. */
Artisan::command('leave:lapse-comp-off', function () {
    $this->info('Comp offs lapsed: ' . \App\Api\LeaveEngine::lapseCompOffs());
})->purpose('Lapse expired comp offs');

Schedule::command('attendance:process')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('leave:accrue')->dailyAt('01:00')->withoutOverlapping();
Schedule::command('leave:year-end')->yearlyOn(1, 1, '00:30')->withoutOverlapping();
Schedule::command('leave:lapse-comp-off')->dailyAt('01:30')->withoutOverlapping();

/** Compliance: alert company owners about challans / returns due within 3 days or overdue. */
Artisan::command('compliance:alerts', function () {
    if (! \App\Api\Payroll::ready()) {
        return;
    }
    $this->info('Compliance alerts sent: ' . \App\Api\PayrollControl::alerts());
})->purpose('Alert about compliance items that are due soon or overdue');

/** Compliance: add the financial year's 24Q quarters and Form 16 to every company's calendar. */
Artisan::command('compliance:calendar', function () {
    if (! \App\Api\Payroll::ready()) {
        return;
    }
    $fy = \App\Api\Statutory::fy(now()->toDateString());
    $companies = \Illuminate\Support\Facades\DB::table('users')->where('type', 'company')->pluck('id');
    foreach ($companies as $id) {
        \App\Api\PayrollControl::ensureCalendar((int) $id, $fy);
    }
    $this->info("Compliance calendar {$fy} ready for {$companies->count()} company(ies).");
})->purpose('Create the yearly compliance calendar items');

Schedule::command('compliance:alerts')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('compliance:calendar')->monthlyOn(1, '00:45')->withoutOverlapping();

/** Assets: overdue returns (holder) and warranty / AMC / insurance / compliance / service dates 30, 7 and 0 days ahead (company). */
Artisan::command('assets:alerts', function () {
    if (! \App\Api\AssetManagement::ready()) {
        return;
    }
    $this->info('Asset alerts sent: ' . \App\Api\AssetManagement::alerts());
})->purpose('Alert about overdue asset returns and expiring warranties, AMCs, insurance and compliance');

Schedule::command('assets:alerts')->dailyAt('08:15')->withoutOverlapping();
