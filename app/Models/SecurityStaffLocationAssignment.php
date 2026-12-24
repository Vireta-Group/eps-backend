<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityStaffLocationAssignment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_staff_location_assignments';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'staff_type',
        'staff_id',
        'staff_code',
        'staff_name',
        'department',
        'primary_gate_id',
        'work_location',
        'is_active',
        'effective_from',
        'effective_to',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function primaryGate(): BelongsTo
    {
        return $this->belongsTo(SecurityGate::class, 'primary_gate_id');
    }
}
