<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmergencyDrillActionItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'emergency_drill_action_items';

    public const STATUSES = ['pending', 'in_progress', 'completed'];

    protected $fillable = [
        'tenant_id',
        'drill_id',
        'evaluation_id',
        'action_item',
        'responsible_person',
        'responsible_user_id',
        'deadline',
        'status',
        'completed_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'deadline' => 'date',
            'completed_at' => 'datetime',
        ];
    }

    public function drill(): BelongsTo
    {
        return $this->belongsTo(EmergencyDrill::class, 'drill_id');
    }

    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(EmergencyDrillEvaluation::class, 'evaluation_id');
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
