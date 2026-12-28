<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniDonationReceipt extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_donation_receipts';

    protected $fillable = [
        'tenant_id',
        'donation_id',
        'campaign_id',
        'receipt_number',
        'verify_code',
        'donor_display_name',
        'donor_email',
        'donor_mobile',
        'is_anonymous',
        'campaign_title',
        'amount',
        'donation_type',
        'payment_method',
        'transaction_id',
        'paid_at',
        'school_name',
        'school_address',
        'authorized_signature',
        'tax_information',
        'thank_you_message',
        'verification_url',
        'qr_payload',
        'is_duplicate',
        'original_receipt_id',
        'email_sent_at',
        'sms_sent_at',
        'app_notified_at',
        'metadata',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_anonymous' => 'boolean',
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'is_duplicate' => 'boolean',
            'email_sent_at' => 'datetime',
            'sms_sent_at' => 'datetime',
            'app_notified_at' => 'datetime',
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

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AlumniDonationCampaign::class, 'campaign_id');
    }

    public function originalReceipt(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_receipt_id');
    }

    public function duplicateRequests(): HasMany
    {
        return $this->hasMany(AlumniDonationDuplicateReceiptRequest::class, 'receipt_id');
    }
}
