<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelDisciplinaryAction extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_disciplinary_actions';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const ACTION_TYPES = ['privilege_restrict', 'community_service', 'suspension', 'expulsion'];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'violation_id',
        'action_type',
        'restrictions',
        'days',
        'reason',
        'start_date',
        'end_date',
        'status',
        'action_by',
        'committee_notes',
        'vacate_deadline',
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
            'restrictions' => 'array',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'vacate_deadline' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function violation(): BelongsTo
    {
        return $this->belongsTo(HostelViolation::class, 'violation_id');
    }
}
