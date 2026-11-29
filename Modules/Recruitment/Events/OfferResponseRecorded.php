<?php

namespace Modules\Recruitment\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Recruitment\Models\Offer;

class OfferResponseRecorded
{
    use Dispatchable, SerializesModels;

    public function __construct(public Offer $offer, public string $decision) {}
}
