<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HostelSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_settings';

    protected $fillable = [
        'tenant_id',
        'visiting_hours_start',
        'visiting_hours_end',
        'visiting_days',
        'normal_visit_minutes',
        'parent_visit_minutes',
        'night_roll_call_time',
        'morning_roll_call_time',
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
            'visiting_days' => 'array',
            'is_demo' => 'boolean',
        ];
    }
}
