<?php

namespace Modules\Recruitment\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Recruitment\Models\JobRequisition;

class RequisitionRejected
{
    use Dispatchable, SerializesModels;

    public function __construct(public JobRequisition $requisition) {}
}
