<?php

namespace App\Models;

class Candidate extends \Modules\Recruitment\Models\Candidate
{
    public function assessments()
    {
        return $this->hasMany(CandidateAssessment::class);
    }
}
