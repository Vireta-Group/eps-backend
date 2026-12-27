<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CertificateNumberFormat extends Model
{
    use HasFactory, HasUuids;

    public const FORMAT_TYPES = [
        'prefix_year_sequence' => 'Prefix + Year + Sequence',
        'school_type_year_sequence' => 'School Code + Type + Year + Sequence',
        'custom' => 'Custom Pattern',
    ];

    public const SEQUENCE_SCOPES = [
        'global' => 'Global Continuous Sequence',
        'yearly' => 'Yearly Reset',
        'per_type' => 'Per Certificate Type',
        'per_type_yearly' => 'Per Type + Yearly Reset',
    ];

    public const TOKENS = [
        '{PREFIX}',
        '{SCHOOL_CODE}',
        '{TYPE_CODE}',
        '{YEAR}',
        '{YY}',
        '{SEQ}',
        '{PADDED_SEQ}',
    ];

    public const PADDING_OPTIONS = [3, 4, 5, 6];

    protected $fillable = [
        'tenant_id',
        'certificate_type_id',
        'name',
        'format_type',
        'prefix',
        'separator',
        'include_year',
        'include_type_code',
        'custom_pattern',
        'sequence_scope',
        'padding',
        'description',
        'is_default',
        'is_active',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'include_year' => 'boolean',
            'include_type_code' => 'boolean',
            'padding' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function certificateType(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }

    public function sequences(): HasMany
    {
        return $this->hasMany(CertificateNumberSequence::class, 'format_id');
    }

    public function resetLogs(): HasMany
    {
        return $this->hasMany(CertificateNumberResetLog::class, 'format_id');
    }

    public function reservedRanges(): HasMany
    {
        return $this->hasMany(CertificateReservedRange::class, 'format_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
