<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthDispensing extends Model
{
    use HasFactory, HasUuids;

    public const PRESCRIPTION_TYPES = [
        'otc' => 'OTC',
        'prescription' => 'Prescription',
    ];

    protected $fillable = [
        'tenant_id',
        'dispensing_code',
        'prescription_id',
        'prescription_item_id',
        'visit_id',
        'patient_type',
        'patient_id',
        'patient_name',
        'medicine_id',
        'medicine_name',
        'batch_id',
        'batch_number',
        'expiry_date',
        'quantity_dispensed',
        'dosage_instructions',
        'prescription_type',
        'is_controlled',
        'dispensed_by',
        'prescribed_by_name',
        'patient_acknowledgement',
        'dispensed_at',
        'notes',
        'verified_by',
        'verified_at',
        'witness_name',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date:Y-m-d',
            'quantity_dispensed' => 'decimal:2',
            'is_controlled' => 'boolean',
            'patient_acknowledgement' => 'boolean',
            'dispensed_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(HealthPrescription::class, 'prescription_id');
    }

    public function prescriptionItem(): BelongsTo
    {
        return $this->belongsTo(HealthPrescriptionItem::class, 'prescription_item_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(HealthVisit::class, 'visit_id');
    }

    public function medicine(): BelongsTo
    {
        return $this->belongsTo(HealthMedicine::class, 'medicine_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(HealthMedicineBatch::class, 'batch_id');
    }

    public function dispenser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispensed_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
