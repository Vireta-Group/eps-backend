<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventSchedule extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_schedules';

    protected $fillable = [
        'tenant_id',
        'event_id',
        'schedule_date',
        'start_time',
        'end_time',
        'title',
        'description',
        'mc_guide',
        'location',
        'responsible_person',
        'duration_minutes',
        'sort_order',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'duration_minutes' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }
}
