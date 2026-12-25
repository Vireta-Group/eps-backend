<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencyDrillCertificate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_drill_certificates';

    public const TYPES = [
        'drill_completion' => 'Drill Completion Certificate',
        'annual_compliance' => 'Annual Compliance Certificate',
    ];

    protected $fillable = [
        'tenant_id',
        'drill_id',
        'certificate_number',
        'certificate_type',
        'year',
        'title',
        'recipient_name',
        'payload',
        'issued_at',
        'issued_by',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'year' => 'integer',
            'issued_at' => 'datetime',
        ];
    }

    public function drill(): BelongsTo
    {
        return $this->belongsTo(EmergencyDrill::class, 'drill_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
