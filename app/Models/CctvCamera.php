<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CctvCamera extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'cctv_cameras';

    public const LOCATION_TYPES = [
        'main_gate' => 'Main Gate',
        'side_gate' => 'Side Gate',
        'corridor' => 'Corridor (Floor/Building)',
        'classroom' => 'Classroom',
        'library' => 'Library',
        'canteen' => 'Canteen',
        'playground' => 'Playground',
        'parking' => 'Parking',
        'principal_office' => 'Principal Office',
        'staff_room' => 'Staff Room',
        'lab' => 'Lab',
        'hostel_common' => 'Hostel (Common Area)',
        'custom' => 'Custom Location',
    ];

    public const CAMERA_TYPES = [
        'ip' => 'IP Camera (Network)',
        'analog' => 'Analog (DVR Connected)',
        'ptz' => 'PTZ Camera (Pan-Tilt-Zoom)',
        'fisheye' => 'Fisheye Camera',
        'dome' => 'Dome Camera',
        'bullet' => 'Bullet Camera',
    ];

    public const RESOLUTIONS = [
        '720p' => '720p',
        '1080p' => '1080p',
        '4k' => '4K',
    ];

    public const ENVIRONMENTS = [
        'indoor' => 'Indoor',
        'outdoor' => 'Outdoor',
    ];

    public const STATUSES = ['online', 'offline', 'maintenance', 'faulty'];

    protected $fillable = [
        'tenant_id',
        'camera_code',
        'name',
        'location_type',
        'location_details',
        'coverage_area',
        'camera_type',
        'resolution',
        'environment',
        'ip_address',
        'rtsp_url',
        'username',
        'password',
        'dvr_nvr_info',
        'installation_date',
        'floor_map_id',
        'map_x',
        'map_y',
        'coverage_radius',
        'coverage_polygon',
        'school_class_id',
        'school_section_id',
        'is_wireless',
        'is_active',
        'status',
        'last_seen_at',
        'status_updated_at',
        'offline_alerted_at',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'installation_date' => 'date',
            'map_x' => 'decimal:2',
            'map_y' => 'decimal:2',
            'coverage_radius' => 'decimal:2',
            'coverage_polygon' => 'array',
            'is_wireless' => 'boolean',
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
            'status_updated_at' => 'datetime',
            'offline_alerted_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function floorMap(): BelongsTo
    {
        return $this->belongsTo(CctvFloorMap::class, 'floor_map_id');
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'school_class_id');
    }

    public function schoolSection(): BelongsTo
    {
        return $this->belongsTo(SchoolSection::class, 'school_section_id');
    }

    public function maintenanceRecords(): HasMany
    {
        return $this->hasMany(CctvMaintenanceRecord::class, 'camera_id');
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(CctvCameraPermission::class, 'camera_id');
    }

    public function ptzPresets(): HasMany
    {
        return $this->hasMany(CctvPtzPreset::class, 'camera_id');
    }

    public function ptzPatrols(): HasMany
    {
        return $this->hasMany(CctvPtzPatrol::class, 'camera_id');
    }

    public function recordingSchedules(): HasMany
    {
        return $this->hasMany(CctvRecordingSchedule::class, 'camera_id');
    }

    public function recordingSetting(): HasOne
    {
        return $this->hasOne(CctvRecordingSetting::class, 'camera_id');
    }

    public function recordings(): HasMany
    {
        return $this->hasMany(CctvRecording::class, 'camera_id');
    }

    public function healthChecks(): HasMany
    {
        return $this->hasMany(CctvHealthCheck::class, 'camera_id');
    }

    public function accessLogs(): HasMany
    {
        return $this->hasMany(CctvAccessLog::class, 'camera_id');
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(SecurityIncident::class, 'camera_id');
    }
}
