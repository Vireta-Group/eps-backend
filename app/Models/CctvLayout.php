<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvLayout extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_layouts';

    public const LAYOUT_TYPES = ['1x1', '2x2', '3x3', '4x4', 'custom'];

    public const GRIDS = [
        '1x1' => ['rows' => 1, 'cols' => 1],
        '2x2' => ['rows' => 2, 'cols' => 2],
        '3x3' => ['rows' => 3, 'cols' => 3],
        '4x4' => ['rows' => 4, 'cols' => 4],
    ];

    protected $fillable = [
        'tenant_id',
        'user_id',
        'name',
        'layout_type',
        'grid_rows',
        'grid_cols',
        'camera_slots',
        'auto_rotation',
        'rotation_seconds',
        'fullscreen_default',
        'is_default',
        'is_shared',
    ];

    protected function casts(): array
    {
        return [
            'grid_rows' => 'integer',
            'grid_cols' => 'integer',
            'camera_slots' => 'array',
            'auto_rotation' => 'boolean',
            'rotation_seconds' => 'integer',
            'fullscreen_default' => 'boolean',
            'is_default' => 'boolean',
            'is_shared' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
