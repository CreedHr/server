<?php

namespace Modules\Recruitment\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Recruitment\Models\RecruitmentApplication;

class ApplicationRejected
{
    use Dispatchable, SerializesModels;

    public function __construct(public RecruitmentApplication $application, public string $reason) {}
}
