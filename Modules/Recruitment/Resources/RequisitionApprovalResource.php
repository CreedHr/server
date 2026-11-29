<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RequisitionApprovalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'step_order' => $this->step_order,
            'approver_role' => $this->approver_role,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'comments' => $this->comments,
            'rejection_reason' => $this->rejection_reason,
            'acted_at' => $this->acted_at?->toISOString(),
            'approver' => $this->whenLoaded('approver'),
        ];
    }
}
