<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencySpeedDial extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_speed_dials';

    protected $fillable = [
        'tenant_id',
        'contact_id',
        'label',
        'dial_order',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'dial_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(EmergencyContactEntry::class, 'contact_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
