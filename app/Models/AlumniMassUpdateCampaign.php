<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniMassUpdateCampaign extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_mass_update_campaigns';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_LETTER = 'letter';

    public const CHANNEL_BOTH = 'both';

    public const CHANNELS = [
        self::CHANNEL_EMAIL => 'Email',
        self::CHANNEL_LETTER => 'Letter',
        self::CHANNEL_BOTH => 'Letter & Email',
    ];

    public const SCOPE_ALL = 'all';

    public const SCOPE_BATCH = 'batch';

    public const SCOPE_STATUS = 'status';

    public const SCOPE_INCOMPLETE_PROFILE = 'incomplete_profile';

    public const SCOPE_UNVERIFIED_CONTACT = 'unverified_contact';

    public const SCOPES = [
        self::SCOPE_ALL => 'All Alumni',
        self::SCOPE_BATCH => 'Batch',
        self::SCOPE_STATUS => 'Alumni Status',
        self::SCOPE_INCOMPLETE_PROFILE => 'Incomplete Profile',
        self::SCOPE_UNVERIFIED_CONTACT => 'Unverified Contact',
    ];

    public const TYPE_MASS_UPDATE = 'mass_update';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_SENT = 'sent';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_SCHEDULED => 'Scheduled',
        self::STATUS_SENT => 'Sent',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'batch_id',
        'title',
        'subject',
        'message',
        'channel',
        'campaign_type',
        'target_scope',
        'status_filter',
        'status',
        'recipient_count',
        'sent_count',
        'failed_count',
        'scheduled_at',
        'sent_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'recipient_count' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AlumniBatch::class, 'batch_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(AlumniCampaignRecipient::class, 'campaign_id');
    }
}
