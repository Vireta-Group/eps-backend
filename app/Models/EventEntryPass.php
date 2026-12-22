<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventEntryPass extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_entry_passes';

    public const TYPE_GENERAL = 'general';

    public const TYPE_VIP = 'vip';

    public const TYPE_COMPETITOR = 'competitor';

    public const TYPE_STAFF_VOLUNTEER = 'staff_volunteer';

    public const TYPE_GUEST = 'guest';

    public const TYPE_MEDIA = 'media';

    public const TYPES = [
        self::TYPE_GENERAL => 'General Admission Pass',
        self::TYPE_VIP => 'VIP Pass',
        self::TYPE_COMPETITOR => 'Competitor Pass',
        self::TYPE_STAFF_VOLUNTEER => 'Staff / Volunteer Pass',
        self::TYPE_GUEST => 'Guest Pass',
        self::TYPE_MEDIA => 'Media Pass',
    ];

    public const COLORS = [
        self::TYPE_GENERAL => '#64748b',
        self::TYPE_VIP => '#f59e0b',
        self::TYPE_COMPETITOR => '#2563eb',
        self::TYPE_STAFF_VOLUNTEER => '#16a34a',
        self::TYPE_GUEST => '#7c3aed',
        self::TYPE_MEDIA => '#dc2626',
    ];

    public const ACCESS_LEVELS = [
        self::TYPE_GENERAL => ['main_gate', 'all_public_areas'],
        self::TYPE_VIP => ['main_gate', 'vip_lounge', 'stage_front', 'all_public_areas'],
        self::TYPE_COMPETITOR => ['main_gate', 'competition_area', 'participant_lounge', 'all_public_areas'],
        self::TYPE_STAFF_VOLUNTEER => ['all_gates', 'backstage', 'all_public_areas', 'staff_area'],
        self::TYPE_GUEST => ['main_gate', 'vip_lounge', 'all_public_areas'],
        self::TYPE_MEDIA => ['main_gate', 'media_center', 'press_area', 'all_public_areas'],
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_USED = 'used';

    public const STATUS_REVOKED = 'revoked';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_USED,
        self::STATUS_REVOKED,
        self::STATUS_EXPIRED,
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'participant_id',
        'pass_number',
        'pass_type',
        'color',
        'access_levels',
        'qr_code',
        'barcode',
        'status',
        'seat_number',
        'valid_from',
        'valid_until',
        'instructions',
        'issued_at',
        'issued_by',
        'email_sent_at',
        'printed_at',
        'scan_count',
        'last_scanned_at',
    ];

    protected function casts(): array
    {
        return [
            'access_levels' => 'array',
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
            'issued_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'printed_at' => 'datetime',
            'scan_count' => 'integer',
            'last_scanned_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(EventParticipant::class, 'participant_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(EventAttendanceLog::class, 'pass_id');
    }
}
