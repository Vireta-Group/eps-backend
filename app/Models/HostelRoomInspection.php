<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelRoomInspection extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_room_inspections';

    public const TYPES = ['regular', 'check_in', 'check_out'];

    public const RATINGS = ['excellent', 'good', 'fair', 'poor', 'critical'];

    protected $fillable = [
        'tenant_id',
        'room_id',
        'allocation_id',
        'inspection_type',
        'checklist',
        'rating',
        'notes',
        'damage_items',
        'photo_path',
        'inspected_by',
        'inspection_date',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'checklist' => 'array',
            'damage_items' => 'array',
            'inspection_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'room_id');
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(HostelAllocation::class, 'allocation_id');
    }
}
