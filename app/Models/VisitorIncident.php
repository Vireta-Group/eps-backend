<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitorIncident extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitor_incidents';

    public const TYPES = [
        'blacklist_arrival' => 'Blacklisted Person Arrival',
        'id_mismatch' => 'ID Mismatch',
        'suspicious_id' => 'Suspicious ID',
        'host_denied' => 'Host Denied Entry',
        'other' => 'Other',
    ];

    public const STATUSES = ['open', 'reviewing', 'resolved', 'closed'];

    protected $fillable = [
        'tenant_id',
        'visitor_id',
        'visit_id',
        'blacklist_id',
        'incident_type',
        'title',
        'description',
        'occurred_at',
        'gate_id',
        'handled_by',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
        ];
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(VisitorVisit::class, 'visit_id');
    }

    public function blacklist(): BelongsTo
    {
        return $this->belongsTo(VisitorBlacklist::class, 'blacklist_id');
    }
}
