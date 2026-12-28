<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniVerificationRequest extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_verification_requests';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_MOBILE = 'mobile';

    public const CHANNELS = [
        self::CHANNEL_EMAIL => 'Email',
        self::CHANNEL_MOBILE => 'Mobile',
    ];

    public const PURPOSE_CONTACT = 'contact_verification';

    public const PURPOSE_ANNUAL = 'annual_verification';

    public const PURPOSE_EMAIL_UPDATE = 'email_update';

    public const PURPOSE_MOBILE_UPDATE = 'mobile_update';

    public const PURPOSES = [
        self::PURPOSE_CONTACT => 'Contact Verification',
        self::PURPOSE_ANNUAL => 'Annual Verification',
        self::PURPOSE_EMAIL_UPDATE => 'Email Update',
        self::PURPOSE_MOBILE_UPDATE => 'Mobile Update',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_VERIFIED => 'Verified',
        self::STATUS_EXPIRED => 'Expired',
        self::STATUS_CANCELLED => 'Cancelled',
        self::STATUS_FAILED => 'Failed',
    ];

    protected $fillable = [
        'tenant_id',
        'alumni_id',
        'campaign_id',
        'channel',
        'purpose',
        'target',
        'token',
        'otp_hash',
        'attempts',
        'max_attempts',
        'status',
        'sent_at',
        'expires_at',
        'verified_at',
        'verified_by',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'otp_hash',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AlumniVerificationCampaign::class, 'campaign_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
