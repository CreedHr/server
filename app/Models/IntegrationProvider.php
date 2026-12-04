<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catalog entry for a supported third-party provider (seeded from config/integrations.php).
 * Fields/capabilities are declarative metadata — never credentials.
 */
class IntegrationProvider extends Model
{
    protected $fillable = [
        'category', 'slug', 'name', 'vendor', 'description', 'fields', 'capabilities',
        'docs_url', 'is_active', 'sort',
    ];

    protected $casts = [
        'fields' => 'array',
        'capabilities' => 'array',
        'is_active' => 'boolean',
        'sort' => 'integer',
    ];

    public function integrations(): HasMany
    {
        return $this->hasMany(Integration::class, 'provider_id');
    }
}
