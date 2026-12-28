<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class AlumniAccount extends Authenticatable
{
    use HasApiTokens, HasFactory, HasUuids, Notifiable;

    protected $table = 'alumni_accounts';

    public const STATUS_PENDING_ACTIVATION = 'pending_activation';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DEACTIVATED = 'deactivated';

    public const STATUS_DELETION_REQUESTED = 'deletion_requested';

    public const STATUS_DELETED = 'deleted';

    public const STATUSES = [
        self::STATUS_PENDING_ACTIVATION => 'Pending Activation',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_DEACTIVATED => 'Deactivated',
        self::STATUS_DELETION_REQUESTED => 'Deletion Requested',
        self::STATUS_DELETED => 'Deleted',
    ];

    public const LOGIN_EMAIL_PASSWORD = 'email_password';

    public const LOGIN_MOBILE_OTP = 'mobile_otp';

    public const LOGIN_GOOGLE = 'google';

    public const LOGIN_FACEBOOK = 'facebook';

    public const LOGIN_TWO_FACTOR = 'two_factor';

    public const LOGIN_METHODS = [
        self::LOGIN_EMAIL_PASSWORD => 'Email + Password',
        self::LOGIN_MOBILE_OTP => 'Mobile + OTP',
        self::LOGIN_GOOGLE => 'Google',
        self::LOGIN_FACEBOOK => 'Facebook',
        self::LOGIN_TWO_FACTOR => 'Two-Factor Authentication',
    ];

    public const TWO_FACTOR_EMAIL = 'email';

    public const TWO_FACTOR_SMS = 'sms';

    public const TWO_FACTOR_METHODS = [
        self::TWO_FACTOR_EMAIL => 'Email OTP',
        self::TWO_FACTOR_SMS => 'SMS OTP',
    ];

    protected $fillable = [
        'tenant_id',
        'alumni_id',
        'email',
        'mobile',
        'password_hash',
        'account_status',
        'email_verified_at',
        'mobile_verified_at',
        'two_factor_enabled',
        'two_factor_method',
        'google_id',
        'facebook_id',
        'last_login_at',
        'last_login_ip',
        'last_login_method',
        'last_user_agent',
        'failed_login_count',
        'locked_until',
        'activation_sent_at',
        'activated_at',
        'deactivated_at',
        'deactivation_reason',
        'deletion_requested_at',
        'deletion_reason',
        'deletion_reviewed_at',
        'deletion_reviewed_by',
        'deletion_review_notes',
        'metadata',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'mobile_verified_at' => 'datetime',
            'two_factor_enabled' => 'boolean',
            'last_login_at' => 'datetime',
            'failed_login_count' => 'integer',
            'locked_until' => 'datetime',
            'activation_sent_at' => 'datetime',
            'activated_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'deletion_reviewed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function getAuthPassword()
    {
        return $this->password_hash;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function authTokens(): HasMany
    {
        return $this->hasMany(AlumniAuthToken::class, 'account_id');
    }

    public function loginHistories(): HasMany
    {
        return $this->hasMany(AlumniLoginHistory::class, 'account_id');
    }

    public function portalNotifications(): HasMany
    {
        return $this->hasMany(AlumniPortalNotification::class, 'account_id');
    }

    public function eventInvitees(): HasMany
    {
        return $this->hasMany(AlumniEventInvitee::class, 'account_id');
    }
}
