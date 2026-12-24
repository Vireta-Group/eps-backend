<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EventVolunteerRecruitment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteer_recruitments';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_OPEN,
        self::STATUS_CLOSED,
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'public_token',
        'status',
        'notice_title',
        'notice_body',
        'application_deadline',
        'max_volunteers',
        'notice_sent_at',
        'notice_recipients_count',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'application_deadline' => 'datetime',
            'max_volunteers' => 'integer',
            'notice_sent_at' => 'datetime',
            'notice_recipients_count' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(EventVolunteerApplication::class, 'recruitment_id');
    }
}
