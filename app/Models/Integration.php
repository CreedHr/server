<?php

namespace App\Models;

use App\Services\Integrations\CredentialCipher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One company's saved connection to one provider. `credentials` holds the encrypted JSON
 * payload (every provider field, secrets included) and is never serialised to clients.
 */
class Integration extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'company_id', 'provider_id', 'name', 'status', 'is_platform', 'credentials',
        'limits', 'usage_count', 'last_tested_at', 'last_test_status', 'last_error', 'created_by',
    ];

    protected $hidden = ['credentials'];

    protected $casts = [
        'is_platform' => 'boolean',
        'limits' => 'array',
        'usage_count' => 'integer',
        'last_tested_at' => 'datetime',
    ];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(IntegrationProvider::class, 'provider_id');
    }

    /** Decrypted configuration values. */
    public function config(): array
    {
        return CredentialCipher::decrypt($this->credentials);
    }

    public function putConfig(array $values): void
    {
        $this->credentials = CredentialCipher::encrypt($values);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function scopeForCompany($query, int $companyId)
    {
        return $query->where('company_id', $companyId)->where('is_platform', false);
    }
}
