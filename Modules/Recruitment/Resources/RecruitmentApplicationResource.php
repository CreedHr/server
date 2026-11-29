<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RecruitmentApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'application_code' => $this->application_code,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'applied_at' => $this->applied_at?->format('Y-m-d'),
            'overall_score' => $this->overall_score,
            'candidate_profile' => new CandidateProfileResource($this->whenLoaded('candidateProfile')),
            'job_posting' => new JobPostingResource($this->whenLoaded('jobPosting')),
            'current_stage' => new PipelineStageResource($this->whenLoaded('currentStage')),
            'stage_history' => ApplicationStageHistoryResource::collection($this->whenLoaded('stageHistory')),
        ];
    }
}
