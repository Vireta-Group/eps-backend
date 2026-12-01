<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentFeeProfile extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'student_fee_profiles';

    public const RESIDENTIAL_DAY = 'day';

    public const RESIDENTIAL_RESIDENTIAL = 'residential';

    public const MEAL_FULL_BOARD = 'full_board';

    public const MEAL_HALF_BOARD = 'half_board';

    public const MEAL_LUNCH_ONLY = 'lunch_only';

    public const MEAL_NO_MEAL = 'no_meal';

    public const TRANSPORT_ONE_WAY = 'one_way';

    public const TRANSPORT_TWO_WAY = 'two_way';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'residential_status',
        'room_type',
        'meal_plan',
        'meal_effective_date',
        'transport_opt_in',
        'transport_route',
        'transport_stop',
        'transport_plan',
        'transport_fee_head_id',
        'transport_fee_override',
        'transport_effective_date',
        'notes',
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
            'meal_effective_date' => 'date:Y-m-d',
            'transport_opt_in' => 'boolean',
            'transport_fee_override' => 'decimal:2',
            'transport_effective_date' => 'date:Y-m-d',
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

    public function transportFeeHead(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class, 'transport_fee_head_id');
    }
}
