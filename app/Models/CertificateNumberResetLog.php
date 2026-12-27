<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateNumberResetLog extends Model
{
    use HasFactory, HasUuids;

    public const RESET_TYPES = [
        'annual' => 'Annual Reset',
        'manual' => 'Manual Reset',
    ];

    protected $fillable = [
        'tenant_id',
        'format_id',
        'certificate_type_id',
        'scope_key',
        'reset_type',
        'previous_year',
        'previous_last_number',
        'new_start_number',
        'reason',
        'reset_by',
        'reset_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'previous_year' => 'integer',
            'previous_last_number' => 'integer',
            'new_start_number' => 'integer',
            'reset_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function format(): BelongsTo
    {
        return $this->belongsTo(CertificateNumberFormat::class, 'format_id');
    }

    public function certificateType(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }

    public function resetter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reset_by');
    }
}
