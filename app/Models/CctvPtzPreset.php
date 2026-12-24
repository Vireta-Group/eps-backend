<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvPtzPreset extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_ptz_presets';

    protected $fillable = [
        'tenant_id',
        'camera_id',
        'name',
        'preset_number',
        'pan',
        'tilt',
        'zoom',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'preset_number' => 'integer',
            'pan' => 'decimal:2',
            'tilt' => 'decimal:2',
            'zoom' => 'decimal:2',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function camera(): BelongsTo
    {
        return $this->belongsTo(CctvCamera::class, 'camera_id');
    }
}
