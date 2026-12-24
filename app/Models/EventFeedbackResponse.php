<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventFeedbackResponse extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_feedback_responses';

    public const SENTIMENT_POSITIVE = 'positive';

    public const SENTIMENT_NEGATIVE = 'negative';

    public const SENTIMENT_NEUTRAL = 'neutral';

    public const SENTIMENTS = [self::SENTIMENT_POSITIVE, self::SENTIMENT_NEGATIVE, self::SENTIMENT_NEUTRAL];

    public const ATTEND_OPTIONS = ['yes', 'no', 'maybe'];

    public const SOURCES = ['public', 'email', 'sms', 'qr', 'manual'];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'form_id',
        'participant_id',
        'user_id',
        'respondent_name',
        'email',
        'phone',
        'overall_rating',
        'program_quality',
        'organization',
        'venue_facility',
        'food_refreshment',
        'host_mc_performance',
        'time_management',
        'highlights',
        'improvements',
        'attend_next_year',
        'suggestions',
        'sentiment',
        'source',
        'ip_address',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'overall_rating' => 'integer',
            'program_quality' => 'integer',
            'organization' => 'integer',
            'venue_facility' => 'integer',
            'food_refreshment' => 'integer',
            'host_mc_performance' => 'integer',
            'time_management' => 'integer',
            'submitted_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(EventFeedbackForm::class, 'form_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(EventParticipant::class, 'participant_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
