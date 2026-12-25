<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HealthMedicine extends Model
{
    use HasFactory, HasUuids;

    public const CATEGORIES = [
        'analgesic' => 'Analgesic',
        'antipyretic' => 'Antipyretic',
        'antibiotic' => 'Antibiotic',
        'antihistamine' => 'Antihistamine',
        'antacid' => 'Antacid',
        'antiseptic' => 'Antiseptic',
        'first_aid_supply' => 'First Aid Supply',
        'otc' => 'OTC Medicine',
        'prescription' => 'Prescription Medicine',
        'emergency' => 'Emergency Medicine',
        'vitamins_supplements' => 'Vitamins & Supplements',
        'custom' => 'Custom Category',
    ];

    public const DOSAGE_FORMS = [
        'tablet' => 'Tablet',
        'capsule' => 'Capsule',
        'syrup' => 'Syrup (ml)',
        'injection' => 'Injection (Vial/Ampoule)',
        'cream_ointment' => 'Cream/Ointment (g)',
        'drops' => 'Drops (Eye/Ear/Nose)',
        'inhaler' => 'Inhaler (Dose)',
        'powder' => 'Powder',
    ];

    public const STORAGE_REQUIREMENTS = [
        'room_temperature' => 'Room Temperature',
        'refrigerated' => 'Refrigerated (2-8°C)',
        'frozen' => 'Frozen',
        'light_protected' => 'Light Protected',
        'dry_place' => 'Dry Place',
    ];

    protected $fillable = [
        'tenant_id',
        'medicine_code',
        'name',
        'generic_name',
        'brand_name',
        'category',
        'dosage_form',
        'strength',
        'unit',
        'min_stock_level',
        'max_stock_level',
        'reorder_quantity',
        'storage_requirement',
        'prescription_required',
        'is_controlled',
        'is_active',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'min_stock_level' => 'decimal:2',
            'max_stock_level' => 'decimal:2',
            'reorder_quantity' => 'decimal:2',
            'prescription_required' => 'boolean',
            'is_controlled' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(HealthMedicineBatch::class, 'medicine_id');
    }

    public function prescriptionItems(): HasMany
    {
        return $this->hasMany(HealthPrescriptionItem::class, 'medicine_id');
    }

    public function dispensings(): HasMany
    {
        return $this->hasMany(HealthDispensing::class, 'medicine_id');
    }
}
