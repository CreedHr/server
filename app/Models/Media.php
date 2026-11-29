<?php

namespace App\Models;

use App\Traits\AutoApplyPermissionCheck;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;

class Media extends SpatieMedia
{
    use AutoApplyPermissionCheck;

    /**
     * Scope media queries by tenant/user permissions.
     */
    public function scopeWithPermissionCheck($query)
    {
        return $this->applyPermissionScope($query, 'media');
    }
}
