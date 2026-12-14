<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelRollCall extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_roll_calls';

    public const TYPE_NIGHT = 'night';

    public const TYPE_MORNING = 'morning';

    protected $fillable = [
        'tenant_id',
        'building_id',
        'roll_call_type',
        'roll_call_date',
        'roll_call_time',
        'marked_by',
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
            'roll_call_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(HostelBuilding::class, 'building_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(HostelAttendance::class, 'roll_call_id');
    }
}
