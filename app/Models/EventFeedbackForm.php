<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventFeedbackForm extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_feedback_forms';

    protected $fillable = [
        'tenant_id',
        'event_id',
        'title',
        'description',
        'public_token',
        'is_active',
        'opens_at',
        'closes_at',
        'collect_name',
        'collect_email',
        'collect_phone',
        'thank_you_message',
        'link_sent_at',
        'link_sent_count',
        'last_reminder_at',
        'reminder_sent_count',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'opens_at' => 'datetime',
            'closes_at' => 'datetime',
            'collect_name' => 'boolean',
            'collect_email' => 'boolean',
            'collect_phone' => 'boolean',
            'link_sent_at' => 'datetime',
            'link_sent_count' => 'integer',
            'last_reminder_at' => 'datetime',
            'reminder_sent_count' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(EventFeedbackResponse::class, 'form_id')->orderByDesc('submitted_at');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
