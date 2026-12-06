<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehicleDocument extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'vehicle_documents';

    public const DOC_TYPES = [
        'registration_certificate',
        'fitness_certificate',
        'route_permit',
        'insurance',
        'tax_token',
        'emission_certificate',
        'custom',
    ];

    protected $fillable = [
        'tenant_id',
        'vehicle_id',
        'doc_type',
        'custom_title',
        'issue_date',
        'expiry_date',
        'issuing_authority',
        'permit_area',
        'policy_number',
        'coverage_amount',
        'insurance_company',
        'document_path',
        'notes',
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
            'issue_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'coverage_amount' => 'decimal:2',
            'is_demo' => 'boolean',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }
}
