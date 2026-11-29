<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class JobPostingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'job_code' => $this->job_code,
            'title' => $this->title,
            'seo_slug' => $this->seo_slug,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'work_mode' => $this->work_mode instanceof \BackedEnum ? $this->work_mode->value : $this->work_mode,
            'is_published' => $this->is_published,
            'is_internal' => $this->is_internal,
            'openings_count' => $this->openings_count,
            'views_count' => $this->views_count,
            'min_experience' => $this->min_experience,
            'max_experience' => $this->max_experience,
            'min_salary' => $this->min_salary,
            'max_salary' => $this->max_salary,
            'application_deadline' => $this->application_deadline?->format('Y-m-d'),
            'expires_at' => $this->expires_at?->toISOString(),
            'skills' => JobSkillResource::collection($this->whenLoaded('skills')),
            'hiring_pipeline' => new HiringPipelineResource($this->whenLoaded('hiringPipeline')),
            'requisition' => new JobRequisitionResource($this->whenLoaded('requisition')),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
