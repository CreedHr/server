<?php

namespace Modules\Recruitment\Models;

use App\Models\BaseModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Recruitment\Traits\HasRecruitmentTenancy;

abstract class RecruitmentModel extends BaseModel
{
    use HasFactory;
    use HasRecruitmentTenancy;
}
