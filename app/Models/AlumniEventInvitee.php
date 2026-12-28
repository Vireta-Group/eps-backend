<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniEventInvitee extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_event_invitees';

    public const INVITATION_PENDING = 'pending';

    public const INVITATION_SENT = 'sent';

    public const INVITATION_FAILED = 'failed';

    public const RSVP_PENDING = 'pending';

    public const RSVP_YES = 'yes';

    public const RSVP_MAYBE = 'maybe';

    public const RSVP_NO = 'no';

    public const RSVP_STATUSES = [
        self::RSVP_YES => "Yes, I'll Attend",
        self::RSVP_MAYBE => 'Maybe',
        self::RSVP_NO => "No, Can't Attend",
    ];

    public const RSVP_ALL_STATUSES = [
        self::RSVP_PENDING => 'Pending',
        self::RSVP_YES => "Yes, I'll Attend",
        self::RSVP_MAYBE => 'Maybe',
        self::RSVP_NO => "No, Can't Attend",
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'alumni_id',
        'account_id',
        'invitee_name',
        'invitee_email',
        'invitee_mobile',
        'invitation_status',
        'invited_at',
        'email_sent_at',
        'app_notified_at',
        'rsvp_status',
        'rsvp_note',
        'rsvp_responded_at',
        'rsvp_change_count',
        'reminder_count',
        'last_reminder_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'invited_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'app_notified_at' => 'datetime',
            'rsvp_responded_at' => 'datetime',
            'rsvp_change_count' => 'integer',
            'reminder_count' => 'integer',
            'last_reminder_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(AlumniEvent::class, 'event_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }
}
