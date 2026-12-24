<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CctvRecordingSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_recording_settings';

    public const QUALITIES = [
        'high' => 'High (1080p Full Recording)',
        'medium' => 'Medium (720p)',
        'low' => 'Low (480p)',
    ];

    public const QUALITY_RESOLUTIONS = [
        'high' => '1080p',
        'medium' => '720p',
        'low' => '480p',
    ];

    public const FPS_OPTIONS = [15, 30];

    public const COMPRESSIONS = ['h264', 'h265'];

    protected $fillable = [
        'tenant_id',
        'camera_id',
        'quality',
        'fps',
        'compression',
        'night_vision_auto',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'fps' => 'integer',
            'night_vision_auto' => 'boolean',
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
