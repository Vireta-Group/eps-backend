<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniDonationTaxCertificate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_tax_certificates';

    public const TYPE_SINGLE = 'single';

    public const TYPE_ANNUAL = 'annual';

    public const TYPES = [
        self::TYPE_SINGLE => 'Single Donation Certificate',
        self::TYPE_ANNUAL => 'Annual Tax Certificate',
    ];

    protected $fillable = [
        'tenant_id',
        'donation_id',
        'alumni_id',
        'certificate_number',
        'certificate_type',
        'certificate_year',
        'donor_name',
        'donor_email',
        'donor_mobile',
        'donor_tin',
        'tax_number',
        'total_amount',
        'donation_count',
        'verify_code',
        'verification_url',
        'issued_at',
        'issued_by',
        'notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'certificate_year' => 'integer',
            'total_amount' => 'decimal:2',
            'donation_count' => 'integer',
            'issued_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function donation(): BelongsTo
    {
        return $this->belongsTo(AlumniDonation::class, 'donation_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }
}
