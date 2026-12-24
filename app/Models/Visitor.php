<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Visitor extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'visitors';

    public const ID_TYPES = [
        'nid' => 'National ID (NID)',
        'passport' => 'Passport',
        'driving_license' => 'Driving License',
        'employee_id' => 'Employee ID',
        'student_id' => 'Student ID (Other School)',
        'birth_certificate' => 'Birth Certificate',
        'other' => 'Other',
    ];

    protected $fillable = [
        'tenant_id',
        'visitor_code',
        'name_en',
        'name_bn',
        'mobile',
        'id_type',
        'id_number',
        'id_photo_url',
        'photo_url',
        'organization',
        'is_allowed',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_allowed' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(VisitorVisit::class);
    }
}
