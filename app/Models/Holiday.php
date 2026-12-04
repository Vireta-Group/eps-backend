<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Holiday extends Model
{
    use HasUuids;

    protected $table = 'holidays';

    public const TYPE_NATIONAL = 'national';

    public const TYPE_RELIGIOUS = 'religious';

    public const TYPE_SCHOOL = 'school';

    public const TYPE_EXAM = 'exam';

    public const TYPE_EMERGENCY = 'emergency';

    public const TYPE_VACATION = 'vacation';

    public const TYPE_CUSTOM = 'custom';

    protected $fillable = [
        'tenant_id',
        'holiday_name',
        'holiday_name_bn',
        'holiday_type',
        'start_date',
        'end_date',
        'is_half_day',
        'is_recurring',
        'description',
        'color',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'is_half_day' => 'boolean',
            'is_recurring' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Total holiday days (inclusive range). */
    public function totalDays(): int
    {
        return $this->start_date->diffInDays($this->end_date) + 1;
    }
}
