<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApplicationStageHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'from_status' => $this->from_status,
            'to_status' => $this->to_status,
            'notes' => $this->notes,
            'stage_score' => $this->stage_score,
            'moved_at' => $this->moved_at?->toISOString(),
            'from_stage' => new PipelineStageResource($this->whenLoaded('fromStage')),
            'to_stage' => new PipelineStageResource($this->whenLoaded('toStage')),
        ];
    }
}
