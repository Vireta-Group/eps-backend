<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniBadge extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_badges';

    public const TYPE_PROFILE_COMPLETE = 'profile_complete';

    public const TYPE_VERIFIED_CONTACT = 'verified_contact';

    public const TYPE_EARLY_ADOPTER = 'early_adopter';

    public const TYPE_ACTIVE_MEMBER = 'active_member';

    public const TYPE_DONOR = 'donor';

    public const TYPE_MENTOR = 'mentor';

    public const TYPE_EVENT_ATTENDEE = 'event_attendee';

    public const TYPE_CUSTOM = 'custom';

    public const TYPES = [
        self::TYPE_PROFILE_COMPLETE => 'Profile Complete',
        self::TYPE_VERIFIED_CONTACT => 'Verified Contact',
        self::TYPE_EARLY_ADOPTER => 'Early Adopter',
        self::TYPE_ACTIVE_MEMBER => 'Active Member',
        self::TYPE_DONOR => 'Donor',
        self::TYPE_MENTOR => 'Mentor',
        self::TYPE_EVENT_ATTENDEE => 'Event Attendee',
        self::TYPE_CUSTOM => 'Custom Badge',
    ];

    public const SOURCE_AUTO = 'auto';

    public const SOURCE_MANUAL = 'manual';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'tenant_id',
        'alumni_id',
        'badge_type',
        'badge_name',
        'badge_description',
        'badge_icon',
        'source',
        'is_custom',
        'status',
        'awarded_at',
        'awarded_by',
        'revoked_at',
        'revoked_by',
        'revoke_reason',
        'linkedin_shared_at',
        'linkedin_share_count',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_custom' => 'boolean',
            'awarded_at' => 'datetime',
            'revoked_at' => 'datetime',
            'linkedin_shared_at' => 'datetime',
            'linkedin_share_count' => 'integer',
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
}
