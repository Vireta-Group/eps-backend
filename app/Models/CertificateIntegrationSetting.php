<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateIntegrationSetting extends Model
{
    use HasUuids;

    protected $table = 'certificate_integration_settings';

    public const TYPES = [
        'university_admission' => 'University Admission System',
        'government_portal' => 'Government Education Portal',
        'professional_body' => 'Professional Certification Body',
        'hr_system' => 'HR System (Staff Certificate)',
    ];

    public const AUTH_TYPES = [
        'api_key' => 'API Key',
        'bearer' => 'Bearer Token',
        'oauth2' => 'OAuth 2.0',
        'none' => 'None',
    ];

    protected $fillable = [
        'tenant_id',
        'integration_type',
        'name',
        'is_enabled',
        'endpoint_url',
        'auth_type',
        'api_key_last4',
        'api_key_hash',
        'callback_url',
        'settings',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'api_key_hash',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'settings' => 'array',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
