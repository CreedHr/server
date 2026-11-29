<?php

namespace Modules\Recruitment\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Recruitment\Models\Interview;

class InterviewRescheduled
{
    use Dispatchable, SerializesModels;

    public function __construct(public Interview $interview) {}
}
