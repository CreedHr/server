<?php

namespace App\Models;

use App\Services\Integrations\CredentialCipher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Company-owned outbound webhook. The signing secret is encrypted at rest. */
class WebhookEndpoint extends Model
{
    use SoftDeletes;

    protected $fillable = ['company_id', 'name', 'url', 'events', 'secret', 'status', 'failure_count', 'last_called_at'];

    protected $hidden = ['secret'];

    protected $casts = [
        'events' => 'array',
        'failure_count' => 'integer',
        'last_called_at' => 'datetime',
    ];

    public function secretValue(): ?string
    {
        return $this->secret ? CredentialCipher::decryptString($this->secret) : null;
    }

    public function putSecret(?string $secret): void
    {
        $this->secret = $secret ? CredentialCipher::encryptString($secret) : null;
    }
}
