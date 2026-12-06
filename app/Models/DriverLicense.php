<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriverLicense extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'driver_licenses';

    public const LICENSE_TYPES = ['light', 'heavy', 'professional'];

    protected $fillable = [
        'tenant_id',
        'driver_id',
        'license_number',
        'license_type',
        'issue_date',
        'expiry_date',
        'issuing_authority',
        'document_path',
        'categories',
        'is_current',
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
            'categories' => 'array',
            'is_current' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }
}
