<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InterviewPanelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'is_lead' => $this->is_lead,
            'feedback_required' => $this->feedback_required,
            'feedback_submitted' => $this->feedback_submitted,
            'interviewer' => $this->whenLoaded('interviewer'),
        ];
    }
}
