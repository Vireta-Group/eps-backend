<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationSetting extends Model
{
    use HasUuids;

    protected $table = 'integration_settings';

    protected $fillable = [
        'tenant_id',
        'provider',
        'provider_type',
        'mode',
        'config',
        'is_enabled',
        'last_tested_at',
        'last_test_result',
        'created_by',
    ];

    /** Credentials must never leak in responses. */
    protected $hidden = [
        'config',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'is_enabled' => 'boolean',
            'last_tested_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Raw config (hidden attribute হলেও ভেতরে থেকে পড়ার জন্য)। */
    public function getRawConfig(): ?array
    {
        return $this->config;
    }
}
