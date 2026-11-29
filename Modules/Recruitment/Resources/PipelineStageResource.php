<?php

namespace Modules\Recruitment\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PipelineStageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'stage_type' => $this->stage_type instanceof \BackedEnum ? $this->stage_type->value : $this->stage_type,
            'sort_order' => $this->sort_order,
            'passing_score' => $this->passing_score,
            'is_mandatory' => $this->is_mandatory,
            'is_terminal' => $this->is_terminal,
            'color' => $this->color,
            'interviewer_ids' => $this->interviewer_ids,
        ];
    }
}
