<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HostelRepairRequest extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_repair_requests';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_ASSIGNED = 'assigned';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_CLOSED = 'closed';

    public const CATEGORIES = ['electrical', 'plumbing', 'furniture', 'door_window', 'wall_floor', 'ac_cooler', 'internet', 'custom'];

    public const URGENCIES = ['normal', 'urgent', 'emergency'];

    protected $fillable = [
        'tenant_id',
        'tracking_number',
        'room_id',
        'reported_by_type',
        'student_id',
        'category',
        'custom_category',
        'urgency',
        'description',
        'photo_path',
        'student_available_time',
        'status',
        'assigned_to',
        'assigned_at',
        'student_confirmed',
        'resolved_at',
        'auto_close_at',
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
            'assigned_at' => 'datetime',
            'student_confirmed' => 'boolean',
            'resolved_at' => 'datetime',
            'auto_close_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'room_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function cost(): HasOne
    {
        return $this->hasOne(HostelRepairCost::class, 'repair_request_id');
    }
}
