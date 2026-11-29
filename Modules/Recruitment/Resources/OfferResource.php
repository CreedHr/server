<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'position' => $this->position,
            'salary' => $this->salary,
            'bonus' => $this->bonus,
            'status' => $this->status,
            'offer_date' => $this->offer_date?->format('Y-m-d'),
            'start_date' => $this->start_date?->format('Y-m-d'),
            'joining_date' => $this->joining_date?->format('Y-m-d'),
            'expiration_date' => $this->expiration_date?->format('Y-m-d'),
            'compensation_breakup' => $this->compensation_breakup,
            'current_approval_step' => $this->current_approval_step,
            'candidate' => $this->whenLoaded('candidate'),
            'job' => new JobPostingResource($this->whenLoaded('job')),
            'approvals' => OfferApprovalResource::collection($this->whenLoaded('approvals')),
        ];
    }
}
