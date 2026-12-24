<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventVolunteerRole extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteer_roles';

    public const SHIFTS = ['morning', 'afternoon', 'evening', 'full_day'];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'name',
        'responsibilities',
        'required_skills',
        'number_needed',
        'shift',
        'location',
        'supervisor_id',
        'supervisor_name',
        'dress_code',
        'special_instructions',
        'sort_order',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'number_needed' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(EventVolunteerShift::class, 'role_id')->orderBy('start_at');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EventVolunteerAssignment::class, 'role_id');
    }

    public function briefings(): HasMany
    {
        return $this->hasMany(EventVolunteerBriefing::class, 'role_id');
    }
}
