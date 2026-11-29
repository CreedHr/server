<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class College extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'recruitment_colleges';

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'college_type',
        'country',
        'state',
        'zone',
        'hq_name',
        'city',
        'pincode',
        'address',
        'website',
        'tier',
        'contact_person',
        'contact_email',
        'contact_phone',
        'is_active',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function drives(): HasMany
    {
        return $this->hasMany(CampusDrive::class, 'college_id');
    }
}
