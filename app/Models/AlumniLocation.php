<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniLocation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_locations';

    public const TYPE_RESIDENCE = 'residence';

    public const TYPE_ABROAD_PRIMARY = 'abroad_primary';

    public const TYPE_ABROAD_SECONDARY = 'abroad_secondary';

    public const LOCATION_TYPES = [
        self::TYPE_RESIDENCE => 'Current Residence',
        self::TYPE_ABROAD_PRIMARY => 'Abroad Primary Location',
        self::TYPE_ABROAD_SECONDARY => 'Abroad Secondary Location',
    ];

    protected $fillable = [
        'tenant_id',
        'alumni_id',
        'location_type',
        'country',
        'division_state',
        'city_district',
        'area',
        'residing_since',
        'is_primary',
        'is_abroad',
        'display_order',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'residing_since' => 'date:Y-m-d',
            'is_primary' => 'boolean',
            'is_abroad' => 'boolean',
            'display_order' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }
}
