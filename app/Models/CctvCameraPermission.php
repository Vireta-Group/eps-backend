<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvCameraPermission extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_camera_permissions';

    protected $fillable = [
        'tenant_id',
        'camera_id',
        'role_slug',
        'user_id',
        'can_view',
        'can_control_ptz',
        'can_export_clip',
        'can_share_clip',
        'notes',
        'granted_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'can_view' => 'boolean',
            'can_control_ptz' => 'boolean',
            'can_export_clip' => 'boolean',
            'can_share_clip' => 'boolean',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
