<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecurityGate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_gates';

    public const TYPES = [
        'student' => 'Student Gate',
        'staff' => 'Staff Gate',
        'both' => 'Student & Staff Gate',
        'visitor' => 'Visitor Gate',
    ];

    public const LOCATION_TYPES = [
        'main_gate' => 'Main Gate',
        'side_gate' => 'Side Gate',
        'building_gate' => 'Building Gate',
        'campus_gate' => 'Campus Gate',
        'custom' => 'Custom Location',
    ];

    public const STATUSES = ['active', 'inactive', 'maintenance'];

    protected $fillable = [
        'tenant_id',
        'name',
        'code',
        'gate_type',
        'location_type',
        'building_name',
        'campus_name',
        'supports_qr',
        'supports_rfid',
        'supports_fingerprint',
        'supports_manual',
        'has_ip_camera',
        'has_display_screen',
        'has_boom_barrier',
        'has_turnstile',
        'offline_mode_enabled',
        'device_identifier',
        'ip_camera_url',
        'status',
        'is_default',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'supports_qr' => 'boolean',
            'supports_rfid' => 'boolean',
            'supports_fingerprint' => 'boolean',
            'supports_manual' => 'boolean',
            'has_ip_camera' => 'boolean',
            'has_display_screen' => 'boolean',
            'has_boom_barrier' => 'boolean',
            'has_turnstile' => 'boolean',
            'offline_mode_enabled' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(SecurityGateLog::class, 'gate_id');
    }
}
