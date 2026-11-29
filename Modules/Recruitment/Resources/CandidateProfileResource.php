<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CandidateProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'experience_years' => $this->experience_years,
            'current_company' => $this->current_company,
            'current_position' => $this->current_position,
            'skills' => $this->skills,
            'resume_path' => $this->resume_path,
            'tags' => CandidateTagResource::collection($this->whenLoaded('tags')),
            'applications' => RecruitmentApplicationResource::collection($this->whenLoaded('applications')),
        ];
    }
}
