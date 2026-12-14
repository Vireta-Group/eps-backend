<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelBed extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_beds';

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_OCCUPIED = 'occupied';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_UNDER_REPAIR = 'under_repair';

    public const BED_TYPES = ['single', 'bunk_upper', 'bunk_lower', 'double'];

    public const CONDITIONS = ['good', 'damaged', 'under_repair'];

    protected $fillable = [
        'tenant_id',
        'room_id',
        'bed_number',
        'bed_type',
        'bed_condition',
        'status',
        'assigned_student_id',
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
            'is_demo' => 'boolean',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'room_id');
    }
}
