<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthPrescription extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'active' => 'Active',
        'partially_dispensed' => 'Partially Dispensed',
        'dispensed' => 'Dispensed',
        'cancelled' => 'Cancelled',
    ];

    protected $fillable = [
        'tenant_id',
        'visit_id',
        'prescription_code',
        'patient_type',
        'patient_id',
        'patient_name',
        'allergy_alert',
        'allergy_check_notes',
        'status',
        'prescribed_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'allergy_alert' => 'boolean',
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

    public function prescriber(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prescribed_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(HealthPrescriptionItem::class, 'prescription_id');
    }

    public function dispensings(): HasMany
    {
        return $this->hasMany(HealthDispensing::class, 'prescription_id');
    }
}
