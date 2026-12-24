<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventVolunteerShift extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteer_shifts';

    protected $fillable = [
        'tenant_id',
        'event_id',
        'role_id',
        'title',
        'start_at',
        'end_at',
        'location',
        'required_count',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'required_count' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerRole::class, 'role_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EventVolunteerAssignment::class, 'shift_id');
    }

    public function swapRequests(): HasMany
    {
        return $this->hasMany(EventVolunteerShiftSwapRequest::class, 'shift_id');
    }
}
