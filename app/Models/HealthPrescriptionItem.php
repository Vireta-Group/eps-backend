<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthPrescriptionItem extends Model
{
    use HasFactory, HasUuids;

    public const ROUTES = [
        'oral' => 'Oral',
        'topical' => 'Topical',
        'inhalation' => 'Inhalation',
        'injection' => 'Injection',
        'nasal' => 'Nasal',
        'ocular' => 'Ocular',
        'otic' => 'Otic',
    ];

    protected $fillable = [
        'tenant_id',
        'prescription_id',
        'medicine_id',
        'medicine_name',
        'dosage',
        'frequency',
        'duration',
        'route',
        'special_instructions',
        'quantity',
        'is_otc',
        'is_controlled',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'is_otc' => 'boolean',
            'is_controlled' => 'boolean',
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

    public function medicine(): BelongsTo
    {
        return $this->belongsTo(HealthMedicine::class, 'medicine_id');
    }

    public function dispensings(): HasMany
    {
        return $this->hasMany(HealthDispensing::class, 'prescription_item_id');
    }
}
