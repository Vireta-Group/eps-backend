<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenMealAttendance extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_meal_attendances';

    public const MEAL_TYPES = ['breakfast', 'lunch', 'snacks', 'dinner'];

    public const METHODS = ['qr_scan', 'manual', 'fingerprint'];

    public const STATUS_PRESENT = 'present';

    public const STATUS_ABSENT = 'absent';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'meal_date',
        'meal_type',
        'attendance_method',
        'status',
        'absence_reason',
        'on_leave',
        'marked_by',
        'special_diet_served',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
        'marked_by',
    ];

    protected function casts(): array
    {
        return [
            'meal_date' => 'date:Y-m-d',
            'on_leave' => 'boolean',
            'special_diet_served' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
