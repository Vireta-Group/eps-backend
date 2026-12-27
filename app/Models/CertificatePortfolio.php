<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CertificatePortfolio extends Model
{
    use HasUuids;

    protected $table = 'certificate_portfolios';

    public const HOLDER_TYPES = [
        'student' => 'Student',
        'staff' => 'Staff',
    ];

    protected $fillable = [
        'tenant_id',
        'holder_type',
        'holder_id',
        'holder_code',
        'holder_name',
        'holder_name_bn',
        'holder_email',
        'holder_phone',
        'holder_photo_url',
        'holder_class',
        'holder_section',
        'holder_department',
        'holder_designation',
        'headline',
        'bio',
        'slug',
        'is_active',
        'public_enabled',
        'public_enabled_at',
        'private_enabled',
        'private_token',
        'password_hash',
        'password_updated_at',
        'settings',
        'last_synced_at',
        'pdf_last_generated_at',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'public_enabled' => 'boolean',
            'public_enabled_at' => 'datetime',
            'private_enabled' => 'boolean',
            'password_updated_at' => 'datetime',
            'settings' => 'array',
            'last_synced_at' => 'datetime',
            'pdf_last_generated_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CertificatePortfolioItem::class, 'portfolio_id')->orderBy('display_order');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
