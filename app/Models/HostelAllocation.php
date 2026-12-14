<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelAllocation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_allocations';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const STATUS_CANCELLED = 'cancelled';

    public const END_REASONS = ['vacate', 'tc', 'expulsion', 'room_change'];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'building_id',
        'floor_id',
        'room_id',
        'bed_id',
        'application_id',
        'allocation_date',
        'expected_vacate_date',
        'allocation_reason',
        'security_deposit_status',
        'status',
        'end_date',
        'end_reason',
        'end_note',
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
            'allocation_date' => 'date:Y-m-d',
            'expected_vacate_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(HostelBuilding::class, 'building_id');
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(HostelFloor::class, 'floor_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'room_id');
    }

    public function bed(): BelongsTo
    {
        return $this->belongsTo(HostelBed::class, 'bed_id');
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(HostelApplication::class, 'application_id');
    }
}
