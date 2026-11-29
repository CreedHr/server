<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class JobRequisitionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'requisition_code' => $this->requisition_code,
            'title' => $this->title,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'priority' => $this->priority,
            'positions_count' => $this->positions_count,
            'budget_min' => $this->budget_min,
            'budget_max' => $this->budget_max,
            'current_approval_step' => $this->current_approval_step,
            'rejection_reason' => $this->rejection_reason,
            'job_category' => $this->whenLoaded('jobCategory'),
            'department' => $this->whenLoaded('department'),
            'approvals' => RequisitionApprovalResource::collection($this->whenLoaded('approvals')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
