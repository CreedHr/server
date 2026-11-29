<?php

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class RecruitmentVendor extends RecruitmentModel
{
    use SoftDeletes;

    protected $table = 'recruitment_vendors';

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'contact_person',
        'email',
        'phone',
        'address',
        'commission_rate',
        'status',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'commission_rate' => 'decimal:2',
    ];

    public function applications(): HasMany
    {
        return $this->hasMany(RecruitmentApplication::class, 'vendor_id');
    }
}
