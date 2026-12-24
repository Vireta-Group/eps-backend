<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VisitorMeetingRoom extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitor_meeting_rooms';

    protected $fillable = [
        'tenant_id',
        'name',
        'location',
        'capacity',
        'is_available',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_available' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(VisitorVisit::class, 'meeting_room_id');
    }
}
