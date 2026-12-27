<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificatePortfolioItem extends Model
{
    use HasUuids;

    protected $table = 'certificate_portfolio_items';

    protected $fillable = [
        'tenant_id',
        'portfolio_id',
        'certificate_issuance_id',
        'display_order',
        'is_visible',
        'is_featured',
        'thumbnail_url',
        'title_override',
        'notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
            'is_visible' => 'boolean',
            'is_featured' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(CertificatePortfolio::class, 'portfolio_id');
    }

    public function issuance(): BelongsTo
    {
        return $this->belongsTo(CertificateIssuance::class, 'certificate_issuance_id');
    }
}
