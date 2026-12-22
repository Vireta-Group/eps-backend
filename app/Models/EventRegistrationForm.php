<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventRegistrationForm extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_registration_forms';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_OPEN, self::STATUS_CLOSED];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'public_token',
        'status',
        'opens_at',
        'closes_at',
        'capacity_limit',
        'fee_amount',
        'currency',
        'allow_waiting_list',
        'waiting_confirm_deadline_hours',
        'require_consent',
        'consent_text',
        'instructions',
        'cancellation_policy',
        'custom_fields',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'opens_at' => 'datetime',
            'closes_at' => 'datetime',
            'capacity_limit' => 'integer',
            'fee_amount' => 'decimal:2',
            'allow_waiting_list' => 'boolean',
            'waiting_confirm_deadline_hours' => 'integer',
            'require_consent' => 'boolean',
            'custom_fields' => 'array',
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(EventParticipant::class, 'form_id');
    }
}
