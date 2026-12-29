<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniReunion extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_reunions';

    public const TYPE_GRAND_REUNION = 'grand_reunion';

    public const TYPE_BATCH_REUNION = 'batch_reunion';

    public const TYPE_DEPARTMENT_REUNION = 'department_reunion';

    public const TYPE_GOLDEN_JUBILEE = 'golden_jubilee';

    public const TYPE_SILVER_JUBILEE = 'silver_jubilee';

    public const TYPES = [
        self::TYPE_GRAND_REUNION => 'Grand Reunion',
        self::TYPE_BATCH_REUNION => 'Batch Reunion',
        self::TYPE_DEPARTMENT_REUNION => 'Department Reunion',
        self::TYPE_GOLDEN_JUBILEE => 'Golden Jubilee',
        self::TYPE_SILVER_JUBILEE => 'Silver Jubilee',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_REGISTRATION_OPEN = 'registration_open';

    public const STATUS_REGISTRATION_CLOSED = 'registration_closed';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_PUBLISHED => 'Published',
        self::STATUS_REGISTRATION_OPEN => 'Registration Open',
        self::STATUS_REGISTRATION_CLOSED => 'Registration Closed',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    public const MEAL_PREFERENCES = [
        'standard' => 'Standard',
        'vegetarian' => 'Vegetarian',
        'vegan' => 'Vegan',
        'halal' => 'Halal',
        'no_preference' => 'No Preference',
    ];

    public const TSHIRT_SIZES = ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL'];

    protected $fillable = [
        'tenant_id',
        'title',
        'slug',
        'reunion_type',
        'batch_id',
        'department_name',
        'description',
        'venue_name',
        'venue_address',
        'venue_arrangement',
        'event_id',
        'start_at',
        'end_at',
        'registration_deadline',
        'capacity',
        'guest_allowed',
        'max_guests',
        'meal_options',
        'tshirt_sizes',
        'fee_amount',
        'currency',
        'program_schedule',
        'status',
        'cover_image_url',
        'created_by',
        'updated_by',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'registration_deadline' => 'datetime',
            'capacity' => 'integer',
            'guest_allowed' => 'boolean',
            'max_guests' => 'integer',
            'meal_options' => 'array',
            'tshirt_sizes' => 'array',
            'fee_amount' => 'decimal:2',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AlumniBatch::class, 'batch_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(AlumniReunionRegistration::class, 'reunion_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(AlumniReunionPhoto::class, 'reunion_id');
    }

    public function memories(): HasMany
    {
        return $this->hasMany(AlumniReunionMemory::class, 'reunion_id');
    }
}
