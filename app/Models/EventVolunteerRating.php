<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventVolunteerRating extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteer_ratings';

    protected $fillable = [
        'tenant_id',
        'event_id',
        'volunteer_id',
        'assignment_id',
        'punctuality',
        'task_completion',
        'teamwork',
        'initiative',
        'overall',
        'comments',
        'rated_by',
        'rated_at',
    ];

    protected function casts(): array
    {
        return [
            'punctuality' => 'integer',
            'task_completion' => 'integer',
            'teamwork' => 'integer',
            'initiative' => 'integer',
            'overall' => 'decimal:2',
            'rated_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function volunteer(): BelongsTo
    {
        return $this->belongsTo(EventVolunteer::class, 'volunteer_id');
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerAssignment::class, 'assignment_id');
    }

    public function rater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rated_by');
    }
}
