<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HelperAssignment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'helper_assignments';

    public const ACTION_ASSIGN = 'assign';

    public const ACTION_CHANGE = 'change';

    public const ACTION_REMOVE = 'remove';

    protected $fillable = [
        'tenant_id',
        'helper_id',
        'vehicle_id',
        'route_id',
        'action',
        'effective_date',
        'note',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function helper(): BelongsTo
    {
        return $this->belongsTo(Helper::class, 'helper_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'route_id');
    }
}
