<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlumniBatch extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_batches';

    public const FORMAT_CLASS_OF = 'class_of';

    public const FORMAT_BATCH_YEAR = 'batch_year';

    public const FORMAT_CUSTOM = 'custom';

    public const NAME_FORMATS = [
        self::FORMAT_CLASS_OF => 'Class of {year}',
        self::FORMAT_BATCH_YEAR => 'Batch {year}',
        self::FORMAT_CUSTOM => 'Custom',
    ];

    protected $fillable = [
        'tenant_id',
        'graduation_year',
        'name',
        'name_format',
        'description',
        'representative_alumni_id',
        'representative_name',
        'representative_mobile',
        'representative_email',
        'representative_assigned_at',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'graduation_year' => 'integer',
            'representative_assigned_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function alumni(): HasMany
    {
        return $this->hasMany(Alumni::class, 'batch_id');
    }

    public function representative(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'representative_alumni_id');
    }

    public function communications(): HasMany
    {
        return $this->hasMany(AlumniBatchCommunication::class, 'batch_id');
    }

    public function verificationCampaigns(): HasMany
    {
        return $this->hasMany(AlumniVerificationCampaign::class, 'batch_id');
    }

    public function massUpdateCampaigns(): HasMany
    {
        return $this->hasMany(AlumniMassUpdateCampaign::class, 'batch_id');
    }
}
