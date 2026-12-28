<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniAuthToken extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_auth_tokens';

    public const PURPOSE_ACTIVATION = 'activation';

    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    public const PURPOSE_LOGIN_OTP = 'login_otp';

    public const PURPOSE_TWO_FACTOR = 'two_factor';

    public const PURPOSE_DOB_VERIFICATION = 'dob_verification';

    public const PURPOSES = [
        self::PURPOSE_ACTIVATION => 'Account Activation',
        self::PURPOSE_PASSWORD_RESET => 'Password Reset',
        self::PURPOSE_LOGIN_OTP => 'Mobile Login OTP',
        self::PURPOSE_TWO_FACTOR => 'Two-Factor Authentication',
        self::PURPOSE_DOB_VERIFICATION => 'Date of Birth Verification',
    ];

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_MOBILE = 'mobile';

    public const STATUS_PENDING = 'pending';

    public const STATUS_USED = 'used';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_USED => 'Used',
        self::STATUS_FAILED => 'Failed',
        self::STATUS_EXPIRED => 'Expired',
    ];

    protected $fillable = [
        'tenant_id',
        'account_id',
        'alumni_id',
        'purpose',
        'channel',
        'target',
        'token_hash',
        'code_hash',
        'attempts',
        'max_attempts',
        'status',
        'sent_at',
        'expires_at',
        'used_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }
}
