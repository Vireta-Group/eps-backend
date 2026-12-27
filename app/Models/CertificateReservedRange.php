<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateReservedRange extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'format_id',
        'certificate_type_id',
        'prefix',
        'year',
        'range_start',
        'range_end',
        'reason',
        'is_active',
        'reserved_by',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'range_start' => 'integer',
            'range_end' => 'integer',
            'is_active' => 'boolean',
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

    public function reserver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reserved_by');
    }
}
