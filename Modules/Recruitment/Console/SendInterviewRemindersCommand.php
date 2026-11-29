<?php

namespace Modules\Recruitment\Console;

use Illuminate\Console\Command;
use Modules\Recruitment\Jobs\SendInterviewRemindersJob;

class SendInterviewRemindersCommand extends Command
{
    protected $signature = 'recruitment:send-interview-reminders';

    protected $description = 'Queue interview reminder emails for upcoming interviews';

    public function handle(): int
    {
        SendInterviewRemindersJob::dispatch();

        $this->info('Interview reminder job dispatched.');

        return self::SUCCESS;
    }
}
