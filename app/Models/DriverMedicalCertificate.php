<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriverMedicalCertificate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'driver_medical_certificates';

    public const FIT = 'fit';

    public const UNFIT = 'unfit';

    protected $fillable = [
        'tenant_id',
        'driver_id',
        'checkup_date',
        'expiry_date',
        'eye_test',
        'blood_pressure',
        'general_health',
        'fit_status',
        'notes',
        'document_path',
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
            'checkup_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }
}
