<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityIncidentFollowup extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_incident_followups';

    public const STATUSES = ['pending', 'in_progress', 'completed'];

    protected $fillable = [
        'tenant_id',
        'incident_id',
        'action',
        'details',
        'assigned_to',
        'responsible_name',
        'due_date',
        'status',
        'completed_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'completed_at' => 'datetime',
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(SecurityIncident::class, 'incident_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
