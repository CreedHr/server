<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InterviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'scheduled_date' => $this->scheduled_date?->format('Y-m-d'),
            'scheduled_time' => $this->scheduled_time,
            'duration' => $this->duration,
            'location' => $this->location,
            'meeting_link' => $this->meeting_link,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'interviewers' => $this->interviewers,
            'candidate' => $this->whenLoaded('candidate'),
            'job' => new JobPostingResource($this->whenLoaded('job')),
            'panels' => InterviewPanelResource::collection($this->whenLoaded('panels')),
        ];
    }
}
