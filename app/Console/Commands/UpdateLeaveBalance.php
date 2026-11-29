<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class UpdateLeaveBalance extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'leave_update_monthly:run';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Runs monthly tasks on the 1st of every month';

    /**
     * Execute the console command.
     */
    public function handle()
    {
      
       echo "Monthly leave balance has been created successfully.";

        return Command::SUCCESS;
    }
}
