<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EmergencyContactEntry extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_contact_entries';

    public const CATEGORIES = [
        'internal' => 'Internal Emergency Contacts',
        'external' => 'External Emergency Services',
        'management' => 'Management Contacts',
    ];

    public const CONTACT_TYPES = [
        'principal' => 'Principal',
        'vice_principal' => 'Vice Principal',
        'admin_officer' => 'Admin Officer',
        'security_incharge' => 'Security In-charge',
        'first_aid_officer' => 'First Aid Officer',
        'building_facility_manager' => 'Building / Facility Manager',
        'it_officer' => 'IT Officer (System Emergency)',
        'floor_warden' => 'Floor Warden',
        'fire_service' => 'Fire Service (Local Station)',
        'police_station' => 'Police Station (Nearest)',
        'hospital_clinic' => 'Hospital / Clinic (Nearest)',
        'ambulance_service' => 'Ambulance Service',
        'gas_authority' => 'Gas Authority',
        'electricity_authority' => 'Electricity Authority (DESCO/PESCO)',
        'water_authority' => 'Water Authority (WASA)',
        'civil_defense' => 'Civil Defense',
        'school_owner_chairman' => 'School Owner / Chairman',
        'managing_committee_member' => 'Managing Committee Member',
        'legal_advisor' => 'Legal Advisor',
        'other' => 'Other',
    ];

    public const AVAILABILITIES = [
        '24_7' => '24/7 Available',
        'office_hours' => 'Office Hours',
        'custom' => 'Custom',
    ];

    protected $fillable = [
        'tenant_id',
        'category',
        'contact_type',
        'name',
        'designation',
        'organization',
        'primary_phone',
        'secondary_phone',
        'email',
        'address',
        'response_time',
        'availability',
        'backup_contact_name',
        'backup_contact_phone',
        'last_updated_date',
        'last_reminder_sent_at',
        'sort_order',
        'is_active',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'last_updated_date' => 'date',
            'last_reminder_sent_at' => 'datetime',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function speedDial(): HasOne
    {
        return $this->hasOne(EmergencySpeedDial::class, 'contact_id');
    }

    public function calls(): HasMany
    {
        return $this->hasMany(EmergencyContactCall::class, 'contact_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
