<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthVisitQueue extends Model
{
    use HasFactory, HasUuids;

    public const PRIORITIES = [
        'normal' => 'Normal',
        'urgent' => 'Urgent',
        'emergency' => 'Emergency',
    ];

    public const STATUSES = [
        'waiting' => 'Waiting',
        'called' => 'Called',
        'in_progress' => 'In Progress',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'visit_id',
        'queue_date',
        'token_number',
        'token_code',
        'priority',
        'status',
        'queued_at',
        'called_at',
        'started_at',
        'completed_at',
        'estimated_wait_minutes',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'queue_date' => 'date:Y-m-d',
            'token_number' => 'integer',
            'queued_at' => 'datetime',
            'called_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'estimated_wait_minutes' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(HealthVisit::class, 'visit_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
