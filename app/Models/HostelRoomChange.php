<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelRoomChange extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_room_changes';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'from_room_id',
        'from_bed_id',
        'to_room_id',
        'to_bed_id',
        'reason',
        'status',
        'effective_date',
        'requested_by',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'fee_adjustment_note',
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
            'effective_date' => 'date:Y-m-d',
            'approved_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function fromRoom(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'from_room_id');
    }

    public function fromBed(): BelongsTo
    {
        return $this->belongsTo(HostelBed::class, 'from_bed_id');
    }

    public function toRoom(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'to_room_id');
    }

    public function toBed(): BelongsTo
    {
        return $this->belongsTo(HostelBed::class, 'to_bed_id');
    }
}
