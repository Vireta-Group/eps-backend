<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmergencyProtocol extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_protocols';

    public const STATUSES = ['draft', 'published', 'archived'];

    protected $fillable = [
        'tenant_id',
        'emergency_type_id',
        'protocol_code',
        'name',
        'version',
        'status',
        'trigger_conditions',
        'immediate_actions',
        'steps',
        'responsible_persons',
        'communication_chain',
        'assembly_points',
        'evacuation_routes',
        'resource_locations',
        'external_contacts',
        'recovery_procedures',
        'post_incident_reporting',
        'last_reviewed_date',
        'reviewed_by',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'responsible_persons' => 'array',
            'communication_chain' => 'array',
            'assembly_points' => 'array',
            'evacuation_routes' => 'array',
            'resource_locations' => 'array',
            'external_contacts' => 'array',
            'last_reviewed_date' => 'date',
            'published_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function emergencyType(): BelongsTo
    {
        return $this->belongsTo(EmergencyType::class, 'emergency_type_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(EmergencyProtocolVersion::class, 'protocol_id');
    }

    public function acknowledgements(): HasMany
    {
        return $this->hasMany(EmergencyProtocolAcknowledgement::class, 'protocol_id');
    }
}
